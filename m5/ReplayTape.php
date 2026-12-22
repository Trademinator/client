<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use PDO;

/** Read committed public market observations only. No private ledger or simulated fills. */
final class ReplayTape
{
    private array $books=[],$trades=[],$gaps=[];
    public function __construct(private readonly array $rules,array $events)
    {
        $previous=null;
        foreach ($events as $event) {
            $time=$event['time_ms'];
            switch ($event['type']) {
                case 'gap': $this->gaps[]=[$event['from_ms']??$previous??0,$time];break;
                case 'book':
                    if ($previous!==null && $time-$previous>$rules['stale_ms']) { $this->gaps[]=[$previous,$time]; }
                    $this->books[$time]=$event;
                    $previous=$time;
                    break;
                case 'trade':
                    if (isset($event['source_time_ms']) && empty($event['approximate'])) { $this->trades[]=$event; }
                    break;
            }
        }
    }

    public static function load(string $dir,string $scope,int $since):?self
    {
        $file=$dir.'/paper/paper.sqlite';
        if (!is_file($file) || is_link($file) || !defined('PDO::SQLITE_OPEN_READONLY')) { return null; }
        [$venue,$symbol]=explode('|',$scope)+[null,null];
        try {
            $db=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
            $db->exec('PRAGMA busy_timeout=0');
            if(!is_string($venue) || !is_string($symbol)){return null;}
            $runs=\Trademinator\Client\M4\ReplayIndex::candidates($db,$venue,$symbol);
            foreach ($runs as $row) {
                $config=json_decode($row['config'],true,512,JSON_THROW_ON_ERROR);
                if (($config['source_exchange']??null)!==$venue || ($config['execution_exchange']??null)!==$venue
                    || !isset($config['markets'][$symbol]) || str_starts_with($row['id'],'damaged-')) { continue; }
                $rules=$config['markets'][$symbol]+['stale_ms'=>$config['stale_ms']];
                $q=$db->prepare('SELECT payload FROM events WHERE run_id=? ORDER BY sequence DESC LIMIT 12000');
                $q->execute([$row['id']]);
                $events=[];$bytes=0;
                while ($raw=$q->fetchColumn()) {
                    if (strlen($raw)>65536) { continue; }
                    $event=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
                    if ($event['time_ms']<$since-$rules['stale_ms']) { break; }
                    if (($event['symbol']??null)===$symbol && in_array($event['type'],['book','trade','gap'],true)) {
                        $bytes+=strlen($raw);
                        // Bound expanded JSON as well as row count on a small worker.
                        if ($bytes>3000000 || memory_get_usage(true)>67108864) { break; }
                        $events[]=$event;
                        if (count($events)>=3000) { break; }
                    }
                }
                if ($events) { return new self($rules,array_reverse($events)); }
            }
        } catch (\Throwable) { /* Missing or busy optional evidence uses the OHLCV objective. */ }
        return null;
    }

    /** All candidates share the last observable queue and one complete interval. */
    public function window(int $from,int $until,bool $buy):?array
    {
        foreach ($this->gaps as [$a,$b]) { if ($a<$until && $b>$from) { return null; } }
        $book=null;
        foreach ($this->books as $at=>$row) {
            if ($at>$from) { break; }
            $book=$row;
        }
        if (!$book || !isset($book['bids'][0],$book['asks'][0]) || $book['bids'][0][0]>=$book['asks'][0][0]
            || $from-$book['time_ms']>$this->rules['stale_ms'] || array_key_last($this->books)<$until) { return null; }
        $trades=[];
        foreach ($this->trades as $trade) {
            if ($trade['source_time_ms']<$from || $trade['source_time_ms']>=$until) { continue; }
            if ($trade['quantity']>0 && $trade['side']===($buy?'sell':'buy')) { $trades[]=$trade; }
        }
        if (!$trades) { return null; }
        usort($trades,static fn($a,$b)=>$a['source_time_ms']<=>$b['source_time_ms']);
        return compact('book','trades','buy','from','until')+['rules'=>$this->rules];
    }

    /** Fixed comparison quantity. Trade volume is consumed by better levels and visible queue first. */
    public static function loss(array $window,float $price,float $anchor,float $extreme,float $scale):?float
    {
        ['book'=>$book,'buy'=>$buy,'rules'=>$r]=$window;
        $sign=$buy?1:-1;
        $tick=(float)$r['tick_size'];
        $price=($buy?ceil($price/$tick):floor($price/$tick))*$tick;
        $levels=$book[$buy?'bids':'asks'];
        if (!$levels || $price<=0 || $scale<=0 || $sign*($anchor-$price)<=0
            || $sign*($price-end($levels)[0])<0) { return null; }
        $ahead=0.0;
        foreach ($levels as [$p,$size]) { if ($sign*($p-$price)>=0) { $ahead+=(float)$size; } }
        $step=(float)$r['amount_step'];
        $floor=$buy?(float)end($levels)[0]:$anchor;
        if ($floor<=0 || $step<=0 || (isset($r['minimum_price']) && $price<$r['minimum_price'])
            || (isset($r['maximum_price']) && $price>$r['maximum_price'])) { return null; }
        $size=ceil(max((float)$r['minimum_amount'],(float)$r['minimum_cost']/$floor)/$step)*$step;
        if ($size<=0 || (isset($r['maximum_amount']) && $size>$r['maximum_amount'])
            || (isset($r['maximum_cost']) && $size*$price>$r['maximum_cost'])) { return null; }
        $left=$size;$loss=0.0;
        // Only the book already observable at the decision can give immediate price improvement.
        foreach ($book[$buy?'asks':'bids'] as [$quote,$available]) {
            if ($sign*($price-$quote)<0) { break; }
            $fill=min($left,(float)$available);
            $loss+=$fill*(abs($quote-$extreme)+$quote*(float)$r['taker_fee']);
            $left-=$fill;
            if ($left<=0) { break; }
        }
        foreach ($window['trades'] as $trade) {
            $quantity=(float)$trade['quantity'];
            if ($left<=0) { break; }
            $queued=min($quantity,$ahead);
            $ahead-=$queued;
            if ($sign*($price-$trade['price'])<0) { continue; }
            $fill=min($left,$quantity-$queued);
            $left-=$fill;
            // A resting order executes at its own limit. Improved quotes need observed depth.
            $loss+=$fill*(abs($price-$extreme)+$price*(float)$r['maker_fee']);
            if ($left<=0) { break; }
        }
        $miss=abs($anchor-$extreme)+$scale;
        return ($loss+$left*$miss)/($size*$scale);
    }
}

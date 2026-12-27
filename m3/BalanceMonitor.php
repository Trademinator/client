<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use Trademinator\Client\M1\{Ledger,Paths};

/** No readiness grants. Only an exact full reconciliation can arm a new interval. */
final class BalanceMonitor
{
    private array $last=[], $pending=[], $armed=[];
    private string $session;
    public function __construct(private ?string $dir)
    {
        $this->session=bin2hex(random_bytes(16));
    }

    public function gap(string $id):void
    {
        unset($this->armed[$id],$this->pending[$id],$this->last[$id]);
    }

    private function record(string $id,array $point,bool $gap):void
    {
        if ($this->dir===null) { return; }
        $path=$this->dir.'/balance-'.hash('sha256',$id).'.json';
        if (is_link($path)) { throw new \RuntimeException('Unsafe monitor path.'); }
        $rows=is_file($path)?Numbers::decode(file_get_contents($path)):[];
        $rows[]=$point+['gap'=>$gap,'session'=>$this->session];
        Paths::atomicJson($path,array_slice($rows,-16));
    }

    private static function totals(array $balances):array
    {
        $totals=Ledger::normalizeBalances(array_map(static fn($b)=>$b['total'],$balances));
        ksort($totals);
        return $totals;
    }

    public function settled(string $id,array $batch):void
    {
        $at=$batch['at_ms'];
        $point=['at'=>$at,'balances'=>$batch['balances']];
        if (($this->last[$id]['at']??0)>$at) { return; }
        if (!isset($this->last[$id])) { $this->record($id,$point,true); }
        $this->last[$id]=$point;
        $this->armed[$id]=true;
        unset($this->pending[$id]);
    }

    public function sample(string $id,int $at,array $balances):bool
    {
        $prev=$this->last[$id]??null;
        $gap=!$prev || $at<=$prev['at'] || $at-$prev['at']>90000;
        $point=['at'=>$at,'balances'=>$balances];
        $this->record($id,$point,$gap);
        if ($gap) { $this->gap($id); }
        $this->last[$id]=$point;
        $before=self::totals($prev['balances']??[]);
        $after=self::totals($balances);
        if ($gap) { return true; }
        if ($prev['balances']!==$balances && $before===$after) {
            // A reservation change is a reason to refresh orders, never a conversion.
            unset($this->armed[$id],$this->pending[$id]);
            return true;
        }
        if ($before===$after) { return isset($this->pending[$id]); }
        if (!empty($this->armed[$id])) {
            $this->pending[$id]=['start'=>$prev['at'],'at'=>$at,'before'=>$before,'after'=>$after,'checks'=>[]];
        } else { unset($this->pending[$id]); }
        unset($this->armed[$id]);
        return true;
    }

    /** Use only price observations near the original change, never today's price on replay. */
    private static function rate(array $quotes,string $from,string $to,int $at):?array
    {
        $edges=[];
        foreach ($quotes as $symbol=>$q) {
            if (abs(($q['observed_at_ms']??0)-$at)>90000 || abs(($q['timestamp']??0)-$at)>90000
                || bccomp($q['last']??'0','0',24)<=0) { continue; }
            [$a,$b]=explode('/',$symbol);
            $edges[$a][$b]=[$q['last'],[$q]];
            $edges[$b][$a]=[bcdiv('1',$q['last'],24),[$q]];
        }
        if (isset($edges[$from][$to])) { return $edges[$from][$to]; }
        foreach ($edges[$from]??[] as $via=>[$price,$path]) {
            if (isset($edges[$via][$to])) {
                [$second,$tail]=$edges[$via][$to];
                return [bcmul($price,$second,24),[...$path,...$tail]];
            }
        }
        return null;
    }

    public function candidate(string $id,array $batch,array $expected,int $now):?array
    {
        if (!isset($this->pending[$id])) { return null; }
        $p=&$this->pending[$id];
        $last=$this->last[$id]['at'];
        if ($now<$last || $now-$last>90000 || empty($batch['complete'])
            || ($batch['started_at_ms']??0)<$p['at'] || $batch['at_ms']>$now) { return null; }
        if (self::totals($batch['balances'])!==$p['after'] || !empty($batch['unclassified_movements'])
            || !empty($batch['operator_confirmed_postings']) || ($batch['since_ms']??PHP_INT_MAX)>$p['start']) {
            unset($this->pending[$id]); return null;
        }
        foreach (['trades','operations','orders'] as $kind) {
            foreach ($batch[$kind]??[] as $event) {
                if (($event['timestamp']??PHP_INT_MAX)>=$p['start']) {
                    unset($this->pending[$id]); return null;
                }
            }
        }
        $out=$in=[];
        foreach (array_keys($p['before']+$p['after']+$expected) as $c) {
            $old=$p['before'][$c]??'0';
            if (bccomp($old,$expected[$c]??'0',24)!==0) { unset($this->pending[$id]); return null; }
            $new=$p['after'][$c]??'0';
            $cmp=bccomp($old,$new,24);
            if ($cmp>0) { $out[$c]=Numbers::sub($old,$new); }
            if ($cmp<0) { $in[$c]=Numbers::sub($new,$old); }
        }
        if (count($out)!==1 || count($in)!==1) { unset($this->pending[$id]); return null; }
        $from=key($out); $to=key($in);
        $p['rate']??=self::rate($batch['quotes']??[],$from,$to,$p['at']);
        if (!$p['rate'] && !isset($p['attempted'])) { $p['lookup']=[$from,$to,$p['at']]; }
        if (count($p['checks'])<2) { $p['checks'][$batch['started_at_ms']]=true; }
        if (!$p['rate'] || count($p['checks'])<2 || $last-$p['at']<300000
            || $batch['started_at_ms']<$p['at']+300000) { return null; }
        [$price,$path]=$p['rate'];
        $gross=bcmul($out[$from],$price,24);
        if (bccomp($in[$to],bcmul($gross,'0.95',24),24)<0 ||
            bccomp($in[$to],bcmul($gross,'1.05',24),24)>0) { return null; }
        return ['kind'=>'CONVERSION','from'=>$from,'to'=>$to,'out'=>$out[$from],'in'=>$in[$to],
            'start'=>$p['start'],'at'=>$p['at'],'seconds'=>false,'native'=>false,'inferred'=>true,
            'proof'=>['quotes'=>$path,'session'=>$this->session,'before'=>$p['before'],'after'=>$p['after'],
                'verified_ms'=>$batch['at_ms'],'checks'=>count($p['checks'])]];
    }

    public function needsRate(string $id):bool
    {
        return isset($this->pending[$id]['lookup']) && empty($this->pending[$id]['rate']);
    }

    /** Only request a historical price after a complete API reconciliation has
     * left precisely two unexplained changes. A daily estimate is insufficient. */
    public function historical(string $id,Prices $prices):void
    {
        $lookup=$this->pending[$id]['lookup']??null;
        if (!$lookup || !empty($this->pending[$id]['rate'])) { return; }
        unset($this->pending[$id]['lookup']);
        $this->pending[$id]['attempted']=true;
        $quote=\React\Async\await($prices->estimate(...$lookup));
        if (!$quote || ($this->pending[$id]['at']??null)!==$lookup[2]) { return; }
        foreach ($quote['legs']??[$quote] as $leg) {
            if (($leg['period']??null)!=='1m' || ($leg['method']??null)!=='candle_open'
                || ($leg['price_time_ms']??null)!==intdiv($lookup[2],60000)*60000) { return; }
        }
        $this->pending[$id]['rate']=[$quote['price'],[$quote]];
    }

    public function warning(string $id,int $now):string
    {
        return isset($this->pending[$id]) && $now-$this->pending[$id]['at']<300000
            ?'conversion_waiting':'conversion_csv_required';
    }
}

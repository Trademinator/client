<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use React\Promise\Deferred;
use Trademinator\Client\M2\{Emergency,ServerApi,Transport};
use function React\Async\await;

/** Independent, bounded transport for historical prices. No model pull or schedule changes. */
final class ValuationServer
{
    private array $pending=[];
    private int $seq=0,$retry=0;
    private bool $closed=false;
    private object $api;
    private string $scope;

    public function __construct(private array $settings,?object $api=null)
    {
        $this->scope=hash('sha256',$settings['url']."\0".$settings['token']."\0".($settings['instance_id']??''));
        $this->api=$api??new ServerApi(new Transport($settings['url'],$settings['token'],$settings['timeout_ms'],
            instanceId:$settings['instance_id']??null),$settings['data_dir']??null);
        unset($this->settings['token']);
    }

    public function tick():void
    {
        if (!$this->pending || $this->closed) { return; }
        try { $replies=$this->api->poll(); }
        catch (\Throwable) {
            $this->retry=time()+60;
            $pending=$this->pending;$this->pending=[];
            foreach ($pending as $d) { $d->resolve(null); }
            return;
        }
        foreach ($replies as $reply) {
            $id=$reply['request_id'];
            if (!isset($this->pending[$id])) { continue; }
            $deferred=$this->pending[$id];unset($this->pending[$id]);
            if ($reply['error']!==null || $reply['status']!==200) {
                $this->retry=time()+max(60,(int)ceil(($reply['retry_after_ms']??0)/1000));
                $deferred->resolve(null);
            } else { $deferred->resolve($reply['data']['points']??null); }
        }
    }

    private function allowed(array $point):bool
    {
        return !$this->closed && (!isset($this->settings['data_dir']) ||
            !Emergency::blocked($this->settings['data_dir'],$point));
    }

    public function lookup(string $exchange,array $needs,?HistoricalCandles $cache):array
    {
        $items=$result=[];
        foreach ($needs as $key=>[$base,$quote,$at]) {
            if ($at<60000 || $at>time()*1000) { continue; }
            $point=['exchange'=>$exchange,'symbol'=>$base.'/'.$quote,'at_ms'=>$at];
            if (!$this->allowed($point)) { continue; }
            $scope='server-v1:'.$this->scope.':'.FinancialSemantics::VERSION.':'.hash('sha256',Numbers::json($point));
            // Negative observations grant no access. Positive prices always need a current permission check.
            if ($cache?->evidence($scope)===['missing'=>true]) { continue; }
            $items[]=[$key,$point,$scope];
        }
        foreach (array_chunk($items,32) as $chunk) {
            if ($this->closed || $this->retry>time()) { break; }
            $id='valuation-'.++$this->seq;
            try {
                $this->api->historicalPrices($id,array_column($chunk,1));
                $cache?->recordBatch(count($chunk));
                $d=$this->pending[$id]=new Deferred();
                $rows=await($d->promise());
                if (!is_array($rows) || !array_is_list($rows) || count($rows)!==count($chunk)) { continue; }
                foreach ($chunk as $i=>[$key,$point,$scope]) {
                    $r=$rows[$i];
                    if (!$this->allowed($point) || !is_array($r) || ($r['exchange']??null)!==$exchange
                        || ($r['symbol']??null)!==$point['symbol'] || ($r['at_ms']??null)!==$point['at_ms']
                        || !array_key_exists('observation',$r)) { continue; }
                    $o=$r['observation'];
                    if ($o===null) { $cache?->rememberEvidence($scope,['missing'=>true],3600); continue; }
                    $width=['1m'=>60000,'5m'=>300000,'15m'=>900000,'1h'=>3600000,'4h'=>14400000,'1d'=>86400000][$o['period']??'']??0;
                    if (!$width || !is_string($o['price']??null) || !is_int($o['end_ms']??null)
                        || $o['end_ms']!==intdiv($point['at_ms'],$width)*$width
                        || ($o['start_ms']??null)!==$o['end_ms']-$width || $o['start_ms']<0) { continue; }
                    $price=Numbers::decimal($o['price']);
                    if (bccomp($price,'0',24)<=0) { continue; }
                    $result[$key]=['price'=>$price,'price_time_ms'=>$o['end_ms'],'period'=>$o['period'],
                        'method'=>'candle_close','symbol'=>$point['symbol'],'source'=>'server:'.$exchange,
                        'quote'=>$needs[$key][1],'at_ms'=>$point['at_ms'],'estimated'=>true,
                        'requires_confirmation'=>true,'semantics'=>FinancialSemantics::VERSION];
                    $cache?->rememberEvidence($scope,$result[$key],86400);
                }
            } catch (\Throwable) { $this->retry=time()+60; }
            finally { unset($this->pending[$id]); }
        }
        return $result;
    }

    public function close():void
    {
        $this->closed=true;
        $this->api->cancelAll();
        $pending=$this->pending;$this->pending=[];
        foreach ($pending as $d) { $d->resolve(null); }
    }
}

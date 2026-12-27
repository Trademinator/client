<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M4\Decimal as D;

/** Offline only. No Server transport, worker, account settings or exchange access. */
final class NewsComparison
{
    public static function run(array $config,array $events,string $seed):array
    {
        $engines=[];
        foreach (['scheduled','news','control'] as $arm) { $engines[$arm]=new TwoOrderEngine($config); }
        $counts=$pool=$selected=$seen=[];
        $regular=0;
        foreach ($events as $index=>$event) {
            if ($event['type']!=='evaluate') { continue; }
            $symbol=$event['symbol'];
            $time=$event['time_ms'];
            $trigger=$event['intelligence']['trigger']??null;
            if (isset($seen[$symbol][$time]) || !in_array($trigger,['scheduled','news','control'],true)
                || ($event['lifecycle']??null)!=='m6.1c' || !isset($event['intelligence']['signal']['action'])
                || $event['intelligence']['signal']['action']!==$event['action']
                || ($event['intelligence']['signal']['decision_at_ms']??PHP_INT_MAX)>$time
                || ($event['expires_at_ms']??0)<=$time) {
                throw new RuntimeException('Missing, duplicate or non-causal evaluation evidence.');
            }
            $seen[$symbol][$time]=true;
            if ($trigger==='news') { $counts[$symbol]=($counts[$symbol]??0)+1; }
            elseif ($trigger==='control') { $pool[$symbol][hash('sha256',"$seed|$symbol|$time")]=$index; }
            else { $regular++; }
        }
        if (!$regular || !$counts) { throw new RuntimeException('Need scheduled and news observations.'); }
        foreach ($counts as $symbol=>$n) {
            if (count($pool[$symbol]??[])<$n) { throw new RuntimeException('Insufficient matched control observations.'); }
            ksort($pool[$symbol]);
            foreach (array_slice($pool[$symbol],0,$n) as $index) { $selected[$index]=true; }
        }
        $checks=array_fill_keys(array_keys($engines),0);
        $controlTimes=[];
        foreach ($events as $index=>$event) {
            foreach ($engines as $arm=>$engine) {
                if ($event['type']==='evaluate') {
                    $trigger=$event['intelligence']['trigger'];
                    if ($trigger!=='scheduled' && ($arm!==$trigger || ($arm==='control' && !isset($selected[$index])))) { continue; }
                    $checks[$arm]++;
                    if ($trigger==='control') { $controlTimes[]=[$event['symbol'],$event['time_ms']]; }
                }
                $engine->apply($event);
            }
        }
        $out=['seed'=>$seed,'controls'=>$controlTimes,'checks'=>$checks];
        foreach ($engines as $arm=>$engine) {
            $state=$engine->state;
            $report=Report::build(compact('config','state'));
            $report['ending_equity_at_bid']=self::equity($config,$state);
            $out['arms'][$arm]=$report;
        }
        return $out;
    }

    private static function equity(array $c,array $s):?string
    {
        $cash=$c['reporting_currency'];
        $total=$s['balances'][$cash]??'0';
        foreach ($s['balances'] as $asset=>$amount) {
            if ($asset===$cash || D::cmp($amount,'0')===0) { continue; }
            $book=$s['books'][$asset.'/'.$cash]??null;
            if (!isset($book['bids'][0][0]) || $s['time_ms']-$book['time_ms']>$c['stale_ms']) { return null; }
            $total=D::add($total,D::mul($amount,$book['bids'][0][0]));
        }
        return $total;
    }
}

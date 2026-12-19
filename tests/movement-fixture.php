<?php
declare(strict_types=1);
use Trademinator\Client\M3\KrakenMovements;

function rawBatch(string $account):array {
    $entries=$funding=[];
    $add=static function(string $currency,string $amount,int $time,string $type,string $direction,string $balance,
        string $subtype='',?int $scale=null)use(&$entries,&$funding):void {
        $n=count($entries);
        $id='synthetic-ref-'.$n;
        $entries[]=['id'=>'synthetic-ledger-'.$n,'referenceId'=>$id,'type'=>$type,'subtype'=>$subtype,
            'amount'=>$amount,'direction'=>$direction,'fee'=>'0','currency'=>$currency,
            'asset'=>['BTC'=>'XXBT','ETH'=>'XETH'][$currency]??$currency,
            'balance_after'=>$balance,'timestamp'=>$time*1000,'amount_scale'=>$scale];
        if ($type==='deposit') {
            $funding['deposit:'.$id]=['kind'=>'deposit','id'=>'deposit:'.$id,'currency'=>$currency,
                'amount'=>$amount,'timestamp'=>$time*1000,'fees'=>[],'txid'=>null,'address'=>null,'network'=>null,'tag'=>null];
        }
    };
    $add('BTC','1.2345',1480000000,'deposit','in','1.2345');
    $add('BCH','1.2345',1501594500,'transfer','in','1.2345');
    $add('BSV','1.2345',1542584500,'transfer','in','1.2345');
    $add('BSV','1.2345',1575763200,'transfer','out','0');
    $add('BTC','0.012345',1575763210,'transfer','in','1.246845');
    $add('ETH','0.123456789',1600000000,'deposit','in','0.123456789');
    $add('ETHW','0.12345678',1663372900,'transfer','in','0.12345678','spotfromfutures',8);
    $add('ETHW','0.12345678',1772668800,'transfer','out','0');
    $add('USDC','3.14',1773014400,'transfer','in','3.14');
    $add('USDC','0.02',1773100800,'staking','in','3.16');
    $balances=[];
    foreach (['BTC'=>'1.246845','BCH'=>'1.2345','ETH'=>'0.123456789','USDC'=>'3.16'] as $currency=>$total) {
        $balances[$currency]=['total'=>$total,'free'=>$total,'used'=>'0'];
    }
    $audit=KrakenMovements::audit(array_reverse($entries),$funding,$balances,0);
    $now=(int)floor(microtime(true)*1000);
    return $audit['report']+[
        'complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,'since_ms'=>0,'balances'=>$balances,
        'orders'=>[],'trades'=>[],'markets'=>[],'operations'=>array_values($funding+$audit['credits']),'prices'=>[],
        'movement_scope'=>['account'=>$account,'exchange'=>'kraken','since_ms'=>0],
        'unclassified_movements'=>$audit['reviews'],'kraken_ledger_review_count'=>count($audit['reviews']),
        'kraken_ledger_reviews'=>array_map(KrakenMovements::project(...),$audit['reviews']),
        'kraken_ledger_entry_count'=>$audit['entry_count'],'kraken_income_credit_count'=>count($audit['credits']),
        'kraken_trade_ledger_verified'=>true,'kraken_funding_ledger_verified'=>$audit['funding_verified'],
        'kraken_transfer_history_verified'=>false,'kraken_fork_fingerprints'=>$audit['fork_fingerprints'],
    ];
}

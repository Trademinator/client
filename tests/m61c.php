<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M4\{TwoOrderEngine,Settings,Decimal as D};
use Trademinator\Client\M5\{BackupPolicy,TwoOrder,BackupSession};

function checkLifecycle(bool $ok,string $label):void
{
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}
$failure=null;
foreach ([1,2,3,4] as $n) {
    $failure=BackupPolicy::update($failure,['backup_result'=>'rejected'],100);
    checkLifecycle($failure['until']===[100,100,60100,120100][$n-1],"Technical rejection $n");
}
checkLifecycle(BackupPolicy::update($failure,BackupPolicy::rejection('LOT_SIZE'),100)['count']===1,'Different rejection restarts count');
checkLifecycle(BackupPolicy::update($failure,BackupPolicy::rejection('insufficient funds'),100)===null,'Financial rejection excluded');
checkLifecycle(BackupPolicy::update($failure,['backup_result'=>'accepted'],100)===null,'Acceptance resets count');
checkLifecycle(BackupPolicy::update(null,BackupPolicy::rejection('rate limit','125'),100)['until']===125100,'Honor Retry-After');
checkLifecycle(BackupPolicy::update(null,BackupPolicy::rejection('only one open order per market'),100)['until']===PHP_INT_MAX,'Explicit market restriction');
checkLifecycle(BackupPolicy::rejection('max open orders exceeded')['backup_result']==='rejected','Generic order cap cannot disable Backup');
foreach ([['sell','105','105','105',true],['sell','100','105','100',false],['buy','105','105','105',true],['buy','105','150','100',false]] as [$side,$limit,$free,$want,$dust]) {
    [$qty,$result]=TwoOrder::mainSize($side,'100',$limit,'105',$free,'10','1');
    checkLifecycle(D::cmp($qty,$want)===0 && $result===$dust,"$side dust with ceiling $limit and available $free");
}
$config=Settings::validate(['account'=>'fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso','reporting_currency'=>'USD',
    'balances'=>['USD'=>'1000','BTC'=>'0'],'submission_delay_ms'=>0,'cancellation_delay_ms'=>100,'stale_ms'=>10000,
    'markets'=>['BTC/USD'=>['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'1',
        'maker_fee'=>'0','taker_fee'=>'0','risk_factor'=>'0.25','period_ms'=>3000,'evaluation_ms'=>1000]]]);
$book=['symbol'=>'BTC/USD','type'=>'book','time_ms'=>1000,'bids'=>[['97','1']],'asks'=>[['100','0']]];
$signal=['confidence'=>0.6,'model_id'=>'model','backup_context'=>['supported'=>true,'context_id'=>'fixture','period_ms'=>500,
    'server_atr'=>'6','local_atr'=>'6','candles'=>[[500,'100','101','95','100','1']],
    'observed'=>[0,'100','101','95','100','1'],'elapsed_ms'=>1000]];
$buy=['type'=>'evaluate','lifecycle'=>'m6.1c','symbol'=>'BTC/USD','action'=>'buy','time_ms'=>1000,'expires_at_ms'=>3000,
    'q3bar'=>'1','next_evaluation_ms'=>2000,'intelligence'=>['signal'=>$signal]];
$session=new BackupSession(fn($body)=>['context_id'=>'fixture','model_id'=>'model','projected_at_ms'=>$body['projected_at_ms'],
    'comparable'=>true,'action'=>'buy','price'=>$body['candle'][4],'confidence'=>0.7]);
$engine=new TwoOrderEngine($config,null,$session);
$engine->apply($book);$engine->apply($buy);
checkLifecycle(count($engine->state['orders'])===2,'Independent paper roles');
$engine->apply(['time_ms'=>1100,'asks'=>[['102','0']]]+$book);
$review=['time_ms'=>1100,'next_evaluation_ms'=>2100]+$buy;
$review['intelligence']['signal']['backup_context']['candles'][0][3]='93';
$before=$engine->state;
$engine->apply($review);
checkLifecycle($engine->state['orders']['order-1']['status']==='cancelling' && $engine->state['orders']['order-2']['status']==='open','Selective cancellation');
$review['intelligence']['signal']['backup_answers']=$session->trace['requests'];
$replay=new TwoOrderEngine($config,$before);$replay->apply($review);
$race=clone $engine;
$race->apply(['type'=>'trade','symbol'=>'BTC/USD','side'=>'sell','price'=>'100','quantity'=>'1','time_ms'=>1150]);
$clock=['type'=>'clock','time_ms'=>1200];$race->apply($clock);
checkLifecycle(count($race->state['orders'])===2 && $race->state['orders']['order-1']['status']==='filled','Fill wins cancellation without replenishment');
$engine->apply($clock);$replay->apply($clock);
checkLifecycle($engine->state['orders']['order-2']['parent']==='order-3' && $engine->state['orders']['order-3']['role']==='main','Only Main replaced after cancellation');
checkLifecycle($engine->state['orders']===$replay->state['orders'],'Review evidence replays offline');

$lots=$config;
$lots['balances']['BTC']='105';
$lots['opening_lots']=[['symbol'=>'BTC/USD','quantity'=>'105','unit_cost'=>'70']];
$lots['markets']['BTC/USD']['minimum_amount']='10';
$lots['markets']['BTC/USD']['amount_step']='1';
$sell=new TwoOrderEngine($lots);
$sell->apply(['bids'=>[['97','0']]]+$book);
$sell->apply(['target_quantity'=>'100','action'=>'sell']+$buy);
checkLifecycle(count($sell->state['orders'])===1 && D::cmp($sell->state['orders']['order-1']['quantity'],'105')===0,
    'One profitable Main absorbs the eligible SELL remainder');
$lots['opening_lots'][]=['symbol'=>'BTC/USD','quantity'=>'1','unit_cost'=>'150'];
$lots['balances']['BTC']='106';
$sell=new TwoOrderEngine($lots);$sell->apply($book);
$sell->apply(['target_quantity'=>'100','action'=>'sell']+$buy);
checkLifecycle(!$sell->state['orders'],'Dedusting cannot skip an unprofitable newest lot');
$low=$config;
$low['balances']['USD']='55';
$low['markets']['BTC/USD']['minimum_cost']='10';
$low['markets']['BTC/USD']['risk_factor']='1';
$single=new TwoOrderEngine($low);$single->apply($book);
$single->apply(['target_quantity'=>'0.5']+$buy);
checkLifecycle(count($single->state['orders'])===1 && D::cmp($single->free('USD'),'0')===0,'BUY consumes residual allocation when a minimum Backup is unaffordable');
$low['balances']['USD']='110';
$low['markets']['BTC/USD']['risk_factor']='0.5';
$double=new TwoOrderEngine($low,null,$session);$double->apply($book);
$double->apply(['target_quantity'=>'0.5']+$buy);
checkLifecycle(count($double->state['orders'])===2 && D::cmp($double->state['orders']['order-1']['quantity'],'0.5')===0
    && D::cmp($double->state['orders']['order-2']['quantity'],'0.11')===0,'BUY tops up only to the first legal Backup increment');

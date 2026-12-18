<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M4\{Decimal as D,Settings,TwoOrderEngine};
use Trademinator\Client\M5\Journal;
use Trademinator\Client\M6\Operations;

function checkView(bool $ok,string $name):void {
    if (!$ok) { throw new RuntimeException($name); }
    echo "PASS $name\n";
}

$dir=sys_get_temp_dir().'/m61b-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $now=(int)floor(microtime(true)*1000);
    $symbol='XRP/CAD';
    $config=Settings::validate(['account'=>'fixture','source_exchange'=>'ndax','execution_exchange'=>'ndax','reporting_currency'=>'CAD',
        'balances'=>['CAD'=>'1000','XRP'=>'0'],'markets'=>[$symbol=>['tick_size'=>'0.01','amount_step'=>'0.01','minimum_amount'=>'1','minimum_cost'=>'1']]]);
    $engine=new TwoOrderEngine($config);
    $engine->apply(['type'=>'book','symbol'=>$symbol,'time_ms'=>$now,'bids'=>[['1.99','10']],'asks'=>[['2.01','10']]]);
    foreach (['main'=>'1.98','backup'=>'1.95'] as $role=>$price) {
        $engine->state['orders'][$role]=['symbol'=>$symbol,'id'=>$role,'role'=>$role,'side'=>'buy','price'=>$price,
            'parent'=>$role==='backup'?'main':null,'remaining'=>'10','filled'=>$role==='main'?'5':'0','quantity'=>$role==='main'?'15':'10',
            'reserve_unit'=>$price,'reserve_currency'=>'CAD','status'=>'open'];
    }
    $engine->state['decisions'][]=['symbol'=>$symbol,'reason'=>'submitted','time_ms'=>$now,'intelligence'=>[
        'signal'=>['model_id'=>'test-model','action'=>'buy','confidence'=>0.8,'backup_context'=>['context_id'=>'secret-value']]],
        'backup'=>['reason'=>'accepted','requests'=>[['evidence'=>'secret-value']],'forecast'=>['projection'=>'1.95']]];
    $run=['state'=>$engine->state,'config'=>$config,'simulation_uuid'=>'fixture-1'];
    $paper=Operations::paper($run,'paper-one',[$symbol=>$now+5000]);
    $m=$paper['markets'][0];
    checkView(D::cmp($m['current'],'2')===0 && $m['next']===$now+5000,'Paper midpoint and independent deadline');
    checkView(D::cmp($paper['wallet'][0]['free'],'960.7')===0 && D::cmp($paper['wallet'][0]['used'],'39.3')===0,'Outstanding paper amounts reserved once');
    checkView($m['orders'][1]['parent']==='main' && D::cmp($m['orders'][1]['percent'],'-2.5')===0,'Role links and signed distance');
    checkView($m['decision']['attempts']===1 && $m['decision']['forecast']['projection']==='1.95','Decision inspector reports bounded inference evidence');
    checkView($run['state']===$engine->state,'View leaves simulation unchanged');

    $db=new Database(':memory:');
    $ledger=new Ledger($db);
    $journal=new Journal($dir.'/live');
    $status=[];
    foreach (['Trading','Second'] as $label) {
        $id=$ledger->createAccount('ndax',$label);
        $mid=$ledger->registerMarket($id,$symbol,'XRP','CAD');
        $ledger->recordOrder(['account_id'=>$id,'market_id'=>$mid,'exchange_order_id'=>'42','side'=>'BUY','quantity'=>'10','price'=>'1.9']);
        if ($label==='Trading') {
            $journal->remember(['account_id'=>$id,'exchange'=>'ndax','symbol'=>$symbol],'42',['role'=>'backup','side'=>'buy','price'=>'1.9'],'41',null,$now+60000);
        }
        $status['exchange']['accounts'][$id]=['state'=>'READY','at_ms'=>$now,'adjustment_token'=>'secret-value',
            'balances'=>['CAD'=>['free'=>'81','used'=>'19','total'=>'100','other'=>'secret-value']],
            'quotes'=>[$symbol=>['last'=>'2','timestamp'=>$now]]];
    }
    $changes=$db->pdo()->query('SELECT total_changes()')->fetchColumn();
    $view=Operations::snapshot($db->pdo(),$dir,$status,[$paper]);
    $accounts=array_column($view['accounts'],null,'label');
    checkView(count($view['accounts'])===3 && $view['accounts'][0]['mode']==='paper','Paper and exchange accounts remain separate');
    checkView($accounts['Trading']['markets'][0]['orders'][0]['parent']==='41','Live Backup linked by journal identity');
    checkView($accounts['Second']['markets'][0]['orders'][0]['role']==='unidentified','Same order ID on another account is never adopted');
    checkView($accounts['Trading']['wallet'][0]['free']==='81','Exchange free balance requires no second deduction');
    checkView(!str_contains(json_encode($view),'secret-value'),'No raw context, wallet extras, or adjustment token');
    checkView($db->pdo()->query('SELECT total_changes()')->fetchColumn()===$changes,'Dashboard does not modify the ledger');
    $many=Operations::snapshot($db->pdo(),$dir,[],array_fill(0,500,$paper));
    checkView(strlen(json_encode($many))<500000 && in_array('snapshot_truncated',$many['warnings'],true),'Frame budget discloses truncation');
} finally {
    unset($journal,$db,$ledger);
    Backup::removeTree($dir);
}

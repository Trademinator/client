<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Accounting,NdaxMovements,Numbers,Reconciler,Settings,TransferReviews,Transfers};

function dustAssert(bool $ok,string $label): void {
    if (!$ok) { throw new RuntimeException("FAIL ".$label); }
    echo "PASS ".$label.PHP_EOL;
}
function dustReject(Closure $call,string $label): void {
    try { $call(); } catch (RuntimeException $e) { dustAssert(true,$label); return; }
    dustAssert(false,$label);
}
$fixture=new ccxt\async\ndax(['number'=>'strval']);
$rows=[];
$time=1700000000000;
foreach ([
    ['CAD','Other','0.06',0],['USDT',109,'0.00042',100],['DOGE',109,'6.228',148],
    ['BTC',110,'0.000010801725756',197],['BTC',111,'0.00000021603451512',233],
    ['ADA',109,'0.0342',4000],['BTC',110,'0.00000018878058',4059],['BTC',111,'0.0000000037756116',4097]
] as $i=>[$asset,$type,$n,$ms]) {
    $in=$type===110 || $type==='Other';
    $fixture->currencies_by_id[$asset]=['code'=>$asset,'id'=>$asset];
    $rows[]=$fixture->parse_ledger_entry(['TransactionId'=>100+$i,'AccountId'=>42,'ReferenceId'=>200+$i,
        'ReferenceType'=>$i?'ManualEntry':'Transfer','TransactionType'=>$type,'ProductId'=>$asset,
        'CR'=>$in?$n:'0','DR'=>$in?'0':$n,'TimeStamp'=>$time+$ms]);
}
$fixture->close();
$collect=static function(array $rows,int $since=0):array {
    $ops=$labels=[];
    NdaxMovements::collect($rows,$since,$ops,$labels);
    return [$ops,$labels];
};
[$ops,$labels]=$collect(array_reverse($rows));
dustAssert(count($ops)===6 && count($labels)===1,'Two conversions and one pending receipt');
dustAssert($collect($rows)===[$ops,$labels],'Stable identities across reversed input');
dustAssert(count($collect($rows,$time+3000)[0])===2,'History boundary excludes completed groups');
dustReject(fn()=>$collect($rows,$time+120),'Missing first source at cutoff rejected');
dustReject(fn()=>$collect($rows,$time+155),'Split group rejected');
dustReject(fn()=>$collect([...$rows,$rows[1]]),'Duplicate posting rejected');
dustReject(fn()=>$collect(array_slice($rows,0,-1)),'Missing fee rejected');
foreach ([['currency'=>'CAD'],['timestamp'=>$time+197],['timestamp'=>$time+2000],['amount'=>'1'],
    ['direction'=>'in'],['account'=>'43'],['ndaxTransactionType'=>'999']] as $change) {
    $bad=$rows;
    $bad[4]=$change+$bad[4];
    dustReject(fn()=>$collect($bad),'Rejected inconsistent '.array_key_first($change));
}
$db=new Database(':memory:');
$ledger=new Ledger($db);
$id=$ledger->createAccount('ndax','Fixture');
$settings=Settings::validate(['accounts'=>[['account_id'=>$id,'valuation_quote'=>'CAD','history_since_ms'=>0,
    'api_key_env'=>'TEST_KEY','secret_env'=>'TEST_SECRET']]]);
$policy=$settings['accounts'][0];
$prices=[];
foreach (['USDT'=>['0.00042','1'],'DOGE'=>['6.228','0.1'],'ADA'=>['0.0342','2']] as $asset=>[$amount,$price]) {
    $key='deposit:'.$asset;
    $ops[$key]=['kind'=>'deposit','id'=>$key,'currency'=>$asset,'amount'=>$amount,'fees'=>[],
        'timestamp'=>$time-10000,'txid'=>null,'address'=>null,'network'=>null,'tag'=>null];
    $prices[$key]=['price'=>$price,'estimated'=>false,'source'=>'user'];
}
$batch=['orders'=>[],'trades'=>[],'operations'=>array_values($ops),'transfer_labels'=>$labels,'prices'=>$prices,
    'at_ms'=>$time+5000,'since_ms'=>0,'complete'=>true,'markets'=>[],
    'balances'=>['BTC'=>['total'=>'0.00001077069620928'],'CAD'=>['total'=>'0.06']]];
$review=new TransferReviews($db);
$review->observe($id,$batch);
$pending=$review->pending($id);
dustAssert($pending['count']===1 && $pending['items'][0]['amount']==='0.06','Receipt awaits operator');
$ref=$pending['items'][0]['ref'];
dustReject(fn()=>$review->acknowledgeNdax('other',$ref),'Receipt bound to account');
$recon=new Reconciler($db);
$recon->validateInventory($id,$batch,$policy);
dustAssert($recon->apply($id,$batch,$policy)['reconciled'],'Exact posted BTC and fee arithmetic');
$rev=$db->revision($id);
$accounting=new Accounting($db);
$btc=$accounting->market($id,'BTC/CAD');
$costs=array_column($ledger->marketLots($btc['id']),'cost_amount');
sort($costs,SORT_STRING);
dustAssert($costs===['0.0684','0.62322'],'Combined LIFO costs carried into net proceeds');
dustAssert((new \Trademinator\Client\M3\ReplayScope($db))->markets($id,[$btc['id']])===null,'Dust conversion dependencies require full replay even when only the credited market changes');
$batch['movement_scope']=['account'=>$id,'exchange'=>'ndax','since_ms'=>0];
foreach (['missing','revision','expired'] as $case) {
    $desk=new Trademinator\Client\M3\ReviewDesk($db);
    $receiptView=fn()=>$desk->view($id,['state'=>'READY'],0);
    $ticket=array_column($receiptView()['items'],'acknowledge')[0];
    $desk->request($id,'acknowledge',$ticket,'',true);
    $fresh=$batch;
    if ($case==='missing') { $fresh['transfer_labels']=[]; }
    if ($case==='expired') {
        $property=new ReflectionProperty($desk,'receipts');
        $pendingIntent=$property->getValue($desk);
        $pendingIntent[$id]['expires']=0;
        $property->setValue($desk,$pendingIntent);
    }
    if ($case==='revision') { $db->pdo()->exec('UPDATE exchange_accounts SET revision=revision+1'); }
    $desk->finishReceipt($id,$fresh);
    dustAssert($receiptView()['outcome']==='review_stale' && !$desk->waiting($id)
        && $review->pending($id)['count']===1,'Stale receipt remains pending: '.$case);
    if ($case==='revision') { $db->pdo()->exec('UPDATE exchange_accounts SET revision=revision-1'); }
}
foreach (['denied','success'] as $case) {
    $client=new class {
        public React\Promise\Deferred $pending;
        public function wsCapabilities():array { return []; }
        public function snapshot(array $context):object { return ($this->pending=new React\Promise\Deferred())->promise(); }
        public function resetRest():void {}
        public function close():void {}
    };
    $runtime=new Trademinator\Client\M3\Runtime($db,$settings,fn()=>$client);
    $runtime->tick();
    $view=fn()=>$runtime->reviews('reviews.account',['account'=>$id]);
    $args=['account'=>$id,'action'=>'acknowledge','ticket'=>array_column($view()['items'],'acknowledge')[0],'confirm'=>true];
    $submit=fn($overrides=[])=>$runtime->reviews('reviews.action',$overrides+$args);
    dustReject(fn()=>$submit(['confirm'=>false]),'Explicit confirmation remains mandatory');
    dustReject(fn()=>$submit(['ticket'=>str_repeat('0',64)]),'Invalid receipt ticket refused');
    dustAssert($submit()['outcome']==='review_queued' && $review->pending($id)['count']===1,'Receipt waits during synchronization');
    dustReject(fn()=>$submit(),'Duplicate receipt refused');
    if ($case==='denied') {
        $client->pending->reject(new ccxt\PermissionDenied('fixture'));
        dustAssert($view()['state']==='AUTH_BLOCKED' && $view()['outcome']==='review_failed'
            && $review->pending($id)['count']===1,'Permission failure cancels receipt');
        dustReject(fn()=>$submit(),'Blocked account cannot resubmit');
    } else {
        $client->pending->resolve($batch);
        dustAssert($view()['outcome']==='review_acknowledged' && $review->pending($id)['count']===0
            && $db->revision($id)===$rev,'Successful sync acknowledges once without financial changes');
        dustReject(fn()=>$submit(),'Receipt cannot be replayed');
    }
    $runtime->close();
}
dustAssert($db->pdo()->query("SELECT reason FROM transfer_labels WHERE status='explained'")->fetchColumn()==='ndax_receipt_origin_unknown','Acknowledge without inventing origin');
$review->observe($id,$batch);
dustAssert($review->pending($id)['count']===0 && $db->revision($id)===$rev,'Decision survives observation without financial changes');
dustReject(fn()=>$review->acknowledgeNdax($id,$ref),'Repeated acknowledgement rejected');
dustAssert($recon->apply($id,$batch,$policy)['reconciled'] && $db->revision($id)===$rev,'Idempotent accounting');
// A reviewed carry remains derived from its sources on the next rebuild.
$correction=new \Trademinator\Client\M3\FinancialCorrection($db,sys_get_temp_dir().'/dust-'.bin2hex(random_bytes(12)));
$audit=$correction->audit(); $plan=$audit['plan']; $plan['reason']='Fixture replay';
foreach ($audit['price_reviews'] as $oid=>$row) {
    $plan['operations'][$oid]=['action'=>'retain','reason'=>'Fixture source lots'];
}
$prepared=$correction->prepare($plan)['database'];
$reviewed=$prepared->pdo()->query("SELECT metadata_json FROM operations WHERE json_extract(metadata_json,'$.m3.basis.source')='ndax_dust'")->fetchAll();
dustAssert(count($reviewed)===2 && !array_filter($reviewed,static fn($row)=>
    (Numbers::decode($row['metadata_json'])['m3']['basis']['semantics']??null)!==\Trademinator\Client\M3\FinancialSemantics::VERSION),
    'Two verified dust bases retain their reviewed version after replay');
$debit=$accounting->rows("SELECT id FROM operations WHERE kind='withdrawal' LIMIT 1")[0]['id'];
$dest=$ledger->createAccount('fixture','Other');
$destOp=$ledger->recordOperation(['account_id'=>$dest,'exchange_operation_id'=>'external','kind'=>'deposit',
    'currency'=>'USDT','amount'=>'0.00042','occurred_at'=>Numbers::iso($time+6000)]);
dustReject(fn()=>(new Transfers($db,$settings))->link($debit,$destOp,true),'Dust cannot be linked as a wallet transfer');
$trade=['symbol'=>'BTC/CAD','side'=>'SELL','timestamp'=>$time+6000,'amount'=>'0.00001077069620928','cost'=>'1','price'=>'1'];
$batch['at_ms']=$time+7000;
$batch['orders'][]=$trade+['id'=>'O','status'=>'filled','type'=>'MARKET','filled'=>$trade['amount'],'client_order_id'=>null];
$batch['trades'][]=$trade+['id'=>'T','order'=>'O','fees'=>[]];
$batch['balances']=['CAD'=>['total'=>'1.06']];
dustAssert($recon->apply($id,$batch,$policy)['reconciled'],'Subsequent sale consumes both converted lots');
dustAssert(count($accounting->rows("SELECT * FROM buys_vs_sells WHERE account_id=?",[$id]))===2,'Sale has two source allocations');
$bad=$batch;
$bad['operations'][1]['ndax_dust']['credit']['amount']='1';
dustReject(fn()=>$recon->apply($id,$bad,$policy),'Rewritten evidence rejected');

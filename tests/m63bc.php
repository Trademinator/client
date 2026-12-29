<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Backup,Config,Paths};
use Trademinator\Client\M6\{Auth,Foundation,Operators,OperatorReports,Registry,Settings};

function bc(bool $ok,string $name):void { if(!$ok)throw new RuntimeException('FAIL '.$name);echo "PASS $name\n"; }
function refused(callable $fn,string $code):void {
    try {$fn();}catch(RuntimeException $e){bc($e->getMessage()===$code,'Denied: '.$code);return;}
    throw new RuntimeException('Expected '.$code);
}
$root=sys_get_temp_dir().'/m63bc-'.bin2hex(random_bytes(8));mkdir($root,0700);
$old=[];
foreach(['HOME','XDG_DATA_HOME','LOCALAPPDATA'] as $key){$old[$key]=getenv($key);putenv($key.'='.$root);}
$now=time();$web=null;
try {
    $store=new Operators($root.'/operators',static function()use(&$now):int{return $now;});
    $policy=['role'=>'Observer','scope'=>['accounts'=>['a1'],'exchanges'=>['kraken'],'modes'=>['live'],'symbols'=>['*']]];
    $pair=$store->begin();$code=$pair['code'];
    bc(!str_contains(json_encode($store->listing()),$code),'Pairing secrets never appear in listing');
    refused(fn()=>$store->approve($pair['id'],'101','Observer',$policy),'pairing_unavailable');
    $claim=$store->claim($code,'101');
    refused(fn()=>$store->claim($code,'102'),'pairing_unavailable');
    refused(fn()=>$store->approve($pair['id'],'102','Wrong identity',$policy),'pairing_unavailable');
    $observer=$store->approve($pair['id'],'101','Observer',$policy);
    refused(fn()=>$store->approve($pair['id'],'101','Duplicate',$policy),'pairing_unavailable');
    bc($observer['version']===1&&$observer['context']===[],'Explicit approval establishes versioned grants');
    $pair=$store->begin();$store->claim($pair['code'],'202');
    $accountant=$store->approve($pair['id'],'202','Accountant',['role'=>'Accountant']+['scope'=>$policy['scope']]);
    $expired=$store->begin();$now+=601;
    refused(fn()=>$store->claim($expired['code'],'303'),'pairing_unavailable');
    for($i=0;$i<5;$i++)refused(fn()=>$store->claim('bad-code','404'),'pairing_unavailable');
    refused(fn()=>$store->claim('bad-code','404'),'rate_limited');
    bc(!str_contains(json_encode($store->history()),$code)&&!str_contains(json_encode($store->history()),'bad-code'),'Audit excludes pairing codes and input');
    refused(fn()=>Operators::policy(['role'=>'Observer','scope'=>['accounts'=>['*','a1']]]),'invalid_arguments');
    refused(fn()=>Operators::policy(['role'=>'Observer','allow'=>['withdraw'],'scope'=>$policy['scope']]),'invalid_arguments');
    $market=['id'=>'m1','symbol'=>'BTC/USD','state'=>'ready','current'=>'100','warning'=>'sensitive internal message',
        'orders'=>[['id'=>'order','side'=>'buy','quantity'=>'1.000000000000000001','model_id'=>'private','secret'=>'private']],
        'decision'=>['model_id'=>'private','forecast'=>'private'],'secret'=>'private'];
    $snapshot=['time'=>100,'accounts'=>[
        ['id'=>'a1','label'=>'Permitted','exchange'=>'kraken','mode'=>'live','state'=>'ready','wallet'=>[['currency'=>'USD','total'=>'12.34567890123456789','secret'=>'private']],'markets'=>[$market]],
        ['id'=>'a2','label'=>'Forbidden','exchange'=>'kraken','mode'=>'live','wallet'=>[['currency'=>'USD','total'=>'999999']],'markets'=>[$market]],
        ['id'=>'a1','label'=>'Wrong exchange','exchange'=>'binance','mode'=>'live','markets'=>[$market]],
        ['id'=>'paper-a','exchange'=>'kraken','mode'=>'paper','simulation'=>'simulation-1','markets'=>[$market]],
    ],'warnings'=>[],'secret'=>'private'];
    $calls=[];$mutate=false;
    $provider=function(string $command,array $args)use(&$calls,$snapshot,$store,&$mutate,$policy):array{
        $calls[]=[$command,$args];
        if($command==='operations.snapshot')return $snapshot;
        if($mutate){$mutate=false;$store->update('202',1,'Changed',['role'=>'Accountant','scope'=>$policy['scope']]);}
        return match($command){
            'orders.history'=>['orders'=>[['account'=>'a1','mode'=>'live','symbol'=>'BTC/USD','id'=>'o1','price'=>'12.34567890123456789','quantity'=>'1',
                'decision'=>['action'=>'buy','model_id'=>'private'],'fills'=>[['quantity'=>'1','profit'=>'0.1234567890123456789','secret'=>'private']],
                'secret'=>'private']],'more'=>false,'page'=>0],
            'performance.read'=>['currency'=>'USD','mode'=>'live','accounts'=>1,'period'=>['summary'=>['profit'=>'0.1234567890123456789','balance'=>'500.125','secret'=>'private'],
                'series'=>[['date'=>'2026-12-29','profit'=>'0.1234567890123456789','secret'=>'private']],
                'portfolio'=>[['date'=>'2026-12-29','open'=>'500.1','high'=>'501.2','low'=>'499.3','close'=>'500.125']],
                'transactions'=>[['at'=>123,'venue'=>'kraken','kind'=>'deposit','asset'=>'USD','amount'=>'10.123','converted'=>'10.123','direction'=>'deposit']],
                'inventory'=>[['venue'=>'kraken','symbol'=>'BTC/USD','quantity'=>'1','cost'=>'10','oldest'=>123,'mark'=>'11','liquidation'=>'10.5','breakEven'=>'10.1','marketGain'=>'1','netGain'=>'0.5']]],'warnings'=>['shortened']],
            'chart.read'=>['candles'=>[[1700000000000,'10','12','9','11','1']],'period'=>'1h','period_ms'=>3600000,'model_id'=>'private','incomplete'=>true],
            'reviews.account'=>['account'=>'a1','items'=>[['currency'=>'USD','amount'=>'12','confirm'=>'secret-ticket','token'=>'private']],'page'=>0,'total'=>1],
            default=>throw new RuntimeException('Unexpected service'),
        };
    };
    $reports=new OperatorReports($store,$provider,['id'=>'instance-1','name'=>'Fixture']);
    $view=$reports->read('101',1,'overview');
    $json=json_encode($view);
    bc(count($view['data']['accounts'])===1&&!str_contains($json,'Forbidden')&&!str_contains($json,'Wrong exchange')&&!str_contains($json,'private'),'Scopes and projections remove other accounts and private fields');
    bc(!isset($view['data']['accounts'][0]['wallet'])&&!isset($view['data']['accounts'][0]['markets'][0]['orders']),'Observer cannot learn wallet/order fields through overview');
    $view=$reports->read('202',1,'overview');
    bc($view['data']['accounts'][0]['wallet'][0]['total']==='12.34567890123456789','Accountant on same account sees exact permitted balance');
    $count=count($calls);refused(fn()=>$reports->read('101',1,'orders',['account'=>'a1','mode'=>'live']),'operator_denied');
    bc(count($calls)===$count,'Denied capability never calls a report service');
    foreach(['withdraw','orders.enter','reviews.confirm'] as $write)refused(fn()=>$reports->read('202',1,$write),'operator_denied');
    $count=count($calls);refused(fn()=>$reports->read('202',1,'orders',['account'=>'a2','mode'=>'live']),'operator_denied');
    bc(count($calls)===$count+1&&end($calls)[0]==='operations.snapshot','Disallowed account never reaches orders provider');
    refused(fn()=>$reports->read('202',1,'performance',['account'=>'a1','mode'=>'live','exchange'=>'binance']),'operator_denied');
    bc(!str_contains(json_encode($reports->targets('202',1)),'12.34567890123456789'),'Discovery never exposes financial values');
    $order=$reports->read('202',1,'orders',['account'=>'a1','mode'=>'live','symbol'=>'BTC/USD']);
    bc($order['data']['orders'][0]['price']==='12.34567890123456789'&&!str_contains(json_encode($order),'private'),'Orders preserve exact values and redact unknown fields');
    $performance=$reports->read('202',1,'performance',['account'=>'a1','mode'=>'live','currency'=>'USD']);
    bc($performance['data']['period']['summary']['profit']==='0.1234567890123456789'&&$performance['partial'],'Shared performance values and partial warning preserved');
    bc($performance['data']['period']['portfolio'][0]===['date'=>'2026-12-29','open'=>'500.1','high'=>'501.2','low'=>'499.3','close'=>'500.125'],'Portfolio rows retain exact OHLC values');
    bc($performance['data']['period']['transactions'][0]['converted']==='10.123'&&$performance['data']['period']['inventory'][0]['netGain']==='0.5','Movement and inventory report values remain daemon-owned');
    $paperPair=$store->begin();$store->claim($paperPair['code'],'505');
    $store->approve($paperPair['id'],'505','Paper observer',['role'=>'Observer','scope'=>['accounts'=>['paper-a'],'exchanges'=>['kraken'],'modes'=>['paper'],'symbols'=>['BTC/USD']]]);
    refused(fn()=>$reports->read('505',1,'charts',['account'=>'paper-a','mode'=>'paper','simulation'=>'wrong','symbol'=>'BTC/USD']),'operator_denied');
    $paperChart=$reports->read('505',1,'charts',['account'=>'paper-a','mode'=>'paper','simulation'=>'simulation-1','symbol'=>'BTC/USD']);
    bc($paperChart['scope']['simulation']==='simulation-1'&&$paperChart['data']['candles'][0][1]==='10','Paper identity and simulation remain explicit through chart service');
    $review=$reports->read('202',1,'reviews',['account'=>'a1','mode'=>'live']);
    bc(!str_contains(json_encode($review),'secret-ticket')&&!str_contains(json_encode($review),'private'),'Read-only reviews never disclose action tickets');
    $context=['account'=>'a1','mode'=>'live','symbol'=>'BTC/USD','format'=>'json'];
    bc($reports->context('101',1,$context)['context']===$context,'Validated non-secret context persists');
    refused(fn()=>$reports->context('101',1,$context+['quantity'=>'1']),'invalid_arguments');
    refused(fn()=>$reports->context('101',1,['account'=>'a2','mode'=>'live']),'operator_denied');
    bc((new Operators($root.'/operators'))->get('101')['context']===$context,'Context survives reopening storage');
    $store->update('101',1,'Observer narrowed',['role'=>'Observer','scope'=>array_replace($policy['scope'],['symbols'=>['BTC/USD']])]);
    bc($store->get('101')['context']===[],'Permission update invalidates context');
    refused(fn()=>$store->update('101',1,'Stale',$policy),'operator_conflict');
    refused(fn()=>$reports->read('101',1,'overview'),'operator_denied');
    $mutate=true;refused(fn()=>$reports->read('202',1,'orders',['account'=>'a1','mode'=>'live']),'operator_denied');
    bc($store->get('202')['version']===2,'In-flight permission change rejects completed result');
    $store->revoke('202',2);$count=count($calls);
    refused(fn()=>$reports->read('202',2,'orders',['account'=>'a1','mode'=>'live']),'operator_denied');
    bc(count($calls)===$count,'Revoked operator cannot read cached or fresh data');
    bc(count($store->history('202',true))>=1,'Warnings identify denied/revoked operator without raw arguments');
    $pair=$store->begin();$store->claim($pair['code'],'202');$renewed=$store->approve($pair['id'],'202','Repaired',['role'=>'Accountant','scope'=>$policy['scope']]);
    bc($renewed['version']===4,'Re-pair never reuses an old permission version');
    $store->update('202',4,'Restricted',['role'=>'Accountant','scope'=>array_replace($policy['scope'],['symbols'=>['BTC/USD']])]);
    refused(fn()=>$reports->read('202',5,'performance',['account'=>'a1','mode'=>'live','symbol'=>'BTC/USD']),'operator_denied');
    refused(fn()=>$reports->read('202',5,'wallets'),'operator_denied');
    bc(!str_contains(json_encode($store->activity()),$code),'Activity projection does not reveal secrets');

    // Exercise real Foundation authentication and proof, with synthetic providers only.
    $config=new Config(['data_dir'=>$root.'/foundation','web_ui'=>['name'=>'Operators fixture','bind'=>'127.0.0.1']]);
    (new Paths($config))->ensure();$password=bin2hex(random_bytes(16));
    (new Auth(Settings::directory($config->dataDir)))->provision($password,false);
    $web=new Foundation($config,static fn()=>['state'=>'running'],commercialCommand:$provider);
    $web->start();
    $req=static fn($client,$command,$args=[])=>$web->request($client,['v'=>1,'id'=>$command,'command'=>$command,'args'=>$args]);
    foreach(array_keys(Registry::describe()) as $command){
        if(!str_starts_with($command,'operators.'))continue;
        bc(($req('guest-'.$command,$command)['error']??null)==='authentication_required','Anonymous denied '.$command);
    }
    bc($req('admin','auth.login',['password'=>$password])['ok'],'Administrator login');
    bc(($req('admin','operators.pair',['confirm'=>true])['error']??null)==='reauthentication_required','Pairing preserves fresh proof');
    bc($req('admin','auth.reauthenticate',['password'=>$password])['ok'],'Fresh administrator proof');
    bc(($req('admin','operators.pair')['error']??null)==='confirmation_required','Explicit approval preserved');
    bc($req('admin','auth.reauthenticate',['password'=>$password])['ok'],'Rejected action consumes proof; obtain a new proof');
    $response=$req('admin','operators.pair',['confirm'=>true]);
    bc($response['ok']&&isset($response['data']['code']),'Authenticated confirmed pairing creation');
    bc(($req('admin','operators.claim',['code'=>$response['data']['code'],'identity'=>'123'])['error']??null)==='unknown_command','No browser identity-claim endpoint');
    bc(!str_contains(json_encode($req('admin','operators.list')),$response['data']['code']),'Protocol listing never returns code');
    foreach(['telegram','text','cli'] as $interface)refused(fn()=>Registry::validate('operators.list',[],$interface),'unknown_command');
    echo "M6.3B/C authorization and reporting checks passed.\n";
} finally {
    $web?->close();
    unset($store,$reports);
    foreach($old as $key=>$value)putenv($value===false?$key:$key.'='.$value);
    Backup::removeTree($root);
}

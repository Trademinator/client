<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup, Config, Database, Ledger, Paths};
use Trademinator\Client\M2\{Emergency, CommercialState as State, CommercialRuntime, ServerApi};
use Trademinator\Client\M4\{CommercialPaper, Decimal};
use Trademinator\Client\M6\Registry;

$checks = 0;
function check(bool $ok, string $label): void { global $checks; if (!$ok) { throw new RuntimeException($label); } ++$checks; echo "PASS $label\n"; }
function refuses(callable $fn, string $label): void { try { $fn(); } catch (Throwable) { check(true, $label); return; } check(false, $label); }
function snapshot(int $now, bool $paid = true): array {
    return ['protocol_version'=>1, 'live_disclosures_current'=>true, 'checked_at'=>gmdate('Y-m-d\TH:i:s\Z', $now), 'heartbeat_seconds'=>900, 'ever_funded'=>true,
        'markets'=>[['id'=>'11111111-1111-4111-8111-111111111111','subscription_id'=>'22222222-2222-4222-8222-222222222222',
            'exchange'=>'bitso','symbol'=>'XRP/USD','state'=>'active','owned_by_this_instance'=>true,'paid'=>$paid,
            'paid_until'=>gmdate('Y-m-d\TH:i:s\Z',$now+1800),'free_fallback'=>!$paid,'renewal_enabled'=>true,
            'permissions'=>['intelligence'=>true,'paper_trading'=>true,'live_trading'=>$paid]]], 'meta'=>['credits'=>['balance'=>0]]];
}
final class TransportFixture {
    public array $sent = [], $responses = [];
    public function start(string $id,string $path,string $method='GET',?array $body=null): void { $this->sent[]=compact('id','path','method','body'); }
    public function poll(): array { $r=$this->responses; $this->responses=[]; return $r; }
    public function cancelAll(): void {}
    public function pending(): int { return 0; }
    public function answer(array $data,int $status=200): void { $this->responses[]=['request_id'=>end($this->sent)['id'],'status'=>$status,'body'=>json_encode($data),'error'=>null]; }
}
$root = sys_get_temp_dir().'/tm-com3-'.bin2hex(random_bytes(8));
Backup::ensureDirectory($root);
putenv('TM_COM3_KEY=offline-test-secret');
try {
    $config=new Config(['data_dir'=>$root,'server_url'=>'https://server.invalid','server_api_key_env'=>'TM_COM3_KEY']);
    $id=State::instance($root);
    check($id===State::instance($root),'Instance identity survives restart independently of Web UI');
    check(State::balance(['meta'=>['credits'=>['balance'=>0]]])===0 && State::balance(['meta'=>['credits'=>['balance'=>'7']]])===null,'Balance accepts authoritative zero and rejects coerced values');
    $now=time(); $paid=snapshot($now);
    check(State::permits($paid,'bitso','XRP/USD','live_trading',$now),'Unexpired paid time remains valid with a zero wallet');
    check(!State::permits(snapshot($now,false),'bitso','XRP/USD','live_trading',$now),'Free fallback never permits a new real trade');
    check(State::permits(snapshot($now,false),'bitso','XRP/USD','paper_trading',$now),'Free fallback permits isolated paper operation');
    check(!State::permits($paid,'kraken','XRP/USD','live_trading',$now),'Permission is exchange scoped');
    check(!State::permits($paid,'bitso','XRP/USD','live_trading',$now+120),'Stale authority fails closed');
    $expired=$paid; $expired['markets'][0]['paid_until']=gmdate('Y-m-d\TH:i:s\Z',$now);
    check(!State::permits($expired,'bitso','XRP/USD','live_trading',$now),'Paid time expires at its exact boundary');
    $foreign=$paid;$foreign['markets'][0]['owned_by_this_instance']=false;
    check(!State::permits($foreign,'bitso','XRP/USD','live_trading',$now),'Other instances cannot authorize this daemon');
    check(State::estimate(10,$paid,$now)===10.5,'Estimate includes existing paid time and wallet balance');
    $paid['markets'][0]['renewal_enabled']=false;
    check(State::estimate(10,$paid,$now)===null,'No consuming markets does not invent remaining hours');
    $t=new TransportFixture();$api=new ServerApi($t,$root);$api->markets('error');
    $t->answer(['error'=>['code'=>'forbidden'],'meta'=>['credits'=>['balance'=>9]]],403);
    $reply=$api->poll()[0];check($reply['error']==='http_403' && $reply['credits_balance']===9,'Authenticated errors retain the balance appendix');
    check(State::read(State::directory($root).'/balance.json')['balance']===9,'All API consumers persist balance before handling an authenticated error');
    $events=[];$t=new TransportFixture();$runtime=new CommercialRuntime($config,static function(...$event)use(&$events):void{$events[]=$event;},$t);
    $sub=['subscription_id'=>'22222222-2222-4222-8222-222222222222','exchange'=>'bitso','symbol'=>'XRP/USD','is_active'=>true];
    $local=$sub+['state'=>'ACTIVE'];$targets=['catalog'=>[$sub],'local'=>[$local]];
    $runtime->tick($targets,$now);$t->answer(['protocol_version'=>1,'checked_at'=>gmdate('Y-m-d\TH:i:s\Z',$now),'markets'=>[],'meta'=>['credits'=>['balance'=>2]]]);
    $runtime->tick($targets,$now);
    check(str_ends_with(end($t->sent)['path'],'/claim') && end($t->sent)['body']['instance_id']===$id,'Active market claims use durable instance identity');
    $t->answer(snapshot($now));$runtime->tick($targets,$now);
    check($runtime->status()['balance']===0 && count($t->sent)===2,'Claim reply keeps paid time and does not duplicate the charge');
    $targets['local'][0]['state']='STOPPED';$runtime->tick($targets,$now);
    check(end($t->sent)['method']==='PUT' && end($t->sent)['body']['state']==='stopped','Manual stop sends explicit billing stop');
    $stopped=snapshot($now);$stopped['markets'][0]['state']='stopped';$stopped['markets'][0]['owned_by_this_instance']=false;
    $stopped['meta']['credits']['balance']=100;$t->answer($stopped);$runtime->tick($targets,$now);
    check(count($t->sent)===3,'Replenishment never reclaims a manually stopped market');
    $runtime->command('fallback',['market'=>'33333333-3333-4333-8333-333333333333']);$runtime->tick($targets,$now);
    check(str_ends_with(end($t->sent)['path'],'/fallback'),'Fallback command reaches Server authority');
    check(Registry::validate('fallback',['market'=>'x'],'web')==='reauth','Fallback changes require administrator reauthentication');
    check(Registry::validate('credits',[],'cli')==='read','Credit status is available through CLI');
    $feed=new class { public function conversion(string $from,string $to):array {return ['rate'=>'1.40','observed_at_ms'=>time()*1000];} };
    check(CommercialPaper::initialQuote('USD',$feed)==='1000' && Decimal::cmp(CommercialPaper::initialQuote('CAD',$feed),'1400')===0,'Never-funded paper starts with USD 1000 equivalent');
    $stale=new class { public function conversion(string $from,string $to):array {return ['rate'=>'1.40','observed_at_ms'=>0];} };
    refuses(fn()=>CommercialPaper::initialQuote('CAD',$stale),'Unknown or stale FX cannot invent paper capital');
    check(CommercialPaper::inventory($config,'bitso',['XRP/USD'])===null,'No-key paper does not require a live account');
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);
    $account=$ledger->createAccount('bitso','Fixture',openingBalances:['USD'=>'100','XRP'=>'10']);
    $market=$ledger->registerMarket($account,'XRP/USD','XRP','USD',options:['opening_lots'=>[['id'=>'seed','quantity'=>'10','unit_cost'=>'2','acquired_at'=>'2026-01-01T00:00:00Z']]]);
    $ledger->reconcileAccount($account,['USD'=>'100','XRP'=>'10']);
    Paths::atomicJson(State::directory($root).'/wallet-'.hash('sha256',$account).'.json',['account_id'=>$account,'revision'=>$db->revision($account),'at_ms'=>time()*1000,
        'balances'=>['USD'=>['free'=>'80','used'=>'20','total'=>'100'],'XRP'=>['free'=>'7','used'=>'3','total'=>'10']]]);
    $before=$ledger->marketLots($market);$inventory=CommercialPaper::inventory($config,'bitso',['XRP/USD']);
    check($inventory['balances']===['XRP'=>'7','USD'=>'80'] && $inventory['opening_lots'][0]['quantity']==='7' && $inventory['opening_lots'][0]['unit_cost']==='2','Funded fallback copies free balances and acquisition costs');
    check($before===$ledger->marketLots($market),'Paper initialization leaves real inventory untouched');
    $free=snapshot($now,false);$token=CommercialPaper::token($config,$free,'bitso');
    check($token!=='' && $token===CommercialPaper::token($config,$free,'bitso'),'Restart preserves the funded fallback simulation identity');
    CommercialPaper::token($config,snapshot($now),'bitso');
    check($token!==CommercialPaper::token($config,$free,'bitso'),'A later funded exhaustion gets a separate simulation history');
    $alerts=[];
    $onAlert=static function(string $level,string $event,array $details,string $message)use(&$alerts):void {
        if (str_starts_with($event,'credits_')) { $alerts[]=[$level,$event]; }
    };
    $empty=['catalog'=>[],'local'=>[]];
    $projection=snapshot($now);
    $projection['coverage']=['first_at'=>$now+1800,'last_at'=>$now+5400,'affected'=>1,'renewing'=>31,
        'first_market'=>'bitso · XRP/USD','balance'=>30];
    $projection['meta']['credits']['balance']=30;
    check(State::estimate(30,$projection,$now)===0.5,'31 markets with 30 credits lose first coverage after 30 minutes');
    check(State::estimate(31,$projection,$now)===null,'a new balance invalidates the prior projection');
    $sequence=['ADVISORY'=>'info','WARNING'=>'warning','CRITICAL'=>'critical','PARTIAL_EXHAUSTION'=>'critical','EXHAUSTED'=>'critical','RESTORED'=>'info'];
    foreach ($sequence as $name=>$level) {
        $projection['coverage']['notice']=['id'=>sprintf('01932123-4321-7000-8123-%012d',count($alerts)+1),
            'code'=>'CREDITS_'.$name,'severity'=>$level,'title'=>'Coverage','message'=>'Updated'];
        $before=count($alerts);
        foreach ([1,2] as $attempt) {
            $t=new TransportFixture();$runtime=new CommercialRuntime($config,$onAlert,$t);
            $runtime->tick($empty,$now);$t->answer($projection);$runtime->tick($empty,$now);
        }
        check(count($alerts)===$before+1 && end($alerts)===[$level,'credits_'.strtolower($name)],$name.' is logged once across restarts at the correct level');
    }
    check($runtime->status()['coverage']['last_at']===$now+5400,'CLI retains the final coverage expiry');
    $bad=$projection;$bad['coverage']['last_at']=$now;
    refuses(fn()=>State::validate($bad),'reversed forecast is rejected');
    $bad=$projection;$bad['coverage']['notice']['severity']='critical';
    refuses(fn()=>State::validate($bad),'notice severity must match the catalogue');
    $t=new TransportFixture();$runtime=new CommercialRuntime($config,$onAlert,$t);
    $runtime->tick($empty,$now);$projection['coverage']['notice']['id']='01932123-4321-7000-8123-000000000099';
    $t->answer($projection,403);$runtime->tick($empty,$now);
    check(count($alerts)===6 && $runtime->status()['coverage']===null,'HTTP denial overrides coverage data');
    $eid='01932123-4321-7000-8123-000000000001';
    $rule=['id'=>$eid,'action'=>'CANCEL_MARKET_ORDERS','reason'=>'PAYMENT_DISPUTE_OPENED','exchange'=>'bitso','symbol'=>'XRP/USD'];
    $meta=['revision'=>2,'instructions'=>[$rule],'http_status'=>403,'instance_id'=>$id];
    $t=new TransportFixture();$runtime=new CommercialRuntime($config,static function(){},$t);
    $empty=['catalog'=>[],'local'=>[]];$runtime->tick($empty,$now);
    $t->answer(['signal'=>['action'=>'buy'],'meta'=>$meta],403);$runtime->tick($empty,$now);
    check(end($t->sent)['body']['state']==='DELIVERED' && end($t->sent)['body']['id']===$eid,'403 suppresses signal and queues delivery receipt');
    check(Emergency::blocked($root,$rule) && !Emergency::blocked($root,['exchange'=>'bitso','symbol'=>'BTC/USD']),'persistent suspension is market scoped');
    refuses(fn()=>Emergency::receive($root,200,['meta'=>$meta]),'HTTP and envelope must agree');
    $meta['http_status']=200;$meta['instructions']=[];
    refuses(fn()=>Emergency::receive($root,200,['meta'=>['revision'=>1]+$meta]),'old policy cannot revive permission');
    refuses(fn()=>Emergency::receive($root,200,['meta'=>['instructions'=>[['action'=>'UNSUPPORTED']+$rule]]+$meta]),'only catalogued commands are accepted');
    Emergency::receive($root,200,['meta'=>$meta]);
    check(Emergency::blocked($root,$rule),'release cannot discard unfinished cancellation');
    Emergency::progress($root,$eid,'COMPLETED');
    Emergency::receive($root,200,['meta'=>['revision'=>3]+$meta]);
    check(!Emergency::blocked($root,$rule),'confirmed completion and release clear the hold');
    $t=new TransportFixture();$runtime=new CommercialRuntime($config,static function(){},$t);
    $runtime->tick($empty,$now);$t->answer(['code'=>'REFRESH_ENTITLEMENTS','meta'=>['revision'=>4,'http_status'=>303]+$meta],303);
    $t->responses[0]['headers']['location']='/api/v1/client/entitlements';
    $runtime->tick($empty,$now);
    check(end($t->sent)['path']==='/api/v1/client/entitlements' && end($t->sent)['method']==='GET','303 uses an explicit fixed refresh destination');
    $t->answer(['api_version'=>1]);$runtime->tick($empty,$now);
    check(str_ends_with(end($t->sent)['path'],'&revision=4'),'refreshed permission revision is used in the next request');
    echo json_encode(['suite'=>'COM3','assertions'=>$checks,'status'=>'passed'])."\n";
} finally {
    unset($ledger,$db,$runtime);
    putenv('TM_COM3_KEY');
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($files as $file) { $file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname()); } rmdir($root);
}

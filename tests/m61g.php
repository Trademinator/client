<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
require __DIR__.'/movement-fixture.php';

use Trademinator\Client\M1\{Config,Daemon,Database,Ledger,Paths};
use Trademinator\Client\M3\{MovementDecisions,Runtime,Settings};
use Trademinator\Client\M6\{Auth,Settings as WebSettings};
use function React\Promise\resolve;

// Run the production listener and M3 review path with no exchange transport.
function acceptanceRuntime(Database $db,string $id):Runtime
{
    $settings=Settings::validate(['accounts'=>[['exchange'=>'kraken','account_id'=>$id,'history_since_ms'=>0,
        'api_key_env'=>'UNUSED','secret_env'=>'UNUSED']]]);
    $client=new class($id) {
        public function __construct(private string $id) {}
        public function wsCapabilities():array { return []; }
        public function snapshot(array $context):object { return resolve(rawBatch($this->id)); }
        public function resetRest():void {}
        public function resetWebSocket():void {}
        public function close():void {}
    };
    return new Runtime($db,$settings,fn()=>$client);
}

// Synthetic operations read model. Keep exact monetary values as decimal strings.
function acceptanceSnapshot(Runtime $runtime,string $id):array
{
    $now=(int)(microtime(true)*1000);
    $account=$runtime->status()['accounts'][$id];
    $count=$account['unclassified_review']['count'];
    $market=['id'=>'00000000-0000-0000-0000-000000000001','intelligence_refresh_available'=>true,'intelligence_refresh_pending'=>false,'warning'=>'no_model','symbol'=>'ETH/USD','period'=>'4h','current'=>'2444.125','at'=>$now,
        'state'=>'running','next'=>$now+60000,'observation_due'=>$now+30000,
        'decision'=>['action'=>'buy','model_id'=>'fixture-regression','confidence'=>0.91,'time_ms'=>$now,
            'forecast'=>['method'=>'regression','projection'=>'2432.125']],
        'orders'=>[
            ['id'=>'main-001','role'=>'main','side'=>'buy','status'=>'open','price'=>'2432.125',
                'quantity'=>'1','filled'=>'0.375','remaining'=>'0.625'],
            ['id'=>'backup-002','role'=>'backup','side'=>'buy','status'=>'open','price'=>'2401.025',
                'quantity'=>'0.5','filled'=>'0','remaining'=>'0.5','parent'=>'main-001']],
        'profit'=>'12','percent'=>10,'sales'=>[['id'=>'sale-12','quantity'=>'1','profit'=>'12','percent'=>10,
            'matches'=>[['lot_id'=>'lot-03','quantity'=>'1','price'=>'120','cost'=>'120','remaining'=>'0','profit'=>'12','percent'=>10]]]]];
    $second=array_replace($market,['id'=>'00000000-0000-0000-0000-000000000002','symbol'=>'BTC/USD',
        'orders'=>[],'sales'=>[],'warning'=>null,'intelligence_refresh_available'=>false]);
    $third=array_replace($second,['id'=>'00000000-0000-0000-0000-000000000003']);
    return ['time'=>$now,'execution'=>['writes_enabled'=>false],'paper'=>'running','warnings'=>[],
        'accounts'=>[
            ['id'=>'paper-12345678','simulation'=>'fixture-simulation','mode'=>'paper','exchange'=>'bitso','label'=>'Bitso-m2-test','state'=>'running',
                'at'=>$now,'markets'=>[$market,$second],'wallet'=>[['currency'=>'USD','free'=>'123.000001','used'=>'0','total'=>'123.000001'],['currency'=>'BTC','free'=>'0','used'=>'0','total'=>'0'],
                    ['currency'=>'CAD','free'=>'0','used'=>'0','total'=>'0'],['currency'=>'ETH','free'=>'0','used'=>'0','total'=>'0']]],
            ['id'=>'paper-binance','simulation'=>'binance-simulation','mode'=>'paper','exchange'=>'binance','state'=>'running',
                'at'=>$now,'markets'=>[$third],'wallet'=>[]],
            ['id'=>$id,'mode'=>'live','exchange'=>'kraken','label'=>'Kraken-m2-test','state'=>$account['state'],
                'at'=>$now,'reviews'=>$count,'movement_reviews'=>$count,'discrepancies'=>0,'markets'=>[],'wallet'=>[]]]];
}

$root=sys_get_temp_dir().'/m61g-'.bin2hex(random_bytes(12));
if (!mkdir($root,0700)) { throw new RuntimeException('Cannot isolate fixture'); }
$browserHome=getenv("HOME");
$browser=null;
$exit=null;
try {
    foreach (['XDG_DATA_HOME','LOCALAPPDATA','HOME'] as $key) { putenv($key.'='.$root); }
    $config=new Config(['data_dir'=>$root.'/fixture','tick_ms'=>100,'web_ui'=>['name'=>'Acceptance fixture','bind'=>'127.0.0.1']]);
    (new Paths($config))->ensure();
    $password=bin2hex(random_bytes(24));
    (new Auth(WebSettings::directory($config->dataDir)))->provision($password,false);
    $db=new Database(':memory:');
    $id=(new Ledger($db))->createAccount('kraken','fixture');
    $runtime=acceptanceRuntime($db,$id);
    $daemon=new Daemon($config,static function(Daemon $daemon)use(&$browser,&$exit,$password,$runtime,$browserHome):void {
        $runtime->tick();
        if ($browser===null) {
            $status=$daemon->status();
            if ($status['state']==='starting') { return; }
            $port=$status['web_ui']['instance']['port']??0;
            if (!$port || $status['trading_enabled']!==false) {
                $daemon->stop();
                throw new RuntimeException('Expected isolated loopback listener with execution disabled');
            }
            $browser=proc_open(['node',__DIR__.'/webui/acceptance.mjs'],[['pipe','r'],STDOUT,STDERR],$pipes,null,["HOME"=>$browserHome]+getenv());
            if (!is_resource($browser)) { $daemon->stop(); return; }
            fwrite($pipes[0],json_encode(compact('port','password'),JSON_THROW_ON_ERROR));
            fclose($pipes[0]);
        }
        $info=proc_get_status($browser);
        if (!$info['running']) {
            $exit=$info['exitcode'];
            proc_close($browser);
            $browser=null;
            $daemon->stop();
        }
    });
    // Simulate synchronization through the checkbox refresh and CSV chooser.
    $firstView=new ArrayObject(['remaining'=>2]);
    $intelligenceCalls=new ArrayObject;
    $daemon->setHandler(static fn($command,$args)=>match($command) {
        'chart.read'=>['period'=>'4h','period_ms'=>14400000,'source'=>'Fixture',
            'candles'=>array_map(static fn($i)=>[1700000000000+$i*14400000,2420,2480,2370,2440,20],range(0,119))],
        'intelligence-refresh'=>(function()use($args,$intelligenceCalls):array {
            if($args!==['market'=>'00000000-0000-0000-0000-000000000001']) { throw new RuntimeException('Unexpected intelligence scope'); }
            $intelligenceCalls[]=$args;return ['requested'=>true,'coalesced'=>false];
        })(),
        'wallets.activity'=>['mode'=>$args['mode'],'account'=>$args['account'],'simulation'=>$args['simulation']??null,
            'checked_at_ms'=>(int)(microtime(true)*1000),'complete'=>true,'currencies'=>['CAD']],
        'orders.scopes'=>['runs'=>[]],
        'orders.history'=>['orders'=>[],'more'=>false],
        'operations.snapshot'=>acceptanceSnapshot($runtime,$id),
        'reviews.account'=>(function()use($runtime,$command,$args,$firstView):array {
            $view=$runtime->reviews($command,$args);
            if ($firstView['remaining']-- > 0) {
                $view['sync']=['in_progress'=>true,'stage'=>'rest_snapshot'];
                $view['items'][]=['type'=>'transfer','kind'=>'deposit','amount'=>'0.06','currency'=>'CAD',
                    'occurred_at'=>'2022-06-15T23:24:15Z','acknowledge'=>str_repeat('a',64)];
            }
            return $view;
        })(),
        'reviews.action','reviews.preview','reviews.import'=>$runtime->reviews($command,$args),
        'credits'=>['balance'=>321,'choices'=>[],'markets'=>[],'recent_activity'=>[]],
        default=>throw new RuntimeException('Unexpected fixture command')
    });
    if ($daemon->run(100)!==0 || $exit!==0) { throw new RuntimeException('Browser acceptance failed or timed out'); }
    if(count($intelligenceCalls)!==2) { throw new RuntimeException('Expected exactly two explicit intelligence refreshes'); }
    $history=(new MovementDecisions($db))->history($id,true);
    $counts=array_count_values(array_column($history,'status'));
    if (($counts['confirmed']??0)!==2 || ($counts['rejected']??0)!==1 || count($history)!==3
        || (new Ledger($db))->accountSnapshot($id)['operations']) {
        throw new RuntimeException('Expected two confirmations, one rejection and no financial imports');
    }
    foreach ($history as $entry) {
        $reason=$entry['status']==='confirmed'?'Verified both':'Synthetic review';
        if (count($entry['audit'])!==1 || $entry['audit'][0]['actor']!=='local_web' || $entry['audit'][0]['reason']!==$reason) {
            throw new RuntimeException('Missing per-event operator audit');
        }
    }
    echo "PASS One rejection, two audited confirmations and no financial operations\n";
} finally {
    if (is_resource($browser)) { proc_terminate($browser);proc_close($browser); }
    if (isset($runtime)) { $runtime->close(); }
    $tree=new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree,RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) { rmdir($file->getPathname()); } else { unlink($file->getPathname()); }
    }
    rmdir($root);
}

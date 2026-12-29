<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Config,Daemon,Database,Ledger,Paths};
use Trademinator\Client\M3\{Runtime,Settings};
use Trademinator\Client\M6\{Auth,Settings as WebSettings};
use function React\Promise\resolve;

$root=sys_get_temp_dir().'/tm-access-ui-'.bin2hex(random_bytes(8));
mkdir($root,0700);$browser=null;$exit=null;$runtime=null;
$browserHome=getenv('HOME');
try {
    foreach (['XDG_DATA_HOME','LOCALAPPDATA','HOME'] as $key) { putenv($key.'='.$root); }
    $config=new Config(['data_dir'=>$root.'/fixture','tick_ms'=>100,
        'web_ui'=>['name'=>'Access recheck fixture','bind'=>'127.0.0.1']]);
    (new Paths($config))->ensure();
    $password=bin2hex(random_bytes(24));
    (new Auth(WebSettings::directory($config->dataDir)))->provision($password,false);
    $db=new Database(':memory:');$ledger=new Ledger($db);
    $id=$ledger->createAccount('cryptocom','Blocked');
    $peer=$ledger->createAccount('kraken','Unaffected');
    $settings=Settings::validate(['accounts'=>array_map(fn($account)=>['account_id'=>$account,
        'history_since_ms'=>0,'api_key_env'=>'OFFLINE','secret_env'=>'OFFLINE'],[$id,$peer])]);
    $created=[];$actions=[];
    $runtime=new Runtime($db,$settings,function($e,$s,$a)use(&$created,$id) {
        $account=$a['account_id'];$created[$account]=($created[$account]??0)+1;
        if ($account===$id && $created[$account]<=2) { throw new ccxt\AuthenticationError('offline IP rejection'); }
        return new class {
            public function wsCapabilities():array { return []; }
            public function snapshot($context):object {
                return resolve(['at_ms'=>(int)(microtime(true)*1000),'since_ms'=>0,'complete'=>true,
                    'orders'=>[],'trades'=>[],'operations'=>[],'prices'=>[],'balances'=>[]]);
            }
            public function resetRest():void {}
            public function close():void {}
        };
    });
    $daemon=new Daemon($config,static function(Daemon $daemon)use(&$browser,&$exit,$password,$runtime,$browserHome,$id):void {
        $runtime->tick();
        if ($browser===null) {
            $status=$daemon->status();if ($status['state']==='starting') { return; }
            $port=$status['web_ui']['instance']['port']??0;
            if (!$port || $status['trading_enabled']!==false) { throw new RuntimeException('Fixture must disable execution'); }
            $browser=proc_open(['node',__DIR__.'/webui/access-recheck.mjs'],[['pipe','r'],STDOUT,STDERR],$pipes,
                null,['HOME'=>$browserHome]+getenv());
            if (!is_resource($browser)) { throw new RuntimeException('Browser unavailable'); }
            fwrite($pipes[0],json_encode(['port'=>$port,'password'=>$password,'account'=>$id]));fclose($pipes[0]);
        }
        $info=proc_get_status($browser);
        if (!$info['running']) { $exit=$info['exitcode'];proc_close($browser);$browser=null;$daemon->stop(); }
    });
    $daemon->setHandler(function($command,$args)use($runtime,$id,$peer,&$actions):array {
        if ($command==='operations.snapshot') {
            $accounts=$runtime->status()['accounts'];$now=(int)(microtime(true)*1000);
            return ['time'=>$now,'execution'=>['writes_enabled'=>false],'paper'=>'disabled','warnings'=>[],
                'accounts'=>array_map(fn($account)=>['id'=>$account,'mode'=>'live','exchange'=>$account===$id?'cryptocom':'kraken',
                    'state'=>$accounts[$account]['state'],'at'=>$now,'reviews'=>0,'movement_reviews'=>0,
                    'discrepancies'=>0,'markets'=>[],'wallet'=>[]],[$id,$peer])];
        }
        if ($command==='reviews.action') { $actions[]=$args; }
        if (str_starts_with($command,'reviews.')) { return $runtime->reviews($command,$args); }
        if ($command==='credits') { return ['balance'=>0,'choices'=>[],'markets'=>[],'recent_activity'=>[]]; }
        throw new RuntimeException('Unexpected fixture command: '.$command);
    });
    if ($daemon->run(45)!==0 || $exit!==0) { throw new RuntimeException('Access recheck browser test failed'); }
    if ($created!==[$id=>3,$peer=>1] || $actions!==array_fill(0,2,['account'=>$id,'action'=>'recheck_access','confirm'=>true])
        || $runtime->status()['accounts'][$id]['state']!=='READY') { throw new RuntimeException('Account isolation failed'); }
    echo "PASS Browser recheck recreated only the selected account and completed normal reconciliation\n";
} finally {
    if (is_resource($browser)) { proc_terminate($browser);proc_close($browser); }
    $runtime?->close();
    $tree=new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree,RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) { rmdir($file->getPathname()); } else { unlink($file->getPathname()); }
    }
    rmdir($root);
}

<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Runtime,Settings};
use function React\Promise\resolve;
function refreshCheck(bool $ok,string $name):void {if(!$ok)throw new RuntimeException($name);echo 'PASS '.$name.PHP_EOL;}
final class WalletReader {
    public int $calls=0,$closes=0;
    public function wsCapabilities():array{return [];}
    public function snapshot(array $context):object {
        ++$this->calls;
        return resolve(['at_ms'=>(int)floor(microtime(true)*1000),'since_ms'=>0,'complete'=>true,'orders'=>[],
            'trades'=>[],'operations'=>[],'prices'=>[],'balances'=>['USD'=>['total'=>'100','free'=>'100','used'=>'0']]]);
    }
    public function close():void{++$this->closes;}
}
$dir=sys_get_temp_dir().'/live-wallet-'.bin2hex(random_bytes(8));mkdir($dir,0700);$runtime=null;
try {
    $db=new Database($dir.'/client.sqlite');$ledger=new Ledger($db);
    $account=$ledger->createAccount('kraken','Refresh',null,['USD'=>'100']);
    $peer=$ledger->createAccount('bitso','Other',null,['MXN'=>'1000']);
    $market=$ledger->registerMarket($account,'BTC/USD','BTC','USD');
    $db->pdo()->exec("UPDATE markets SET state='ACTIVE'");
    $settings=Settings::validate(['accounts'=>[['account_id'=>$account,'api_key_env'=>'UNUSED','secret_env'=>'UNUSED','history_since_ms'=>0]]]);
    $reader=new WalletReader;$runtime=new Runtime($db,$settings,fn()=>$reader,dataDir:$dir);
    $runtime->tick();refreshCheck($runtime->ready($market)['ready'],'Live account starts reconciled');
    $before=$ledger->accountSnapshot($account);$other=$ledger->accountSnapshot($peer);
    $args=['mode'=>'live','account'=>$account,'simulation'=>'','request'=>str_repeat('a',32),'confirm'=>true];
    try {$runtime->walletCommand('wallets.deposit',$args+['currency'=>'USD','amount'=>'100']);throw new LogicException('Live deposit accepted');}
    catch(RuntimeException){refreshCheck(true,'Live simulated deposits remain forbidden');}
    usleep(2000);
    $result=$runtime->walletCommand('wallets.reset',$args);
    refreshCheck($result['pending'] && $reader->calls===1,'Live button schedules the existing exchange refresh');
    refreshCheck($ledger->accountSnapshot($account)===$before && $reader->closes===0,'Request does not reset live data or rebuild the reader');
    refreshCheck($runtime->walletCommand('wallets.reset',$args)['pending'],'Double refresh request coalesces');
    refreshCheck($runtime->walletCommand('wallets.job',$args)['pending'],'Old snapshot cannot report a fresh successful refresh');
    $runtime->tick();$result=$runtime->walletCommand('wallets.job',$args);
    refreshCheck(!empty($result['complete']) && !isset($result['error']) && $reader->calls===2,'Success waits for fresh normal exchange reconciliation');
    refreshCheck($runtime->walletCommand('wallets.reset',$args)===$result && $reader->calls===2,'Completed request does not start another refresh');
    refreshCheck($ledger->accountSnapshot($peer)===$other,'Other exchange account is unchanged');
    refreshCheck(!is_dir($dir.'/wallet-recovery') && !is_dir($dir.'/backups'),'Live refresh creates no reset or rebuild jobs');
} finally {
    $runtime?->close();unset($db,$ledger);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($dir);
}

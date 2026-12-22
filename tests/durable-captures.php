<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M1\Database;
use Trademinator\Client\M3\{CcxtAccount,HistorySpool,Numbers,Settings};
$checks=0;
function verifyCapture(bool $yes,string $message):void{global $checks;if(!$yes){throw new RuntimeException($message);}++$checks;echo "PASS $message\n";}
function incomplete(callable $work):void{try{$work();}catch(RuntimeException $e){verifyCapture(str_contains($e->getMessage(),'budget'),'budget never certifies a partial capture');return;}throw new RuntimeException('Expected incomplete capture.');}
$root=sys_get_temp_dir().'/capture-test-'.bin2hex(random_bytes(8));mkdir($root,0700);
try{
 $spool=new HistorySpool($root);
 $large=['id'=>'large','timestamp'=>1,'payload'=>str_repeat('x',2097153)];
 $spool->page('oversized',1,[],[$large]);
 verifyCapture(iterator_to_array($spool->rows('oversized'),false)===[$large],'oversized evidence survives bounded iteration without truncation');
 verifyCapture(!array_key_exists('rows',$spool->load('oversized')),'resume metadata never materializes historical rows');
 $records=[];for($i=0;$i<600;$i++){$records[]=['id'=>sprintf('%04d',$i),'timestamp'=>$i];}
 $spool->page('large-scan',600,[],$records);$spool->discard('large-scan');
 $pdo=new PDO('sqlite:'.$root.'/forward-history.sqlite');
 verifyCapture((int)$pdo->query('PRAGMA synchronous')->fetchColumn()===2,'capture store retains synchronous FULL');
 $spool->cleanup(17);
 verifyCapture((int)$pdo->query("SELECT count(*) FROM pages WHERE scan='large-scan'")->fetchColumn()===583,'cleanup budget limits records even within one large scan');
 verifyCapture($spool->load('large-scan')===null,'retired evidence cannot resume while deletion is pending');
 $old=$spool->active('logical');$spool->page($old,7,[],[['id'=>'old','timestamp'=>7]]);$spool->discard($old);$new=$spool->active('logical');
 verifyCapture($new!==$old && iterator_to_array($spool->rows($new),false)===[],'next capture cannot resurrect retired records');
 try{$spool->page('oversized',2,[],[['id'=>'large','timestamp'=>2]]);throw new LogicException('conflict accepted');}catch(RuntimeException $e){}
 verifyCapture($spool->load('oversized')['cursor']===1,'conflicting evidence rolls back the entire page and cursor');
 $settings=array_replace(Settings::validate([]),['history_limit'=>2,'history_max_pages'=>1]);
 $remote=new class{
    public array $calls=[];
    public function kraken_history_page($kind,$since,$until,$cursor):object{
        $this->calls[]=[$kind,$since,$until,$cursor];
        $n=$cursor===null?1:(int)$cursor;
        return React\Promise\resolve(['rows'=>[['id'=>(string)$n,'timestamp'=>$n,'amount'=>'0.000000000000000000000001']],'next'=>$n===3?null:(string)($n+1)]);
    }
 };
 $method=new ReflectionMethod(CcxtAccount::class,'krakenHistory');
 $begin=new ReflectionMethod(CcxtAccount::class,'beginCapture');
 $make=function()use($settings,$remote,$root,$begin){$r=new CcxtAccount('kraken',$settings,['account_id'=>'fixture'],$remote);$r->historyDirectory($root.'/kraken');$begin->invoke($r,['since_ms'=>0]);(new ReflectionProperty(CcxtAccount::class,'progress'))->setValue($r,['requests_started'=>0,'requests_finished'=>0]);return $r;};
 $reader=$make();incomplete(fn()=>$method->invoke($reader,'trades',0,100));unset($reader);
 $reader=$make();incomplete(fn()=>$method->invoke($reader,'trades',0,100));unset($reader);
 $reader=$make();$rows=$method->invoke($reader,'trades',0,100);
 verifyCapture(count($rows)===3 && count($remote->calls)===3,'Kraken opaque cursor pages survive two process-style restarts');
 $again=$method->invoke($reader,'trades',0,100);
 verifyCapture($again===$rows && count($remote->calls)===3,'completed source remains durable before enclosing capture acceptance');
 incomplete(fn()=>$method->invoke($reader,'trades',0,101));
 verifyCapture(end($remote->calls)[2]===101,'resumed fixed prefix never certifies a newer cutoff without fresh tail reads');
 $scanProp=new ReflectionProperty(CcxtAccount::class,'captureScans');$rangeProp=new ReflectionProperty(CcxtAccount::class,'captureRanges');
 $batch=['complete'=>true,'capture_identity'=>$reader->historyIdentity(),'capture_scans'=>array_keys($scanProp->getValue($reader)),'capture_ranges'=>array_keys($rangeProp->getValue($reader))];
 $reader->acceptCapture($batch);
 incomplete(fn()=>$method->invoke($reader,'trades',0,100));
 verifyCapture(count($remote->calls)===5,'accepted capture retires evidence instead of silently reusing it for a later session');
 $cryptoRemote=new class{
    public array $calls=[];
    public function cryptocom_history_page($kind,$from,$to,$limit,$page):object{
        $this->calls[]=[$kind,$from,$to,$page];return React\Promise\resolve(['rows'=>[],'count'=>0]);
    }
 };
 $base=(int)floor(microtime(true)*1000)-4*86400000;$until=$base+3*Trademinator\Client\M3\CryptocomHistory::WINDOW_MS;
 $cryptoMethod=new ReflectionMethod(CcxtAccount::class,'cryptoCollector');
 $cryptoMake=function()use($settings,$cryptoRemote,$root,$begin,$base){
    $r=new CcxtAccount('cryptocom',$settings,['account_id'=>'crypto'],$cryptoRemote);$r->historyDirectory($root.'/crypto');
    $begin->invoke($r,['since_ms'=>$base]);(new ReflectionProperty(CcxtAccount::class,'progress'))->setValue($r,['requests_started'=>0,'requests_finished'=>0]);return $r;
 };
 for($i=0;$i<2;$i++){$r=$cryptoMake();$h=$cryptoMethod->invoke($r,$base,$until);incomplete(fn()=>$h->collect('trades',$base,$until));unset($h,$r);}
 $r=$cryptoMake();$h=$cryptoMethod->invoke($r,$base,$until);$h->collect('trades',$base,$until);
 verifyCapture(count($cryptoRemote->calls)===3,'Crypto.com empty fixed windows resume without consuming network budget on saved pages');
 $h=$cryptoMethod->invoke($r,$base,$until+1);$h->collect('trades',$base,$until+1);
 verifyCapture(count($cryptoRemote->calls)===4 && end($cryptoRemote->calls)[2]===bcmul((string)($until+1),'1000000',0),'Crypto.com coverage requires a freshly fetched tail at the new cutoff');
 $h=$cryptoMethod->invoke($r,$base,$until);$h->collect('deposits',$base,$until);
 $h=$cryptoMethod->invoke($r,$base,$until);$h->collect('deposits',$base,$until);
 verifyCapture(count(array_filter($cryptoRemote->calls,fn($c)=>$c[0]==='deposits'))===2,'mutable funding is refreshed even when earlier capture evidence exists');
 $bitsoRemote=new class extends Trademinator\Client\M3\BitsoReadClient{
    public array $calls=[];public array $fixtureIds=[4,3,2,1];
    public function fetch_my_trades(?string $symbol=null,?int $since=null,?int $limit=25,$params=[]):React\Promise\PromiseInterface{
        $marker=$params['marker']??null;$this->calls[]=$marker;$ids=array_values(array_filter($this->fixtureIds,fn($id)=>$marker===null || $id<(int)$marker));
        return React\Promise\resolve(array_map(fn($id)=>['id'=>(string)$id,'timestamp'=>$id,'order'=>'o'.$id,'symbol'=>'XRP/USD','side'=>'buy','amount'=>'1','price'=>'2','cost'=>'2','fees'=>[]],array_slice($ids,0,$limit)));
    }
 };
 $bitsoSettings=array_replace($settings,['history_max_pages'=>2]);
 $b=new CcxtAccount('bitso',$bitsoSettings,['account_id'=>'bitso'],$bitsoRemote);$b->historyDirectory($root.'/bitso');
 (new ReflectionProperty(CcxtAccount::class,'progress'))->setValue($b,['requests_started'=>0,'requests_finished'=>0]);
 $generic=new ReflectionMethod(CcxtAccount::class,'history');
 incomplete(fn()=>$generic->invoke($b,'fetch_my_trades',null,0));
 $bitsoRemote->fixtureIds=[5,4,3,2,1];$history=iterator_to_array($generic->invoke($b,'fetch_my_trades',null,0),false);
 verifyCapture(array_column($history,'id')===['1','2','3','4','5'],'Bitso backward restart joins a fresh head to the retained prefix without losing new fills');
 verifyCapture($bitsoRemote->calls===[null,'3',null,'1'],'Bitso resumes its saved older marker only after fresh head overlap');
 $temporary=Database::temporary();
 verifyCapture($temporary->path()==='' && (int)$temporary->pdo()->query('PRAGMA synchronous')->fetchColumn()===2,'disposable projections use SQLite disk storage with FULL durability');
 verifyCapture((int)$temporary->pdo()->query('PRAGMA temp_store')->fetchColumn()===1,'temporary query spills use disk');
 $live=new Database($root.'/client.sqlite');$ledger=new Trademinator\Client\M1\Ledger($live);
 $accountId=$ledger->createAccount('fixture','frozen',null,['USD'=>'10']);
 $expected=Trademinator\Client\M3\WeeklyWorker::stamp($live,$accountId);
 $readOnly=new Database($live->path(),true);
 $frozen=Trademinator\Client\M3\WeeklyWorker::freeze($readOnly,$accountId,$expected);
 verifyCapture($frozen===$ledger->accountSnapshot($accountId,true),'worker freezes the exact recovery-complete account under a read-only transaction');
 verifyCapture(!$readOnly->inTransaction(),'worker releases the live read snapshot before network and replay');
 $live->pdo()->prepare('UPDATE exchange_accounts SET label=? WHERE id=?')->execute(['changed',$accountId]);
 $refused=false;try{Trademinator\Client\M3\WeeklyWorker::freeze($readOnly,$accountId,$expected);}catch(RuntimeException $e){$refused=true;}
 verifyCapture($refused && $frozen['account']['label']==='frozen','changed cutoff is rejected rather than mixed with later financial rows');
 $workerResult=null;
 $worker=new Trademinator\Client\M3\WeeklyWorker($root,['database'=>$live->path(),'directory'=>$root,'id'=>$accountId,'expected'=>$expected,'cutoff'=>123],
    function($result)use(&$workerResult){$workerResult=$result;React\EventLoop\Loop::stop();});
 $timeout=React\EventLoop\Loop::addTimer(10,fn()=>React\EventLoop\Loop::stop());React\EventLoop\Loop::run();React\EventLoop\Loop::cancelTimer($timeout);$worker->close();
 verifyCapture(is_array($workerResult) && $workerResult['reconciled']===false && $workerResult['cutoff_ms']===123,'real child reports changed-cutoff failure without authorizing an audit or calling an exchange');
 verifyCapture(count(glob($root.'/worker-budgets/*.json'))===0,'worker exit releases its memory reservation');
 unset($readOnly,$ledger,$live,$worker);
 echo json_encode(['suite'=>'durable-captures','status'=>'passed','checks'=>$checks,'network_requests'=>0])."\n";
}finally{
 unset($spool,$reader,$pdo,$temporary);
 $iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
 foreach($iterator as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}rmdir($root);
}

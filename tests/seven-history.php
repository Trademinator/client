<?php
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M3\{CcxtAccount,BitsoReadClient,Settings};
$dir=sys_get_temp_dir().'/audit19-probe-'.bin2hex(random_bytes(6));
$r=new class extends BitsoReadClient {
 public array $calls=[];public array $historyIds=[4,3,2,1];public ?string $failAt=null;
 public function fetch_my_trades(?string $symbol=null,?int $since=null,?int $limit=25,$params=[]):React\Promise\PromiseInterface {
  $marker=$params['marker']??null;$this->calls[]=$marker;if($marker!==null && $marker===$this->failAt){throw new RuntimeException('fixture interruption');}
  $ids=array_values(array_filter($this->historyIds,fn($id)=>$marker===null || $id<(int)$marker));
  return React\Promise\resolve(array_map(fn($id)=>['id'=>(string)$id,'timestamp'=>$id,'order'=>'o'.$id,'symbol'=>'XRP/USD','side'=>'buy','amount'=>'1','price'=>'2','cost'=>'2','fees'=>[]],array_slice($ids,0,$limit)));
 }
};
$c=new CcxtAccount('bitso',array_replace(Settings::validate([]),['history_limit'=>2,'history_max_pages'=>1]),['account_id'=>'probe'],$r);$c->historyDirectory($dir);
(new ReflectionProperty(CcxtAccount::class,'progress'))->setValue($c,['requests_started'=>0,'requests_finished'=>0]);
$m=new ReflectionMethod(CcxtAccount::class,'history');$errors=[];
for($i=0;$i<4;$i++){try{iterator_to_array($m->invoke($c,'fetch_my_trades',null,0));}catch(Throwable $e){$errors[]=$e->getMessage();}}
if(count($errors)!==2 || $r->calls[2]!=='3' || $r->calls[4]!=='1'){throw new RuntimeException('Backward pagination failed to progress.');}
echo json_encode(['attempts'=>4,'markers'=>$r->calls,'incomplete_count'=>count($errors),'last_error'=>end($errors)],JSON_PRETTY_PRINT),"\n";
unset($c);foreach(glob($dir.'/*') as $f){unlink($f);}rmdir($dir);

$dir=sys_get_temp_dir().'/funding-quantum-'.bin2hex(random_bytes(6));
$remote=new class{
 public array $calls=[];public string $amount='1';
 public function fetch_deposits($symbol,$since,$limit,$params):object{
  $this->calls[]=$since;$rows=[];
  foreach([1,2,3] as $id){if($id>=($since??0)){$rows[]=['id'=>(string)$id,'timestamp'=>$id,'amount'=>$this->amount];}}
  return React\Promise\resolve(array_slice($rows,0,$limit));
 }
};
$c=new CcxtAccount('ndax',array_replace(Settings::validate([]),['history_limit'=>2,'history_max_pages'=>1]),['account_id'=>'funding'],$remote);
$c->historyDirectory($dir);(new ReflectionProperty(CcxtAccount::class,'progress'))->setValue($c,['requests_started'=>0,'requests_finished'=>0]);
$read=fn()=>iterator_to_array($m->invoke($c,'fetch_deposits',null,0),false);
$first=React\Async\await(React\Async\async($read)());
if(count($first)!==3 || $remote->calls!==[0,2,3]){throw new RuntimeException('Funding did not continue in bounded fresh quanta.');}
$remote->amount='2';$second=React\Async\await(React\Async\async($read)());
if(array_column($second,'amount')!==['2','2','2']){throw new RuntimeException('Funding reused stale statuses.');}
unset($c);foreach(glob($dir.'/*') as $file){unlink($file);}rmdir($dir);
echo "PASS backward progress and fresh mutable funding across request quanta\n";
$index=new Trademinator\Client\M3\RecordIndex();
$value=['decimal'=>'0.000000000000000000000001','float'=>1.0,'evidence'=>str_repeat('x',1048577)];
$index['001']=$value;$index['1']=true;
if(count($index)!==2 || $index['001']!==$value || $index['1']!==true){throw new RuntimeException('Disk identity index changed evidence.');}
$events=[];
for($i=39;$i>=0;$i--){$events[]=['at'=>'2026-01-01T00:00:'.sprintf('%02d',intdiv($i,10)).'Z','priority'=>$i%3,'sequence'=>[(string)$i,'XRP/USD'],'key'=>'event'.$i,'execution'=>'order'.($i%4),'row'=>['id'=>(string)$i]];}
$disk=new Trademinator\Client\M3\ReplayEvents();foreach($events as $event){$disk->add($event);}
usort($events,Trademinator\Client\M3\FinancialSemantics::event(...));$expected=[];
foreach($events as $event){$expected[$event['at']][$event['execution']][]=$event;}
if(iterator_to_array($disk->groups())!==$expected){throw new RuntimeException('Disk replay changed financial ordering.');}
echo "PASS oversized exact identities and deterministic disk replay ordering\n";

$dir=sys_get_temp_dir().'/head-interruption-'.bin2hex(random_bytes(6));$type=$r::class;$headRemote=new $type();
$make=function()use($headRemote,$dir){$c=new CcxtAccount('bitso',array_replace(Settings::validate([]),['history_limit'=>2,'history_max_pages'=>1]),['account_id'=>'head'],$headRemote);$c->historyDirectory($dir);(new ReflectionProperty(CcxtAccount::class,'progress'))->setValue($c,['requests_started'=>0,'requests_finished'=>0]);return $c;};
$c=$make();try{$m->invoke($c,'fetch_my_trades',null,0);}catch(RuntimeException){}
$headRemote->historyIds=range(10,1);$headRemote->failAt='5';
try{$m->invoke($c,'fetch_my_trades',null,0);throw new LogicException('Expected interrupted head.');}catch(RuntimeException $e){if($e->getMessage()!=='fixture interruption'){throw $e;}}
unset($c);$headRemote->failAt=null;$c=$make();$result=null;
for($i=0;$i<3;$i++){try{$result=iterator_to_array($m->invoke($c,'fetch_my_trades',null,0),false);break;}catch(RuntimeException $e){if(!str_contains($e->getMessage(),'budget')){throw $e;}}}
$ids=array_map('intval',array_column($result??[],'id'));sort($ids);
if($ids!==range(1,10)){throw new RuntimeException('Interrupted fresh head lost intervening fills.');}
unset($c);foreach(glob($dir.'/*') as $file){unlink($file);}rmdir($dir);
echo "PASS interrupted fresh head never skips intervening history\n";

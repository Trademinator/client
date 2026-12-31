<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Config,Paths};
use Trademinator\Client\M6\VisualJobs;

$dir=sys_get_temp_dir().'/gplus-jobs-'.bin2hex(random_bytes(12));
mkdir($dir,0700);
$checks=0;
$check=static function(bool $valid,string $name) use (&$checks):void {
    if (!$valid) { throw new RuntimeException($name); }
    ++$checks;
    echo 'PASS '.$name.PHP_EOL;
};
try {
    $config=new Config(['data_dir'=>$dir]);
    $args=['account'=>'fixture','mode'=>'live','page'=>0];
    $read=static fn(bool $owner=false)=>VisualJobs::request($config,'orders.history',$args,$owner);
    $wait=static function(callable $request):array {
        $deadline=microtime(true)+8;
        do {
            VisualJobs::poll();
            $data=$request();
            if (empty($data['pending_read'])) { return $data; }
            usleep(25000);
        } while (microtime(true)<$deadline);
        throw new RuntimeException('Timed out waiting for visual worker');
    };
    $db=new PDO('sqlite:'.$dir.'/client.sqlite');
    $db->exec('CREATE TABLE exchange_accounts(id TEXT, exchange TEXT)');
    $check(!empty($read(true)['pending_read']),'History starts asynchronously');
    for ($n=0;$n<50;$n++) { VisualJobs::request($config,'orders.history',array_reverse($args,true),true); }
    $empty=$wait(fn()=>$read(true));
    $check($empty['orders']===[] && !$empty['more'],'Repeated browser queries coalesce into one scoped account read');
    $check($read(true)===$empty,'Same scope can reuse the short-lived result');
    VisualJobs::authorization(false);
    $check(!empty($read(true)['pending_read']),'Changing ownership invalidates prior cached results');
    VisualJobs::poll();
    VisualJobs::authorization(false);
    $check(!empty($read()['pending_read']),'In-flight owner requests do not cross visibility boundaries');
    $check($wait($read)===$empty,'Fresh non-owner read succeeds after revocation');
    $chart=$wait(static fn()=>VisualJobs::request($config,'chart.read',['period'=>null],false));
    $check(!empty($chart['waiting']) && !$chart['candles'],'No winner returns a waiting chart without transport');
    $scope=['part'=>'preview','exchange'=>'test','symbol'=>'A/B','period'=>'1h','has_winner'=>true,'subscription'=>'fixture'];
    $preview=$wait(static fn()=>VisualJobs::request($config,'chart.read',$scope,false));
    $check($preview['preview'] && $preview['stale'] && !$preview['candles'] && !file_exists($dir.'/chart-cache.sqlite'),
        'A cold preview worker never creates a cache or requests external data');
    $record=['time'=>1704000000000,'accounts'=>[['id'=>'demo','mode'=>'live','exchange'=>'kraken',
        'markets'=>[],'wallet'=>[['currency'=>'USD','free'=>'1','used'=>'0','total'=>'1']]]]];
    VisualJobs::request($config,'valuations.record',$record,false);
    $wait(static fn()=>VisualJobs::request($config,'orders.history',$args+['order'=>'different'],false));
    $v=new PDO('sqlite:'.$dir.'/valuations.sqlite');
    $check((int)$v->query('SELECT count(*) FROM valuations')->fetchColumn()===1,'Valuation written in a separate store');
    VisualJobs::close();
    Paths::atomicStatusJson($dir.'/background-budget.json',['at'=>time(),'level'=>'suspended','budget'=>0]);
    $read();
    VisualJobs::request($config,'chart.read',['part'=>'candles','period'=>null],false);
    VisualJobs::request($config,'chart.read',['part'=>'preview','period'=>null],false);
    VisualJobs::poll();
    $waiting=(new ReflectionProperty(VisualJobs::class,'waiting'))->getValue();
    $check(array_column($waiting,'priority')===[0,1,2],'Preview and price jobs precede background work without bypassing pressure');
    usleep(100000);
    VisualJobs::poll();
    $check(!empty($read()['pending_read']),'Host pressure defers background jobs');
    unlink($dir.'/background-budget.json');
    $check($wait($read)===$empty,'Jobs resume after recovery');
} finally {
    VisualJobs::close();
    unset($v,$db);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $file){$file->isDir()?rmdir($file->getPathname()):unlink($file->getPathname());}
    rmdir($dir);
}
echo json_encode(['suite'=>'gplus-jobs','checks'=>$checks,'status'=>'passed']).PHP_EOL;

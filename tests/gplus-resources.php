<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Paths;
use Trademinator\Client\M5\Competition;
use Trademinator\Client\M6\Resources;

$checks = 0;
$check = static function(bool $ok,string $why) use (&$checks): void {
    if (!$ok) { throw new RuntimeException($why); }
    echo 'PASS '.$why.PHP_EOL;
    ++$checks;
};
$policy = static fn(?float $load, ?float $memory=50, array $before=[], int $at=0, int $cap=100, int $lag=0) =>
    Resources::decide($before,$load,0,$memory,$lag,$cap,$at);

$normal = $policy(60);
$check($normal['level']==='normal','Exactly 60% remains normal');
$reduced = $policy(60.01);
$check($reduced['level']==='reduced' && $reduced['budget']===1,'High CPU reduces work immediately');
$check($policy(80)['level']==='reduced','Exactly 80% retains minimal background work');
$paused = $policy(80.01);
$check($paused['level']==='suspended' && $paused['budget']===0,'Very high CPU suspends background work');
$cooling = $policy(15,50,$paused,10000);
$check($policy(15,50,$cooling,39999)['level']==='suspended','Wait for 30 seconds of sustained recovery');
$recovered = $policy(15,50,$cooling,40000);
$check($recovered['level']==='normal' && $recovered['budget']===1,'Resume gradually after sustained recovery');
$check($policy(90,50,$cooling,30000)['recover']===null,'A second spike cancels recovery');
$check($policy(null,50,$cooling,40000)['level']==='suspended','Missing telemetry cannot clear a warning');
$check($policy(5,19.99)['level']==='reduced' && $policy(5,10)['level']==='reduced','Low memory reduces concurrency');
$check($policy(5,9.99)['budget']===0,'Very low memory stops heavy work');
$check($policy(5,50,[],0,100,500)['level']==='suspended','Daemon latency takes priority over idle CPU');
$check($policy(5,50,[],0,2)['budget']===2,'User profile is a ceiling');
$check($policy(15,50,['budget'=>80],0)['budget']===63,'Use 75% of free capacity below 20% system load');
$check($policy(30,50,['budget'=>80],0)['budget']===35,'Use 50% of free capacity at moderate load');
$check($policy(50,50,['budget'=>80],0)['budget']===12,'Use 25% of free capacity at elevated load');
$check(Resources::decide(['budget'=>80],50,20,50,0,100,0)['budget']===35,'Exclude own CPU from external contention');
$check($policy(null,null)['cpu']===null,'Unavailable telemetry remains explicitly unavailable');

$dir = sys_get_temp_dir().'/gplus-resources-'.bin2hex(random_bytes(10));
mkdir($dir,0700);
try {
    Competition::profile($dir,'80');
    $check(Resources::budget($dir)===80,'Standalone competition retains its configured CPU ceiling');
    Competition::profile($dir,'4');
    Paths::atomicStatusJson($dir.'/background-budget.json',$paused+['at'=>time()]);
    $check(!Resources::allow($dir,'export') && Resources::budget($dir)===0,'Workers read the same suspended budget');
    file_put_contents($dir.'/backup-paused.job','{}');
    (new Competition($dir))->tick();
    $check(is_file($dir.'/backup-paused.job') && !is_file($dir.'/client.sqlite.financial.lock'),
        'Suspended calibration preserves queued work and takes no financial lock');
    $check(Resources::allow($dir,'reconciliation') && Resources::allow($dir,'execution'),'Priority tasks remain eligible');
    Paths::atomicStatusJson($dir.'/background-budget.json',$paused+['at'=>time()-120]);
    $check(Resources::budget($dir)===4,'Orphaned pressure state cannot disable a new daemon permanently');
    Paths::atomicStatusJson($dir.'/background-budget.json',$reduced+['at'=>time()]);
    $check(!Resources::allow($dir,'maintenance') && Resources::allow($dir,'report'),'Interactive requests outrank background maintenance');
} finally {
    foreach (glob($dir.'/*')?:[] as $file) { unlink($file); }
    rmdir($dir);
}
echo json_encode(['suite'=>'gplus-resources','checks'=>$checks,'status'=>'passed']).PHP_EOL;

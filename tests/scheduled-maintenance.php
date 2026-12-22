<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{MaintenanceSchedule,MaintenanceWorker,ScheduledMaintenance,Database,Paths};
use Trademinator\Client\M6\Resources;
$checks=0;
function check(bool $ok,string $label):void { global $checks;++$checks;if(!$ok){throw new RuntimeException($label);}echo "PASS $label\n"; }
function stamp(string $date):int { return (new DateTimeImmutable($date,new DateTimeZone('America/Toronto')))->getTimestamp(); }
$s=new MaintenanceSchedule(stamp('2026-12-21 12:00'));
check($s->state['due']===stamp('2026-12-26 23:00'),'initial run is Saturday 23:00 Toronto');
$saved=$s->state;$overdue=new MaintenanceSchedule(stamp('2026-12-28 12:00'),$saved);
check($overdue->state['due']===$saved['due'],'restart preserves overdue work');
check($s->next(MaintenanceSchedule::INITIAL_SLOT,stamp('2027-03-13 23:01'))===stamp('2027-03-20 23:00'),'spring DST keeps local Saturday 23:00');
check($s->next(MaintenanceSchedule::INITIAL_SLOT,stamp('2027-11-06 23:01'))===stamp('2027-11-13 23:00'),'fall DST keeps local Saturday 23:00');
$s=new MaintenanceSchedule(stamp('2026-11-01'));
for($week=0;$week<3;$week++) {
    for($m=0;$m<20;$m++) { $s->sample(stamp('2026-11-07 23:00')+$week*604800+$m*60,80,0,true); }
    for($m=0;$m<20;$m++) { $s->sample(stamp('2026-11-08 03:00')+$week*604800+$m*60,10,0,false); }
    if($week<2) { check($s->choice()===MaintenanceSchedule::INITIAL_SLOT,'insufficient weeks keep the initial schedule'); }
}
$quiet=6*48+6;check($s->choice()===$quiet,'three covered weeks identify a quieter observed window');
$s->completed(stamp('2026-11-21 23:00'));
check($s->state['slot']===$quiet && $s->state['due']>=stamp('2026-11-21 23:00')+6*86400,'adaptation cannot cause a back-to-back weekly run');
$h=new MaintenanceSchedule(stamp('2026-12-01'));
$h->state['weeks']=['2026-47'=>[286=>['n'=>20,'sum'=>1000],10=>['n'=>20,'sum'=>850]],
 '2026-48'=>[286=>['n'=>20,'sum'=>1000],10=>['n'=>20,'sum'=>850]],'2026-49'=>[286=>['n'=>20,'sum'=>1000],10=>['n'=>20,'sum'=>850]]];
check($h->choice()===286,'less than 20 percent improvement does not move the schedule');
$h->sample(stamp('2027-02-01'),null,0,false);
check($h->state['weeks']===[] && $h->choice()===286,'downtime and missing CPU are not quiet evidence; old weeks expire');
$sparse=new MaintenanceSchedule(stamp('2026-12-01'));
$sparse->sample(stamp('2026-12-01 00:00'),20,0,false);$before=$sparse->state;
$sparse->sample(stamp('2026-12-01 00:00:30'),0,0,false);
check($sparse->state===$before,'duplicate minute samples cannot inflate coverage');
for($day=0;$day<50;$day++) { $sparse->sample(stamp('2026-12-01')+$day*86400,30,0,false); }
check(count($sparse->state['weeks'])<=4 && strlen(json_encode($sparse->state))<262144,'statistics retain a bounded rolling four weeks');
$root=sys_get_temp_dir().'/tm-scheduled-'.bin2hex(random_bytes(6));mkdir($root,0700);
try {
    $db=new Database($root.'/client.sqlite');
    // A permanent archive must remain untouched even when it looks like an active store.
    mkdir($root.'/backups');file_put_contents($root.'/backups/client.sqlite','sentinel');
    $resource=['at'=>time(),'budget'=>0,'level'=>'suspended','cpu'=>95];
    Paths::atomicStatusJson($root.'/background-budget.json',$resource);
    check(MaintenanceWorker::run($root)['status']==='deferred','worker defers under resource pressure');
    $resource=['at'=>time(),'budget'=>50,'level'=>'normal','cpu'=>10,'lag_ms'=>0];
    Paths::atomicStatusJson($root.'/background-budget.json',$resource);
    $lock=fopen($root.'/scheduled-maintenance.lock','c');flock($lock,LOCK_EX);
    check(MaintenanceWorker::run($root)['reason']==='worker_running','cross-process lease prevents overlapping maintenance');flock($lock,LOCK_UN);fclose($lock);
    $r=MaintenanceWorker::run($root);
    check($r['status']==='complete' && array_keys($r['stores'])===['client.sqlite'],'only existing allowlisted active stores are maintained');
    check($r['stores']['client.sqlite']['synchronous']===2 && $r['stores']['client.sqlite']['mode']==='PASSIVE','scheduled maintenance retains FULL and non-forced checkpoints');
    check(file_get_contents($root.'/backups/client.sqlite')==='sentinel','backup and hard-point trees are not traversed');
    $saved=(new MaintenanceSchedule(time()))->state;$saved['due']=time()-1;Paths::atomicStatusJson($root.'/maintenance-schedule.json',$saved);
    $logs=[];$supervisor=new ScheduledMaintenance($root,function($level,$event,$context,$message)use(&$logs){$logs[]=$event;});
    $prop=new ReflectionProperty(Resources::class,'state');
    $prop->setValue(null,['at'=>time(),'budget'=>0,'level'=>'suspended','cpu'=>95]);
    $supervisor->poll($db,1);
    check(!$supervisor->status()['running'] && strtotime($supervisor->status()['next_at'])<=time(),'supervisor retains due work while resources are busy');
    (new ReflectionProperty(ScheduledMaintenance::class,'next'))->setValue($supervisor,0.0);
    $prop->setValue(null,$resource);
    $supervisor->poll($db,1);
    check($supervisor->status()['running'],'overdue schedule launches a supervised child');
    $deadline=microtime(true)+20;
    while($supervisor->status()['running'] && microtime(true)<$deadline) { usleep(10000);$supervisor->poll($db,1); }
    check(!$supervisor->status()['running'] && $supervisor->status()['last_success']!==null,'successful child advances the durable weekly schedule');
    check(in_array('scheduled_maintenance_complete',$logs,true),'completion is visible in Client logs');
    $supervisor->close();$again=new ScheduledMaintenance($root,static function(){});
    check($again->status()['last_success']!==null && !$again->status()['running'],'successful schedule survives a supervisor restart');$again->close();
    mkdir($root.'/live');file_put_contents($root.'/live/live-orders.sqlite','not sqlite');
    $saved['due']=time()-1;$saved['last_success']=null;Paths::atomicStatusJson($root.'/maintenance-schedule.json',$saved);
    $failure=new ScheduledMaintenance($root,static function(){});$failure->poll($db,1);$deadline=microtime(true)+20;
    while($failure->status()['running'] && microtime(true)<$deadline) { usleep(10000);$failure->poll($db,1); }
    check($failure->status()['last_success']===null && strtotime($failure->status()['next_at'])<=time(),'failed store remains due without recording false success');
    $failure->close();unlink($root.'/live/live-orders.sqlite');
    $restart=new ScheduledMaintenance($root,static function(){});
    check(strtotime($restart->status()['next_at'])<=time(),'failed work remains due across restart');$restart->close();
    $shutdown=new ScheduledMaintenance($root,static function(){});
    $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
    $child=proc_open([PHP_BINARY,'-r','usleep(30000000);'],[['file',$null,'r'],['file',$null,'a'],['file',$null,'a']],$pipes);
    check(is_resource($child),'shutdown fixture starts a real child');
    (new ReflectionProperty(ScheduledMaintenance::class,'process'))->setValue($shutdown,$child);
    $shutdown->close();
    check(!$shutdown->status()['running'] && $shutdown->status()['last_success']===null,'shutdown stops the child without acknowledging unfinished maintenance');
    check((int)$db->pdo()->query('PRAGMA synchronous')->fetchColumn()===2,'daemon writer stays FULL');
} finally {
    isset($supervisor) && $supervisor->close();unset($db);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($root);
}
echo json_encode(['suite'=>'scheduled-maintenance','checks'=>$checks,'status'=>'passed']).PHP_EOL;

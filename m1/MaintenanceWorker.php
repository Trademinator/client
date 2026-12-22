<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use Trademinator\Client\M6\Resources;
use Throwable;

/** Only known active stores: never traverse backups, hard points or arbitrary directories. */
final class MaintenanceWorker
{
    public const STORES=['client.sqlite','paper/paper.sqlite','live/live-orders.sqlite','valuations.sqlite','valuation-inbox.sqlite',
        'paper/queue-estimates.sqlite','live/queue-estimates.sqlite','calibration-history.sqlite','reconciliation/forward-history.sqlite'];
    public static function run(string $dir):array
    {
        if (!is_dir($dir) || is_link($dir) || is_link($dir.'/scheduled-maintenance.lock')) { throw new \RuntimeException('Unsafe maintenance directory.'); }
        $lock=fopen($dir.'/scheduled-maintenance.lock','c');
        if (!$lock) { throw new \RuntimeException('Cannot open maintenance lock.'); }
        chmod($dir.'/scheduled-maintenance.lock',0600);
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) { return ['status'=>'deferred','reason'=>'worker_running']; }
            $results=[];$complete=true;
            foreach(self::STORES as $relative) {
                if (!Resources::allow($dir,'maintenance')) { return ['status'=>'deferred','reason'=>'resources','stores'=>$results]; }
                $path=$dir.'/'.$relative;
                if (!is_file($path)) { continue; }
                if (is_link(dirname($path))) { throw new \RuntimeException('Unsafe store directory.'); }
                try {
                    $result=SqliteMaintenance::work($path,true);
                    if ($result['status']!=='ok' || ($result['busy']??0)>0 || ($result['remaining_frames']??0)>0) { $complete=false; }
                    if ($relative==='client.sqlite' && $result['status']==='ok') {
                        // Refuse old schema, rather than migrating a running Client from a worker.
                        $probe=new Database($path,true);unset($probe);
                        $db=new Database($path);$db->pdo()->exec('PRAGMA busy_timeout=0');
                        $result['checkpoints_repacked']=0;$moved=0;
                        // At most 32 bounded transactions per weekly pass; never one giant transaction.
                        for($batch=0;$batch<32;$batch++) {
                            if (!Resources::allow($dir,'maintenance')) { $complete=false;break; }
                            $moved=(new CheckpointArchive($db))->repack();$result['checkpoints_repacked']+=$moved;
                            if ($moved===0) { break; }
                        }
                        if ($moved>0) { $complete=false; }
                        $result['receipts_compacted']=0;
                        for($batch=0;$batch<32;$batch++){
                            if(!Resources::allow($dir,'maintenance')){$complete=false;break;}
                            $moved=\Trademinator\Client\M3\ReceiptStore::compact($db,50);$result['receipts_compacted']+=$moved;
                            if($moved===0){break;}
                        }
                        if($moved>0){$complete=false;}
                        unset($db);
                    }
                    if($relative==='reconciliation/forward-history.sqlite' && $result['status']==='ok'){
                        $spool=new \Trademinator\Client\M3\HistorySpool(dirname($path));$removed=0;$moved=0;
                        for($batch=0;$batch<32;$batch++){
                            if(!Resources::allow($dir,'maintenance')){$complete=false;break;}
                            $moved=$spool->cleanup(256);$removed+=$moved;if($moved<256){break;}
                        }
                        if($moved===256){$complete=false;}$result['capture_records_removed']=$removed;unset($spool);
                    }
                    $results[$relative]=$result;
                } catch(Throwable $e) { $complete=false;$results[$relative]=['status'=>'error','error'=>$e->getMessage()]; }
            }
            if(!Resources::allow($dir,'maintenance')){return ['status'=>'deferred','reason'=>'resources','stores'=>$results];}
            try {
                $archived=\Trademinator\Client\M5\CalibrationArchive::maintain($dir);
                if($archived>=8){$complete=false;}
                if($archived>0){$results['calibration-history.sqlite']=['status'=>'ok','archived'=>$archived];}
                if(is_file($dir.'/chart-cache.sqlite')) {
                    $results['chart-cache.sqlite']=\Trademinator\Client\M6\ChartStore::maintain($dir);
                    if(($results['chart-cache.sqlite']['status']??'')==='deferred'){$complete=false;}
                }
            }catch(Throwable $e){$complete=false;$results['optional_maintenance']=['status'=>'error','error'=>$e->getMessage()];}
            return ['status'=>$complete?'complete':'deferred','stores'=>$results];
        } finally { flock($lock,LOCK_UN);fclose($lock); }
    }
}

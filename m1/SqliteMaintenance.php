<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;
use PDO;
use RuntimeException;

/** Maintenance is explicitly run by a separate process, never by the trading timer. */
final class SqliteMaintenance
{
    public static function configure(PDO $db,int $pages=1000):void
    {
        $db->exec('PRAGMA synchronous=FULL; PRAGMA journal_size_limit=16777216; PRAGMA wal_autocheckpoint='.max(1,$pages));
    }

    public static function work(string $path,bool $optimize=false,bool $truncate=false):array
    {
        if (!is_file($path) || is_link($path)) { throw new RuntimeException('Existing regular SQLite database required.'); }
        foreach (['-wal','-shm','.maintenance.lock'] as $suffix) {
            if (is_link($path.$suffix)) { throw new RuntimeException('Unsafe SQLite maintenance path.'); }
        }
        $lock=fopen($path.'.maintenance.lock','c');
        if (!$lock) { throw new RuntimeException('Cannot open maintenance lock.'); }
        chmod($path.'.maintenance.lock',0600);
        try {
            if (!flock($lock,LOCK_EX|LOCK_NB)) { return ['status'=>'skipped','reason'=>'maintenance_running']; }
            $start=hrtime(true);
            $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READWRITE]);
            $db->exec('PRAGMA busy_timeout=0; PRAGMA trusted_schema=OFF');
            if (strtolower((string)$db->query('PRAGMA journal_mode')->fetchColumn())!=='wal') {
                return ['status'=>'skipped','reason'=>'not_wal'];
            }
            self::configure($db);
            $before=is_file($path.'-wal')?filesize($path.'-wal'):0;
            $mode=$truncate?'TRUNCATE':'PASSIVE';
            $result=$db->query('PRAGMA wal_checkpoint('.$mode.')')->fetch(PDO::FETCH_NUM);
            if ($optimize) {
                // Compatible bounded analysis even before SQLite 3.46.
                $db->exec('PRAGMA analysis_limit=400; PRAGMA optimize=0x10002');
            }
            clearstatcache(true,$path.'-wal');
            return ['status'=>'ok','sqlite_version'=>$db->query('SELECT sqlite_version()')->fetchColumn(),
                'mode'=>$mode,'busy'=>(int)$result[0],'log_frames'=>(int)$result[1],
                'checkpointed_frames'=>(int)$result[2],'remaining_frames'=>max(0,(int)$result[1]-(int)$result[2]),
                'wal_bytes_before'=>$before,'wal_bytes_after'=>is_file($path.'-wal')?filesize($path.'-wal'):0,
                'page_count'=>(int)$db->query('PRAGMA page_count')->fetchColumn(),
                'freelist_count'=>(int)$db->query('PRAGMA freelist_count')->fetchColumn(),
                'page_size'=>(int)$db->query('PRAGMA page_size')->fetchColumn(),
                'synchronous'=>(int)$db->query('PRAGMA synchronous')->fetchColumn(),
                'optimized'=>$optimize,'elapsed_ms'=>(hrtime(true)-$start)/1000000];
        } finally { flock($lock,LOCK_UN);fclose($lock); }
    }
}

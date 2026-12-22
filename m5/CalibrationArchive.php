<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;
use PDO;
use Trademinator\Client\M1\{Paths,SqliteMaintenance};
/** Lossless cold storage. Scope locks stay in place; every archived generation is retained. */
final class CalibrationArchive
{
    private const KINDS=['winner','bars','attempt','errors'];
    private static function database(string $dir):PDO
    {
        $path=$dir.'/calibration-history.sqlite';
        foreach(['','-wal','-shm','-journal'] as $suffix){if(is_link($path.$suffix)){throw new \RuntimeException('Unsafe calibration history.');}}
        $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
        chmod($path,0600);$db->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=0');SqliteMaintenance::configure($db);
        $db->exec('CREATE TABLE IF NOT EXISTS artifacts(scope TEXT,generation TEXT,kind TEXT,payload BLOB,digest TEXT,PRIMARY KEY(scope,generation,kind)) WITHOUT ROWID;
            CREATE TABLE IF NOT EXISTS heads(scope TEXT PRIMARY KEY,generation TEXT,manifest TEXT NOT NULL) WITHOUT ROWID');return $db;
    }
    /** Caller holds the permanent per-scope lock. */
    public static function activate(string $path):void
    {
        $dir=dirname($path);$scope=basename($path);
        if(is_link($path.'.cold')){throw new \RuntimeException('Unsafe calibration marker.');}
        if(is_file($path.'.cold')){
            if(!is_file($dir.'/calibration-history.sqlite')){throw new \RuntimeException('Missing calibration history.');}
            $marker=json_decode((string)file_get_contents($path.'.cold',false,null,0,4096),true,16,JSON_THROW_ON_ERROR);
            if(!is_array($marker['manifest']??null) || !$marker['manifest']){throw new \RuntimeException('Invalid calibration recovery marker.');}
            $db=self::database($dir);$head=$db->prepare('SELECT manifest FROM heads WHERE scope=?');$head->execute([$scope]);$manifest=$head->fetchColumn();$head->closeCursor();
            $q=$db->prepare('SELECT a.* FROM artifacts a JOIN heads h ON h.scope=a.scope AND h.generation=a.generation WHERE a.scope=?');$q->execute([$scope]);
            $rows=$q->fetchAll();$q->closeCursor();
            $actual=[];foreach($rows as $r){$actual[$r['kind']]=$r['digest'];if(!in_array($r['kind'],self::KINDS,true) || !hash_equals($r['digest'],hash('sha256',$r['payload']))){throw new \RuntimeException('Damaged calibration history.');}}
            if($manifest!==false){$expected=json_decode($manifest,true,16,JSON_THROW_ON_ERROR);ksort($expected);ksort($actual);if($expected!==$actual || !$actual){throw new \RuntimeException('Incomplete calibration history.');}}
            $markerManifest=$marker['manifest'];ksort($markerManifest);
            if($manifest!==false && $markerManifest!==$actual){throw new \RuntimeException('Conflicting calibration recovery manifest.');}
            foreach($markerManifest as $kind=>$digest){
                if(!in_array($kind,self::KINDS,true)){throw new \RuntimeException('Invalid calibration recovery kind.');}
                $file=$path.'.'.$kind;
                if(is_link($file) || is_file($file) && !hash_equals($digest,hash_file('sha256',$file)) || $manifest===false && !is_file($file)){
                    throw new \RuntimeException('Incomplete calibration recovery evidence.');
                }
            }
            foreach($rows as $r){
                $file=$path.'.'.$r['kind'];if(is_link($file)){throw new \RuntimeException('Unsafe calibration file.');}
                if(!is_file($file)){Paths::atomicWrite($file,$r['payload']);}
            }
            if($rows){$db->prepare('DELETE FROM heads WHERE scope=?')->execute([$scope]);}
            unlink($path.'.cold');
        }
        $file=$path.'.use';clearstatcache(true,$file);
        if(!is_file($file) || time()-(int)filemtime($file)>=86400){Paths::atomicStatusJson($file,['at'=>time()],false);}
    }
    /** At most eight scopes / 32 MiB per scope. Oversized evidence stays untouched. */
    public static function maintain(string $dir,int $now=0):int
    {
        $now=$now?:time();$worker=$dir.'/backup-worker.lock';if(is_link($worker)){return 0;}
        $guard=fopen($worker,'c+b');if(!$guard){return 0;}
        try{
            if(!flock($guard,LOCK_EX|LOCK_NB)){return 0;}
            $db=null;$count=0;
            foreach(new \DirectoryIterator($dir) as $f){
                if($count>=8){break;}
                if($f->isLink() || !$f->isFile() || !preg_match('/^(backup-[a-f0-9]{64})\.lock$/D',$f->getFilename(),$m)){continue;}
                $path=$dir.'/'.$m[1];$lock=fopen($path.'.lock','c+b');if(!$lock){continue;}
                try{
                    if(!flock($lock,LOCK_EX|LOCK_NB) || is_file($path.'.job')){continue;}
                    $latest=is_file($path.'.use')?(int)filemtime($path.'.use'):0;$files=[];$bytes=0;
                    foreach(self::KINDS as $kind){$file=$path.'.'.$kind;if(is_link($file)){continue 2;}if(!is_file($file)){continue;}$latest=max($latest,(int)filemtime($file));$bytes+=filesize($file);$files[$kind]=$file;}
                    if(!$files || $now-$latest<90*86400 || $bytes>33554432){continue;}
                    $db??=self::database($dir);$q=$db->prepare('SELECT 1 FROM heads WHERE scope=?');$q->execute([$m[1]]);$has=$q->fetchColumn();$q->closeCursor();if($has){continue;}
                    $generation=bin2hex(random_bytes(12));$hashes=[];
                    foreach($files as $kind=>$file){$hashes[$kind]=hash_file('sha256',$file);}
                    Paths::atomicJson($path.'.cold',['generation'=>$generation,'manifest'=>$hashes]);$db->beginTransaction();
                    try{
                        $insert=$db->prepare('INSERT INTO artifacts VALUES(?,?,?,?,?)');
                        foreach($files as $kind=>$file){$payload=file_get_contents($file);if(!hash_equals($hashes[$kind],hash('sha256',$payload))){throw new \RuntimeException('Calibration changed during archival.');}$insert->execute([$m[1],$generation,$kind,$payload,$hashes[$kind]]);unset($payload);}
                        $db->prepare('INSERT INTO heads VALUES(?,?,?)')->execute([$m[1],$generation,json_encode($hashes,JSON_THROW_ON_ERROR)]);$db->commit();
                    }catch(\Throwable $e){if($db->inTransaction()){$db->rollBack();}throw $e;}
                    // Durable history precedes unlink. A crash at any point is safe to reactivate.
                    foreach($files as $kind=>$file){if(hash_equals($hashes[$kind],hash_file('sha256',$file))){unlink($file);}}
                    ++$count;
                }finally{flock($lock,LOCK_UN);fclose($lock);}
            }
            return $count;
        }finally{flock($guard,LOCK_UN);fclose($guard);}
    }
}

<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;
use PDO;
use RuntimeException;

/** Request-local immutable verified copies. No stat-only hash cache and no reuse
 * across reports. Bounds handles and disk space; excess readers verify normally. */
final class ArchiveSession
{
    private array $copies=[];
    private int $bytes=0;
    private string $dir;
    public function __construct()
    {
        $this->dir=sys_get_temp_dir().'/trademinator-report-'.bin2hex(random_bytes(12));
        if (!mkdir($this->dir,0700)) { throw new RuntimeException('history_unavailable'); }
    }
    public function get(string $path,string $digest,string $hardDigest):?PDO { return $this->copies[$path.'|'.$digest.'|'.$hardDigest]['db']??null; }
    public function parent(string $path,string $digest,string $hardDigest):?string { return $this->copies[$path.'|'.$digest.'|'.$hardDigest]['parent']; }
    public function keep(string $path,string $digest,PDO $fallback,?string $parent,string $hardDigest):PDO
    {
        $size=filesize($path);
        if (count($this->copies)>=8 || $size===false || $this->bytes+$size>268435456) { return $fallback; }
        $file=$this->dir.'/'.count($this->copies).'.sqlite';
        $in=fopen($path,'rb');$out=fopen($file,'xb');
        if (!$in || !$out) { throw new RuntimeException('history_unavailable'); }
        chmod($file,0600);$hash=hash_init('sha256');
        try {
            while (!feof($in)) {
                $chunk=fread($in,1048576);
                if ($chunk===false) { throw new RuntimeException('history_unavailable'); }
                hash_update($hash,$chunk);
                if (fwrite($out,$chunk)!==strlen($chunk)) { throw new RuntimeException('history_unavailable'); }
            }
        } finally { fclose($in);fclose($out); }
        if (!hash_equals($digest,hash_final($hash))) { unlink($file);throw new RuntimeException('history_unavailable'); }
        $db=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA query_only=ON; PRAGMA trusted_schema=OFF; PRAGMA cache_size=-2048');
        $this->copies[$path.'|'.$digest.'|'.$hardDigest]=['db'=>$db,'file'=>$file,'parent'=>$parent];$this->bytes+=$size;
        return $db;
    }
    public function __destruct()
    {
        $files=glob($this->dir.'/*.sqlite')?:[];$this->copies=[];
        foreach ($files as $file) { @unlink($file); }@rmdir($this->dir);
    }
}

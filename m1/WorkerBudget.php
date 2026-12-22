<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;

/** Admission for optional children. Critical trading processes are never delayed here. */
final class WorkerBudget
{
    public static function limit(string $role):string
    {
        $value=getenv('TRADEMINATOR_MEMORY_LIMIT_'.strtoupper($role));
        if ($value===false || $value==='') { $value=getenv('TRADEMINATOR_MEMORY_LIMIT'); }
        if ($value!==false && $value!=='') {
            if ($value!=='-1' && (!preg_match('/^[1-9][0-9]{0,9}[KMG]?$/iD',$value) || ini_parse_quantity($value)<16777216)) { throw new \RuntimeException('Invalid process memory budget.'); }
            return $value;
        }
        return match($role) { 'chart','valuation','backup','log','audit'=>'256M','visual'=>'384M',default=>'512M' };
    }
    public static function reserve(string $dir,string $role,int $seconds=1800):?string
    {
        if(!is_dir($dir) || is_link($dir)){throw new \RuntimeException('Existing data directory required for worker admission.');}
        $root=$dir.'/worker-budgets';
        if (is_link($root)) { return null; }
        if (!is_dir($root) && !@mkdir($root,0700,true) && !is_dir($root)) { return null; }
        if(is_link($root.'/lock')) { return null; }
        $lock=fopen($root.'/lock','c');if(!$lock){return null;}
        try {
            if(!flock($lock,LOCK_EX|LOCK_NB)){return null;}
            $limit=ini_parse_quantity(getenv('TRADEMINATOR_BACKGROUND_MEMORY_LIMIT')?:'768M');
            $bytes=ini_parse_quantity(self::limit($role));
            // An explicit unlimited role cannot be reserved within a finite background budget.
            if($bytes<0 || $limit<16777216 || $bytes>$limit){return null;}
            $sum=0;$count=0;
            foreach(new \DirectoryIterator($root) as $file) {
                if(!$file->isFile() || $file->isLink() || !str_ends_with($file->getFilename(),'.json')){continue;}
                if(++$count>64){return null;}
                $row=json_decode((string)file_get_contents($file->getPathname(),false,null,0,1024),true);
                if(!is_array($row)){return null;}
                $pid=(int)($row['pid']??0);
                $alive=$pid>0 && function_exists('posix_kill')?@posix_kill($pid,0):null;
                if($alive===false || $alive===null && ($row['until']??PHP_INT_MAX)<=time()){unlink($file->getPathname());continue;}
                $sum+=(int)($row['bytes']??$limit);
            }
            if($sum+$bytes>$limit){return null;}
            if(PHP_OS_FAMILY==='Linux' && is_readable('/proc/meminfo')) {
                $mem=file_get_contents('/proc/meminfo');
                if(preg_match('/MemAvailable:\s+(\d+)/',$mem,$m) && (int)$m[1]*1024<$bytes+134217728){return null;}
            }
            $path=$root.'/'.bin2hex(random_bytes(12)).'.json';
            Paths::atomicStatusJson($path,['bytes'=>$bytes,'until'=>time()+$seconds,'role'=>$role],false);
            return $path;
        } finally {flock($lock,LOCK_UN);fclose($lock);}
    }
    public static function attach(?string $path,int $pid):void
    {
        if($path===null || !is_file($path) || is_link($path)){return;}
        $row=json_decode((string)file_get_contents($path),true);$row['pid']=$pid;Paths::atomicStatusJson($path,$row,false);
    }
    public static function renew(?string $path,int $seconds=1800):void
    {
        if($path===null || !is_file($path) || is_link($path)){return;}
        $row=json_decode((string)file_get_contents($path),true);
        if(($row['until']??0)<time()+intdiv($seconds,2)){$row['until']=time()+$seconds;Paths::atomicStatusJson($path,$row,false);}
    }
    public static function release(?string $path):void { if($path!==null && is_file($path) && !is_link($path)){unlink($path);} }
}

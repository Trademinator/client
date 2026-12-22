<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;
use Trademinator\Client\M1\Paths;
/** File jobs remain the recovery authority. Notification is only a scheduling hint. */
final class CalibrationQueue
{
    public static function notify(string $dir):void{Paths::atomicStatusJson($dir.'/calibration-notify.json',['token'=>bin2hex(random_bytes(12))],false);}
    public static function token(string $dir):string
    {
        $path=$dir.'/calibration-notify.json';clearstatcache(true,$path);
        return !is_link($path)&&is_file($path)?(string)file_get_contents($path,false,null,0,128):'';
    }
    public static function oldest(string $dir):?string
    {
        $best=null;$time=PHP_INT_MAX;
        foreach(new \DirectoryIterator($dir) as $f){
            if($f->isLink() || !$f->isFile() || !preg_match('/^backup-[a-f0-9]{64}\.job$/D',$f->getFilename())){continue;}
            $at=$f->getMTime();$path=$f->getPathname();
            if($at<$time || $at===$time && ($best===null || strcmp($path,$best)<0)){$best=$path;$time=$at;}
        }
        return $best;
    }
}

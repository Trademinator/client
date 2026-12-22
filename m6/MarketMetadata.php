<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;
use Trademinator\Client\M1\Paths;

/** Public chart metadata only. Never consumed by order execution or qualification. */
final class MarketMetadata
{
    private const TTL=3600;
    private const BYTES=8388608;
    public static function load(object $client,string $dir,string $exchange,string $symbol,int $now=0):bool
    {
        $now=$now?:time();$root=$dir.'/chart-markets';
        if(is_link($root)){ $client->load_markets();return false; }
        if(!is_dir($root) && !@mkdir($root,0700,true) && !is_dir($root)){ $client->load_markets();return false; }
        $version=\ccxt\Exchange::$ccxt_version;
        $key=hash('sha256',json_encode([$exchange,$client::class,$version,'spot','strval','v1'],JSON_THROW_ON_ERROR));$path=$root.'/'.$key.'.json';
        $cached=null;
        if(!is_link($path) && is_file($path)) {
            $json=@file_get_contents($path,false,null,0,self::BYTES+1);
            if(is_string($json) && strlen($json)<=self::BYTES){$cached=json_decode($json,true,128);}
        }
        if(is_array($cached) && ($cached['at']??PHP_INT_MAX)<=$now && $now-($cached['at']??0)<self::TTL
            && isset($cached['markets'][$symbol]) && is_array($cached['currencies']??null)) {
            try{$client->set_markets($cached['markets'],$cached['currencies']);return true;}catch(\Throwable){/* Refresh invalid metadata. */}
        }
        $client->load_markets(true);
        // Cache failures must not turn a successful public metadata request into a failed chart.
        $lock=null;
        try {
            $data=['at'=>$now,'markets'=>$client->markets,'currencies'=>$client->currencies];
            $json=json_encode($data,JSON_THROW_ON_ERROR);
            if(strlen($json)>self::BYTES || is_link($path) || is_link($root.'/write.lock')){return false;}
            $lock=@fopen($root.'/write.lock','c');
            if(!$lock || !flock($lock,LOCK_EX|LOCK_NB)){return false;}
            // Serialize eviction and publication across workers; eight entries, each <=8 MiB.
            $files=array_values(array_filter(glob($root.'/*.json')?:[],static fn($file)=>$file!==$path));
            usort($files,static fn($a,$b)=>(@filemtime($a)?:0)<=>(@filemtime($b)?:0));
            while(count($files)>=8){$old=array_shift($files);if(!@unlink($old)){return false;}}
            Paths::atomicStatusJson($path,$data,false);
        } catch(\Throwable) { /* Optional public cache; live metadata is already loaded. */ }
        finally { if(is_resource($lock)){flock($lock,LOCK_UN);fclose($lock);} }
        return false;
    }
}

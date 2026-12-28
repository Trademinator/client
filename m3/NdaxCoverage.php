<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use Trademinator\Client\M1\Paths;

/**
 * Remember equivalence, never fills. A different catalogue, reader, boundary
 * or normalized trade (including fees) requires another per-market comparison.
 */
final class NdaxCoverage
{
    private ?string $verified=null;
    private ?string $pending=null;
    private ?string $file=null;
    private ?string $key=null;

    public function __construct(?string $directory, private string $scope, string $account)
    {
        if (!$directory) { return; }
        try {
            $file=$directory.'/ndax-coverage-'.hash('sha256',$account).'.json';
            $key=$file.'.key';
            if (is_link($file) || is_link($key)) { return; }
            if (!file_exists($key)) { Paths::atomicWrite($key,random_bytes(32)); }
            if (!is_file($key) || (PHP_OS_FAMILY!=='Windows' && (fileperms($key)&077)!==0)) { return; }
            $secret=file_get_contents($key,false,null,0,33);
            if (!is_string($secret) || strlen($secret)!==32) { return; }
            $this->file=$file;
            $this->key=$secret;
            if (!is_file($file)) { return; }
            $row=json_decode(file_get_contents($file,false,null,0,1024),true,4,JSON_THROW_ON_ERROR);
            if (!is_int($row['at']??null) || $row['at']>time() || $row['at']<=time()-604800
                || !is_string($row['digest']??null) || !is_string($row['mac']??null)) { return; }
            if (hash_equals($this->mac($row['digest'],$row['at']),$row['mac'])) {
                $this->verified=$row['digest'];
            }
        } catch (\Throwable) { /* A missing proof costs a per-market comparison. */ }
    }

    private function mac(string $digest,int $at):string
    {
        return hash_hmac('sha256',$this->scope.':'.$at.':'.$digest,$this->key);
    }

    public function matches(string $digest):bool
    {
        return $digest===($this->pending??$this->verified);
    }

    public function compare(array $wide,array $reference,string $digest):bool
    {
        // Once a previously qualified list changes, do not let a later
        // partial response resurrect an old match, even across restarts.
        if ($this->verified!==null && $this->file!==null && is_file($this->file)) {
            Paths::atomicJson($this->file,[]);
        }
        $this->pending=$this->verified=null;
        foreach ($wide as $id=>$fill) {
            if (($reference[$id]??null)!==$fill) {
                throw new \RuntimeException('NDAX trade evidence changed during coverage verification.');
            }
        }
        if (!$wide || count($wide)!==count($reference)) { return false; }
        $this->pending=$digest;
        return true;
    }

    /** Only called by the exact-reconciliation acceptance path. */
    public function accept():void
    {
        if (!$this->pending || !$this->file) { return; }
        try {
            $at=time();
            Paths::atomicJson($this->file,['at'=>$at,'digest'=>$this->pending,'mac'=>$this->mac($this->pending,$at)]);
        } catch (\Throwable) { /* Optional acceleration only. */ }
    }
}

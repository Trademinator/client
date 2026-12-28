<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use Trademinator\Client\M1\{Database,Paths};
use Throwable;

/**
 * Disposable inventory replay journal. Only complete timestamp groups are
 * published. Original observations, live readiness and permissions are never
 * restored. The caller holds the account's inventory preview lock throughout.
 */
final class SoftH
{
    private const MAX_LINE=8388608;
    private const MAX_BYTES=134217728;
    private $reader=null,$writer=null;
    private string $path,$temp,$secret,$scope;
    private \HashContext $mac;
    private array $prior=[],$results=[];
    private string $fingerprint;
    private int $groups=0,$hits=0,$bytes=0;
    private ?string $through=null;
    private bool $published=false,$restored=false;
    private ?array $end=null;
    private string $inputs;

    public static function open(Database $live,InventoryPreview $preview,string $account,array $settings):?self
    {
        if ($live->inTransaction() || in_array($live->path(),['',':memory:'],true)) { return null; }
        try {
            $self=new self();
            $self->path=$preview->path.'.soft-h.jsonl';
            $key=dirname($preview->path,2).'/.soft-h-'.hash('sha256',$account).'.key';
            if (is_link($key) || is_link($self->path)) { return null; }
            if (!file_exists($key)) { Paths::atomicWrite($key,random_bytes(32)); }
            if (!is_file($key) || (PHP_OS_FAMILY!=='Windows' && (fileperms($key)&077)!==0)) { return null; }
            $secret=@file_get_contents($key,false,null,0,33);
            if (!is_string($secret) || strlen($secret)!==32) { return null; }
            $self->secret=$secret;
            $q=$live->pdo()->prepare('SELECT exchange,hard_t0_json,opening_balances_json,supplementary_json FROM exchange_accounts WHERE id=?');
            $q->execute([$account]);
            $self->scope=hash('sha256',Numbers::json(['soft-h-v1',Database::SCHEMA_VERSION,
                FinancialSemantics::VERSION,Profit::identity(),$account,$settings,$q->fetch()]));
            $self->temp=$self->path.'.tmp';
            if (is_link($self->temp) || (file_exists($self->temp) && !@unlink($self->temp))) { return null; }
            $self->writer=@fopen($self->temp,'xb');
            if (!$self->writer || !@chmod($self->temp,0600)) { return null; }
            $self->mac=hash_init('sha256',HASH_HMAC,$secret);
            $self->write(['scope'=>$self->scope]);
            $self->inputs=self::inputs($preview->database());
            $self->reader=$self->verified();
            return $self;
        } catch (Throwable) { return null; }
    }

    /** Fingerprint normalized rows after fresh ingestion, including the baseline,
     * costs, transfer evidence, and each order's complete execution metadata. */
    private static function inputs(Database $db):string
    {
        $hash=hash_init('sha256');
        foreach (['markets','orders','operations','buys_vs_sells','transfer_labels','movement_reviews','transfer_label_archive','movement_review_archive'] as $table) {
            hash_update($hash,$table."\n");
            foreach ($db->pdo()->query("SELECT * FROM $table ORDER BY id") as $row) {
                // Observation times and projection counters have no financial role.
                unset($row['updated_at'],$row['revision'],$row['activity_revision']);
                // Length-prefixed binary-safe encoding for compressed archive rows.
                hash_update($hash,serialize($row));
            }
        }
        return hash_final($hash);
    }

    public function restore(InventoryPreview $preview):bool
    {
        if (!$this->reader || ($this->end['inputs']??null)!==$this->inputs
            || !$preview->restore($this->end['output'])) { return false; }
        $this->abort();
        $this->groups=$this->end['groups'];
        $this->through=$this->end['through'];
        $this->restored=$this->published=true;
        return true;
    }

    /** Authenticate the entire stream, including the footer, before using a
     * single receipt. Read the verified private copy to avoid replacement races. */
    private function verified()
    {
        if (!is_file($this->path) || !($in=@fopen($this->path,'rb'))) { return null; }
        try {
            $copy=@fopen('php://temp/maxmemory:1048576','w+b');
            if (!$copy) { return null; }
            $mac=hash_init('sha256',HASH_HMAC,$this->secret);
            $bytes=0;$n=0;
            while (($line=fgets($in,self::MAX_LINE+1))!==false) {
                $bytes+=strlen($line);
                if ($bytes>self::MAX_BYTES || !str_ends_with($line,"\n")) { return null; }
                if (str_starts_with($line,'{"hmac":')) {
                    $expected=Numbers::json(['hmac'=>hash_final($mac)])."\n";
                    if (fgetc($in)!==false || !feof($in) || !$n || !hash_equals($expected,$line)) { return null; }
                    if (isset($end)) { $this->end=Numbers::decode($end)['end']; }
                    rewind($copy);
                    return $copy;
                }
                hash_update($mac,$line);
                if (!$n++) {
                    if ($line!==Numbers::json(['scope'=>$this->scope])."\n") { return null; }
                } elseif (isset($end)) { return null; }
                elseif (str_starts_with($line,'{"end":')) { $end=$line; }
                elseif (fwrite($copy,$line)!==strlen($line)) { return null; }
            }
            return null;
        } finally { fclose($in); }
    }

    private function write(array $row):void
    {
        if (!$this->writer) { return; }
        $line=Numbers::json($row)."\n";
        $this->bytes+=strlen($line);
        if (strlen($line)>self::MAX_LINE || $this->bytes>self::MAX_BYTES-128
            || @fwrite($this->writer,$line)!==strlen($line)) { $this->abort(); return; }
        hash_update($this->mac,$line);
    }

    public function begin(string $at,array $pending):void
    {
        $this->prior=$this->results=[];
        if (!$this->writer) { return; }
        $hash=hash_init('sha256');
        foreach ($pending as $execution=>$events) {
            foreach ($events as $event) {
                unset($event['row']['updated_at'],$event['row']['observations_json']);
                hash_update($hash,Numbers::json([$execution,$event])."\n");
            }
        }
        $this->fingerprint=hash_final($hash);
        if (!$this->reader) { return; }
        $line=fgets($this->reader,self::MAX_LINE+1);
        $row=$line===false?null:Numbers::decode($line);
        if (($row['at']??null)!==$at || $row['events']!==$this->fingerprint) {
            $this->reader=null;
            return;
        }
        $this->prior=$row['results'];
    }

    /** Rehydrate the exact profit result only for the same chronological input,
     * including the live LIFO lot prefix, quantity, cost and fee evidence. */
    public function result(string $key,string $kind,array $input):?array
    {
        if (!$this->writer) { return null; }
        $digest=hash('sha256',Numbers::json([$kind,$input]));
        $this->results[$key]=['input'=>$digest];
        if (!$this->reader) { return null; }
        if (($this->prior[$key]['input']??null)!==$digest) {
            $this->reader=null;
            return null;
        }
        ++$this->hits;
        return $this->prior[$key]['result'];
    }

    public function record(string $key,array $result):void
    {
        if ($this->writer) { $this->results[$key]['result']=$result; }
    }

    public function complete(string $at):void
    {
        if (!$this->writer) { return; }
        $this->write(['at'=>$at,'events'=>$this->fingerprint,'results'=>$this->results]);
        $this->prior=$this->results=[];
        ++$this->groups;
        $this->through=$at;
    }

    public function publish(?InventoryPreview $success=null):void
    {
        if ($success && $this->writer && ($output=@hash_file('sha256',$success->path))!==false) {
            $this->write(['end'=>['inputs'=>$this->inputs,'output'=>$output,'groups'=>$this->groups,'through'=>$this->through]]);
        }
        if (!$this->writer) { return; }
        $footer=Numbers::json(['hmac'=>hash_final($this->mac)])."\n";
        $ok=@fwrite($this->writer,$footer)===strlen($footer) && @fflush($this->writer)
            && (!function_exists('fsync') || @fsync($this->writer));
        fclose($this->writer);
        $this->writer=null;
        if ($ok && !is_link($this->path) && @rename($this->temp,$this->path)) { $this->published=true; }
        else { @unlink($this->temp); }
    }

    public function stats():array
    {
        return ['restored_end'=>$this->restored,'groups'=>$this->groups,'through'=>$this->through,'restored_receipts'=>$this->hits,'published'=>$this->published];
    }

    private function abort():void
    {
        if ($this->writer) { fclose($this->writer); $this->writer=null; @unlink($this->temp); }
        $this->reader=null;
        $this->prior=$this->results=[];
    }
    public function __destruct() { $this->abort(); }
}

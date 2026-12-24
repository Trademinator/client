<?php
declare(strict_types=1);
namespace Trademinator\Client\M2;

use RuntimeException;
use Trademinator\Client\M1\Paths;

/** Operational commercial state is separate from financial accounting and live authorization. */
final class CommercialState
{
    public static function directory(string $dataDir): string
    {
        $dir = $dataDir.'/commercial';
        if (is_link($dir)) { throw new RuntimeException('Unsafe commercial directory.'); }
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) { throw new RuntimeException('Cannot create commercial directory.'); }
        return $dir;
    }
    public static function instance(string $dataDir): string
    {
        $dir = self::directory($dataDir);
        if (is_link($dir.'/identity.lock')) { throw new RuntimeException('Unsafe commercial identity lock.'); }
        $lock = fopen($dir.'/identity.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) { throw new RuntimeException('Cannot lock commercial identity.'); }
        try {
            $file = $dir.'/instance.json';
            if (!file_exists($file)) {
                $hex = bin2hex(random_bytes(16));
                $id = substr($hex,0,8).'-'.substr($hex,8,4).'-4'.substr($hex,13,3).'-8'.substr($hex,17,3).'-'.substr($hex,20);
                Paths::atomicJson($file, ['id' => $id]);
            }
            $id = self::read($file)['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D', $id)) { throw new RuntimeException('Invalid commercial identity.'); }
            return $id;
        } finally { flock($lock, LOCK_UN); fclose($lock); }
    }
    private static array $cache=[];
    public static function invalidate(string $file):void
    {
        if(isset(self::$cache[$file])){fclose(self::$cache[$file]['handle']);unset(self::$cache[$file]);}
    }
    public static function read(string $file): array
    {
        // Five reads at most; 1, 2, 4 and 8 ms backoff, with no stale-state fallback.
        for ($attempt = 0; $attempt < 5; ++$attempt) {
            if ($attempt > 0) { usleep(1000 << ($attempt - 1)); }
            clearstatcache(true,$file);
            if (is_link($file)) { self::invalidate($file);throw new RuntimeException('Unsafe commercial file.'); }
            $stat=@stat($file);
            if (!$stat) {
                self::invalidate($file);
                if ($attempt === 0) { return []; }
                // Disappearance after a raced read is not an empty (possibly emergency) state.
                continue;
            }
            $identity=static fn(array $s):array=>array_intersect_key($s,array_flip(['dev','ino','size','mtime','ctime']));
            $key=$identity($stat);$cached=self::$cache[$file]??null;
            if($cached && $key===$cached['identity'] && ($stat['ino']??0)>0){return $cached['value'];}
            self::invalidate($file);
            $handle=fopen($file,'rb');if(!$handle){throw new RuntimeException('Cannot read commercial state.');}
            try {
                $before=fstat($handle);$raw=stream_get_contents($handle,4194305);
                if(strlen($raw)>4194304){throw new RuntimeException('Commercial state exceeds limit.');}
                $beforeDecode=memory_get_usage(false);$value=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
                $heap=max(strlen($raw),memory_get_usage(false)-$beforeDecode);
                if(!is_array($value)){throw new RuntimeException('Invalid commercial state.');}
                clearstatcache(true,$file);$after=@stat($file);
                if (is_link($file)) { throw new RuntimeException('Unsafe commercial file.'); }
                if(!$after || $identity($before)!==$identity($after) || $identity(fstat($handle))!==$identity($before)) {
                    continue;
                }
                // Windows sharing modes may deny atomic replacement while a reader stays open.
                if(PHP_OS_FAMILY==='Windows' || ($before['ino']??0)<=0 || $heap>16777216){return $value;}
                // Keep the descriptor: an atomic replacement cannot reuse this cached inode.
                while(self::$cache && (count(self::$cache)>=8 || array_sum(array_column(self::$cache,'bytes'))+strlen($raw)>8388608 || array_sum(array_column(self::$cache,'heap'))+$heap>16777216)) {
                    self::invalidate(array_key_first(self::$cache));
                }
                self::$cache[$file]=['handle'=>$handle,'identity'=>$identity($before),'value'=>$value,'bytes'=>strlen($raw),'heap'=>$heap];$handle=null;
                return $value;
            } finally { if(is_resource($handle)){fclose($handle);} }
        }
        throw new RuntimeException('Commercial state changed while reading after 5 attempts.');
    }

    public static function balance(array $response): ?int
    {
        $balance = $response['meta']['credits']['balance'] ?? null;
        return is_int($balance) && $balance >= 0 ? $balance : null;
    }
    public static function recordBalance(string $dataDir, int $balance): void
    {
        if ($balance < 0) { throw new RuntimeException('Invalid credit balance.'); }
        Paths::atomicJson(self::directory($dataDir).'/balance.json', ['balance' => $balance, 'received_at' => time()]);
    }
    public static function validate(array $snapshot): array
    {
        if (($snapshot['protocol_version'] ?? null) !== 1 || !is_array($snapshot['markets'] ?? null)
            || !array_is_list($snapshot['markets']) || count($snapshot['markets']) > 10000
            || !is_string($snapshot['checked_at'] ?? null) || strtotime($snapshot['checked_at']) === false) {
            throw new RuntimeException('Invalid commercial protocol.');
        }
        $seen = [];
        foreach ($snapshot['markets'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || isset($seen[$row['id']])
                || !is_string($row['exchange'] ?? null) || !is_string($row['symbol'] ?? null)
                || !is_bool($row['owned_by_this_instance'] ?? null) || !is_bool($row['paid'] ?? null)
                || !is_bool($row['renewal_enabled'] ?? null) || !in_array($row['state'] ?? null, ['active','stopping','stopped','monitoring'], true)) {
                throw new RuntimeException('Invalid commercial market.');
            }
            foreach (['live_trading','paper_trading','intelligence'] as $permission) {
                if (!is_bool($row['permissions'][$permission] ?? null)) { throw new RuntimeException('Invalid commercial permissions.'); }
            }
            $seen[$row['id']] = true;
        }
        if (array_key_exists('coverage',$snapshot)) {
            $snapshot['coverage']=self::coverage($snapshot['coverage']);
        }
        return $snapshot;
    }
    public static function permits(array $snapshot, string $exchange, string $symbol, string $permission, ?int $now = null): bool
    {
        $now ??= time();
        try { self::validate($snapshot); } catch (\Throwable) { return false; }
        if ($permission === 'live_trading' && ($snapshot['live_disclosures_current'] ?? null) !== true) {
            return false;
        }
        $checked = strtotime($snapshot['checked_at']);
        if ($checked > $now + 5 || $now - $checked >= 120) { return false; }
        foreach ($snapshot['markets'] as $row) {
            if ($row['exchange'] !== $exchange || $row['symbol'] !== $symbol) { continue; }
            if (!$row['owned_by_this_instance'] || $row['state'] !== 'active' || ($row['permissions'][$permission] ?? false) !== true) { return false; }
            if ($permission === 'live_trading' || $row['paid']) {
                return $row['paid'] && is_string($row['paid_until'] ?? null) && strtotime($row['paid_until']) > $now;
            }
            return ($snapshot['fallback_required'] ?? false) === false && ($row['free_fallback'] ?? false) === true;
        }
        return false;
    }
    private static function coverage(mixed $forecast): array
    {
        if (!is_array($forecast)) { throw new RuntimeException('Invalid coverage.'); }
        foreach (['balance','renewing','affected'] as $field) {
            if (!is_int($forecast[$field]??null) || $forecast[$field]<0) { throw new RuntimeException('Invalid coverage count.'); }
        }
        foreach (['first_at','last_at'] as $field) {
            if (!array_key_exists($field,$forecast) || ($forecast[$field]!==null
                && (!is_int($forecast[$field]) || $forecast[$field]<0 || $forecast[$field]>253402300799))) {
                throw new RuntimeException('Invalid coverage time.');
            }
        }
        if ($forecast['affected']>$forecast['renewing'] || $forecast['renewing']>10000
            || ($forecast['last_at']!==null && ($forecast['first_at']===null || $forecast['last_at']<$forecast['first_at']))
            || (($forecast['affected']>0)!==($forecast['first_at']!==null))
            || (isset($forecast['first_market']) && (!is_string($forecast['first_market']) || strlen($forecast['first_market'])>200))) {
            throw new RuntimeException('Inconsistent coverage.');
        }
        if (isset($forecast['notice'])) {
            $event=$forecast['notice'];
            $levels=['CREDITS_ADVISORY'=>'info','CREDITS_WARNING'=>'warning','CREDITS_CRITICAL'=>'critical',
                'CREDITS_PARTIAL_EXHAUSTION'=>'critical','CREDITS_EXHAUSTED'=>'critical','CREDITS_RESTORED'=>'info'];
            if (!$forecast['renewing'] || !is_array($event) || !is_string($event['id']??null)
                || !preg_match('/^[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12}$/D',$event['id'])
                || !is_string($event['code']??null) || !isset($levels[$event['code']])
                || ($event['severity']??null)!==$levels[$event['code']]) { throw new RuntimeException('Invalid credit event.'); }
            foreach (['title','message'] as $field) {
                if (!is_string($event[$field]??null) || strlen($event[$field])>1024 || preg_match('/[\\x00-\\x1f]/',$event[$field])) {
                    throw new RuntimeException('Invalid credit message.');
                }
            }
            $forecast['notice']=array_intersect_key($event,array_flip(['id','code','severity','title','message']));
        }
        return array_intersect_key($forecast,array_flip(['first_at','last_at','balance','renewing','affected','first_market','notice']));
    }

    public static function estimate(?int $balance, array $snapshot, ?int $now = null): ?float
    {
        if ($balance === null) { return null; }
        $now ??= time();
        if (array_key_exists('coverage',$snapshot)) {
            $coverage=$snapshot['coverage'];
            return $coverage['first_at']===null || $coverage['balance']!==$balance
                ? null : round(max(0,$coverage['first_at']-$now)/3600,2);
        }
        // Older Servers supply only the approximate market snapshot.
        $active = array_filter($snapshot['markets'] ?? [], static fn(array $m): bool => ($m['renewal_enabled'] ?? false) === true);
        if (!$active) { return null; }
        $remaining = array_map(static fn(array $m): float => max(0, (strtotime($m['paid_until'] ?? '') - $now) / 3600), $active);
        return round($balance / count($active) + min($remaining), 2);
    }
}

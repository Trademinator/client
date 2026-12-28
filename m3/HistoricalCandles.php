<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use PDO;
use Throwable;
use Trademinator\Client\M1\Paths;

/** Disposable, authenticated public OHLCV responses. Never a source of trading rules. */
final class HistoricalCandles
{
    private const DAY = 86400;
    private PDO $db;
    private string $secret;
    private string $adapter;
    private array $stats = ['exact_hits'=>0, 'later_hits'=>0, 'writes'=>0, 'errors'=>0];

    public static function open(?string $directory): ?self
    {
        if (!$directory || !is_dir($directory)) { return null; }
        try {
            return new self($directory);
        } catch (Throwable) {
            return null; // Always fall back to the reader if local storage fails.
        }
    }

    private function __construct(string $directory)
    {
        $path = $directory.'/historical-candles.sqlite';
        $key = $directory.'/.historical-candles.key';
        foreach ([$path, $key, $path.'-wal', $path.'-shm', $path.'-journal'] as $file) {
            if (is_link($file)) { throw new \RuntimeException('Unsafe price cache path'); }
        }
        if (!file_exists($key)) { Paths::atomicWrite($key, random_bytes(32)); }
        if (!is_file($key) || (PHP_OS_FAMILY !== 'Windows' && (fileperms($key) & 077) !== 0)) {
            throw new \RuntimeException('Unsafe price cache key');
        }
        $this->secret = file_get_contents($key, false, null, 0, 33);
        if (strlen($this->secret) !== 32) { throw new \RuntimeException('Invalid price cache key'); }
        $this->adapter = \Composer\InstalledVersions::getReference('ccxt/ccxt') ?? 'unknown';
        $this->db = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        if (PHP_OS_FAMILY !== 'Windows') { chmod($path, 0600); }
        $this->db->exec('PRAGMA busy_timeout=50; PRAGMA trusted_schema=OFF; PRAGMA synchronous=FULL;
            CREATE TABLE IF NOT EXISTS candles (
                scope TEXT PRIMARY KEY, observed INTEGER NOT NULL, expires INTEGER NOT NULL,
                bars TEXT NOT NULL, mac TEXT NOT NULL
            ) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS candle_expiry ON candles(expires)');
        $this->db->exec('CREATE TABLE IF NOT EXISTS observations (
            scope TEXT PRIMARY KEY, observed INTEGER NOT NULL, expires INTEGER NOT NULL,
            evidence TEXT NOT NULL, mac TEXT NOT NULL) WITHOUT ROWID;
            CREATE INDEX IF NOT EXISTS observation_expiry ON observations(expires)');
        $this->db->exec('DELETE FROM observations WHERE scope IN
            (SELECT scope FROM observations WHERE expires <= '.time().' ORDER BY expires LIMIT 256)');
        $this->db->exec('DELETE FROM candles WHERE scope IN
            (SELECT scope FROM candles WHERE expires <= '.time().' ORDER BY expires LIMIT 256)');
    }

    public function scope(object $client, string $symbol, string $period, int $start, int $width): ?string
    {
        // Leave a full day after close for late data. Re-evaluate market support on every run.
        if ($start < 0 || $start + $width > (time() - self::DAY) * 1000) { return null; }
        try {
            $market = $client->markets[$symbol];
            if (empty($client->id) || empty($market['id'])) { return null; }
            return json_encode(['open-v1',FinancialSemantics::VERSION,$this->adapter,
                $client::class,$client->id,hash('sha256',json_encode($client->urls['api'] ?? null,JSON_THROW_ON_ERROR)),$client->options['defaultType'] ?? null,
                $client->sandboxMode ?? false,$symbol,array_intersect_key($market,array_flip([
                    'id','baseId','quoteId','type','contractSize','precision','settleId','linear','inverse'
                ])),$period,$client->timeframes[$period],$start,$width,2], JSON_THROW_ON_ERROR);
        } catch (Throwable) { return null; }
    }

    private function mac(string $scope, int $observed, int $expires, string $bars): string
    {
        return hash_hmac('sha256', $scope."\n".$observed."\n".$expires."\n".$bars, $this->secret);
    }

    public function read(?string $scope, int $start): ?array
    {
        if ($scope === null) { return null; }
        try {
            $query = $this->db->prepare('SELECT * FROM candles WHERE scope=? AND length(bars)<2048');
            $query->execute([$scope]);
            $row = $query->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['observed'] > time() || $row['expires'] <= time()) { return null; }
            if (!hash_equals($this->mac($scope,$row['observed'],$row['expires'],$row['bars']),$row['mac'])) {
                ++$this->stats['errors'];
                return null;
            }
            $bars = json_decode($row['bars'],true,8,JSON_THROW_ON_ERROR);
            if ($bars[0][0]!==$start) {
                $this->outside($scope,$start,json_decode($scope,true)[13],$bars,$row['observed']);
            }
            ++$this->stats[$bars[0][0] === $start ? 'exact_hits' : 'later_hits'];
            return $bars;
        } catch (Throwable) { ++$this->stats['errors']; return null; }
    }

    public function save(?string $scope, int $start, int $width, mixed $bars): void
    {
        if ($scope === null || !is_array($bars) || !$bars || count($bars)>2) { return; }
        try {
            $now = time();
            $pairs = [];
            $previous = $start - 1;
            foreach ($bars as $bar) {
                $ts = $bar[0] ?? null;
                if (!is_int($ts) || $ts <= $previous || $ts % $width !== 0 || $ts > $now*1000) { return; }
                $open = Numbers::decimal($bar[1] ?? null);
                if (bccomp($open,'0',24)<=0) { return; }
                $pairs[] = [$ts,$open];
                $previous = $ts;
            }
            // A full page starting later can only trigger the normal fallback.
            // Never use a later price, or persist an empty/partial miss or transport failure.
            $exact = $pairs[0][0] === $start;
            if (!$exact && count($pairs)!==2) { return; }
            if ($exact) { $pairs = [$pairs[0]]; }
            $expires = $now + ($exact ? 7*self::DAY : 3600);
            $json = json_encode($pairs,JSON_THROW_ON_ERROR);
            $put = $this->db->prepare('INSERT OR REPLACE INTO candles VALUES (?,?,?,?,?)');
            $put->execute([$scope,$now,$expires,$json,$this->mac($scope,$now,$expires,$json)]);
            ++$this->stats['writes'];
        } catch (Throwable) { ++$this->stats['errors']; }
    }

    public function evidence(string $scope):?array
    {
        try {
            $q=$this->db->prepare('SELECT * FROM observations WHERE scope=? AND length(evidence)<8192');
            $q->execute([$scope]);
            $r=$q->fetch(PDO::FETCH_ASSOC);
            if (!$r || $r['observed']>time() || $r['expires']<=time()) { return null; }
            if (!hash_equals($this->mac($scope,$r['observed'],$r['expires'],$r['evidence']),$r['mac'])) {
                ++$this->stats['errors'];
                return null;
            }
            return json_decode($r['evidence'],true,12,JSON_THROW_ON_ERROR);
        } catch (Throwable) { ++$this->stats['errors']; return null; }
    }

    public function rememberEvidence(string $scope,array $evidence,int $ttl):void
    {
        try {
            $now=time();
            $json=json_encode($evidence,JSON_THROW_ON_ERROR);
            $this->db->prepare('INSERT OR REPLACE INTO observations VALUES(?,?,?,?,?)')->execute([
                $scope,$now,$now+$ttl,$json,$this->mac($scope,$now,$now+$ttl,$json)]);
        } catch (Throwable) { ++$this->stats['errors']; }
    }

    // Only Kraken spot OHLC has this verified rolling window. A two-row
    // miss alone never establishes a boundary for arbitrary providers.
    public function outside(?string $scope, int $start, int $width, ?array $bars=null,?int $observed=null):bool
    {
        if (!$scope) { return false; }
        $s=json_decode($scope,true);
        if (($s[4]??null)!=='kraken' || !in_array($s[3],['ccxt\\async\\kraken',KrakenReadClient::class],true)
            || ($s[9]['type']??'spot')!=='spot' || !in_array($width,[60000,3600000,86400000],true)
            || $width!==$s[13] || $s[12]!==$start) { return false; }
        // The two readers use the same CCXT OHLC implementation. Retain
        // endpoint, market identity, environment, precision, period and build.
        $s[3]='kraken-spot-720-v1';
        $s[12]=null;
        $key='coverage:'.hash('sha256',serialize($s));
        if ($bars!==null) {
            $first=$bars[0][0]??null;
            $observed??=time();
            $window=intdiv($observed*1000,$width)*$width-720*$width;
            if (count($bars)===2 && $first===$window && $first>$start
                && ($bars[1][0]??null)===$first+$width) {
                try {
                    foreach ($bars as $bar) {
                        if (bccomp(Numbers::decimal($bar[1]??null),'0',24)<=0) { return false; }
                    }
                    $ttl=self::DAY- (time()-$observed);
                    if ($ttl>0 && $ttl<=self::DAY && ($this->evidence($key)['first']??-1)<$first) {
                        $this->rememberEvidence($key,['first'=>$first],$ttl);
                    }
                } catch (Throwable) { return false; }
            }
            return false;
        }
        $first=$this->evidence($key)['first']??null;
        if (!is_int($first) || $start>=$first) { return false; }
        $this->stats['coverage_skips']=($this->stats['coverage_skips']??0)+1;
        return true;
    }

    public function recordBatch(int $points):void
    {
        $this->stats['server_batches']=($this->stats['server_batches']??0)+1;
        $this->stats['server_points']=($this->stats['server_points']??0)+$points;
    }

    public static function invalidate(string $directory):void
    {
        if (!is_file($directory.'/historical-candles.sqlite')) { return; }
        $cache=new self($directory);
        $cache->db->exec('BEGIN IMMEDIATE; DELETE FROM candles; DELETE FROM observations; COMMIT');
    }

    public function stats(): array { return $this->stats; }
}

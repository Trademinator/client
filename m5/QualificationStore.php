<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M1\Paths;
use Trademinator\Client\M3\Settings;

/** Local owner-reviewed evidence, not a configuration option or an exchange permission. */
final class QualificationStore
{
    public const VERSION = 'm5-qualification-v1';
    public const SUITES = ['m5','m3-exchange-events','m3-cryptocom-history','m3-cryptocom-evidence',
        'm3-cryptocom-snapshot','m3-kraken-history','m3-financial-preparation','m5-financial-handoff',
        'm5-preparation-copy','m5-financial-preparation','m5-strategy','m5-strategy-ledger','m5-strategy-provider',
        'm5-strategy-parity','m5-dispatch','m5-worker','m5-observe','m5-monitor-runtime','m5-supervision','m5-qualification'];
    private readonly string $directory;
    private readonly string $build;

    public function __construct(string $dataDir, ?string $build = null)
    {
        $this->directory = $dataDir.'/qualification';
        $this->build = $build ?? self::build();
    }

    /** Invalidate old evidence when the execution, accounting or dependency implementation changes. */
    public static function build(): string
    {
        $root = dirname(__DIR__); $files = [$root.'/composer.lock', $root.'/composer.json',$root.'/vendor/composer/installed.json'];
        foreach (['m1','m2','m3','m4','m5','compat','tools','tests'] as $directory) {
            foreach (glob($root.'/'.$directory.'/*.php') ?: [] as $path) { $files[] = $path; }
        }
        sort($files, SORT_STRING); $hash = hash_init('sha256');
        hash_update($hash,PHP_VERSION_ID."\0".PHP_INT_SIZE."\n");
        foreach ($files as $path) {
            $digest = hash_file('sha256', $path);
            if (!is_string($digest)) { throw new RuntimeException('Cannot fingerprint qualification implementation.'); }
            hash_update($hash, substr($path, strlen($root))."\0".$digest."\n");
        }
        return hash_final($hash);
    }

    public function assertBuildCurrent():void
    {
        if ($this->build!==self::build()) { throw new RuntimeException('Qualification implementation changed during the operation.'); }
    }

    private static function canonical(array $value): array
    {
        if (!array_is_list($value)) { ksort($value, SORT_STRING); }
        foreach ($value as &$item) { if (is_array($item)) { $item = self::canonical($item); } }
        unset($item);
        return $value;
    }
    private static function encode(array $value): string
    { return json_encode(self::canonical($value), JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }

    private function ensureDirectory(bool $create): bool
    {
        clearstatcache(true,$this->directory);
        if (is_link($this->directory)) { throw new RuntimeException('Unsafe qualification directory.'); }
        if (!is_dir($this->directory)) {
            if (!$create) { return false; }
            if (!mkdir($this->directory,0700) && !is_dir($this->directory)) { throw new RuntimeException('Cannot create qualification directory.'); }
            if (PHP_OS_FAMILY==='Windows') { \Trademinator\Client\M1\Control::hardenWindowsDirectory($this->directory); }
        }
        if (PHP_OS_FAMILY!=='Windows' && (fileperms($this->directory)&0077)!==0) {
            throw new RuntimeException('Qualification directory must be private (0700).');
        }
        return true;
    }
    private function path(array $market): string
    { return $this->directory.'/'.hash('sha256',self::encode(Journal::market($market))).'.json'; }
    private function key(bool $create): string
    {
        $path = $this->directory.'/identity.key';
        clearstatcache(true,$path);
        if (is_link($path)) { throw new RuntimeException('Unsafe qualification key.'); }
        if (!is_file($path) && $create) { Paths::atomicWrite($path,bin2hex(random_bytes(32))); }
        if (!is_file($path) || (PHP_OS_FAMILY!=='Windows' && (fileperms($path)&0077)!==0)) {
            throw new RuntimeException('Missing or insecure qualification key.');
        }
        $key=file_get_contents($path);
        if (!is_string($key)||!preg_match('/^[a-f0-9]{64}$/D',$key)) { throw new RuntimeException('Invalid qualification key.'); }
        return $key;
    }
    private function read(string $path): ?array
    {
        if (!$this->ensureDirectory(false)) { return null; }
        clearstatcache(true,$path);
        if (is_link($path)) { throw new RuntimeException('Unsafe qualification record.'); }
        if (!file_exists($path)) { return null; }
        if (!is_file($path)||filesize($path)>2097152||(PHP_OS_FAMILY!=='Windows'&&(fileperms($path)&0077)!==0)) {
            throw new RuntimeException('Invalid private qualification record.');
        }
        $envelope=json_decode((string)file_get_contents($path),true,64,JSON_THROW_ON_ERROR);
        if (!is_array($envelope['record']??null)||!is_string($envelope['mac']??null)
            || !hash_equals(hash_hmac('sha256',self::encode($envelope['record']),$this->key(false)),$envelope['mac'])) {
            throw new RuntimeException('Qualification record integrity check failed.');
        }
        return $envelope['record'];
    }
    private function write(string $path,array $record): void
    {
        $this->ensureDirectory(true);
        Paths::atomicJson($path,['record'=>$record,'mac'=>hash_hmac('sha256',self::encode($record),$this->key(true))]);
    }

    /** Bind both the exact resolved account policy and actual credential values, never store credentials. */
    public function binding(array $market,array $settings): string
    {
        $m=Journal::market($market);
        $matches=array_values(array_filter($settings['accounts']??[],static fn($a)=>
            ($a['account_id']??null)===$m['account_id'] && ($a['exchange']??$m['exchange'])===$m['exchange']));
        if (count($matches)!==1) { throw new RuntimeException('Qualification requires a unique resolved account.'); }
        $account=$matches[0]+['exchange'=>$m['exchange']];
        return hash_hmac('sha256',self::encode(['market'=>$m,'settings'=>$settings,
            'credentials'=>Settings::ccxtCredentials($m['exchange'],$account)]),$this->key(false));
    }

    public function record(array $market): ?array { return $this->read($this->path($market)); }
    public function offline(): ?array { return $this->read($this->directory.'/offline.json'); }

    /** The caller runs the allowlisted local suites, not an import of user-supplied JSON. */
    public function captureOffline(array $results): void
    {
        if (array_keys($results)!==self::SUITES) { throw new RuntimeException('Incomplete offline suite set.'); }
        foreach ($results as $suite=>$result) {
            if (($result['suite']??null)!==$suite||($result['status']??null)!=='passed'
                ||!is_int($result['checks']??null)||$result['checks']<=0
                ||($result['network_requests']??null)!==0||($result['exchange_orders_submitted']??null)!==0
                ||($result['exchange_orders_cancelled']??0)!==0) {
                throw new RuntimeException('Offline suite did not supply passing zero-write evidence.');
            }
        }
        $previous=$this->offline();
        if (($previous['build']??null)===$this->build&&($previous['suites']??null)===$results) { return; }
        $this->write($this->directory.'/offline.json',['version'=>self::VERSION,'build'=>$this->build,
            'captured_at'=>time(),'suites'=>$results]);
    }

    private function requireOffline(): array
    {
        $offline=$this->offline();
        if (($offline['version']??null)!==self::VERSION||($offline['build']??null)!==$this->build
            ||array_keys($offline['suites']??[])!==self::SUITES) {
            throw new RuntimeException('Current offline qualification evidence is required.');
        }
        return $offline;
    }

    public static function validReadOnly(array $r): bool
    {
        foreach (['read_only','read_only_snapshot_verified','isolated_replay','m3_wallet_reconciled',
            'm3_inventory_balanced','market_registered','market_acquisition_cost_known','market_no_unmatched_sells',
            'wallet_confirmed_after_preparation','live_fee_policy_ready'] as $key) {
            if (($r[$key]??null)!==true) { return false; }
        }
        foreach (['source_ledger_modified','configuration_changed','live_execution_qualified'] as $key) {
            if (($r[$key]??null)!==false) { return false; }
        }
        foreach (['exchange_orders_submitted','exchange_orders_cancelled','source_financial_operations_written',
            'wallet_discrepancy_count','markets_with_unknown_cost','pending_transfer_reviews','pending_movement_reviews',
            'open_order_count','transfer_block_count'] as $key) {
            if (($r[$key]??null)!==0) { return false; }
        }
        if (($r['exchange']??null)==='cryptocom'
            && (($r['cryptocom_history_coverage']['complete']??null)!==true
                ||($r['cryptocom_trade_ledger_verified']??null)!==true
                ||($r['cryptocom_funding_effects_verified']??null)!==true
                ||!in_array([$r['cryptocom_funding_verification']??null,$r['cryptocom_funding_identity_verified']??null],
                    [['empty',true],['category_totals_only',false]],true))) { return false; }
        if (($r['exchange']??null)==='kraken'&&(($r['trade_ledger_fee_verified']??null)!==true
            ||($r['transfer_history_verified']??null)!==true)) { return false; }
        return ($r['status']??null)==='financial_preparation_passed'
            &&($r['production_financial_preparation']??null)==='verified_in_isolated_copy'
            &&($r['financial_handoff']??null)==='shared_lease_and_generation_verified'
            &&($r['market_state']??null)==='ACTIVE'&&($r['market_status']??null)==='confirmed_active'
            &&($r['controlled_live']??null)==='not_run';
    }

    /** Called only after the actual isolated preparation and cleanup succeed. */
    public function captureReadOnly(array $market,array $settings,array $report): array
    {
        $m=Journal::market($market);
        if (!self::validReadOnly($report)||($report['exchange']??null)!==$m['exchange']
            ||($report['symbol']??null)!==$m['symbol']) { throw new RuntimeException('Read-only preparation is incomplete.'); }
        $offline=$this->requireOffline();
        $old=$this->record($m);
        if (isset($old['trial']) && !in_array($old['trial']['state'],['verified','planned'],true)) {
            throw new RuntimeException('Unresolved controlled-live attempt must be reviewed first.');
        }
        $binding=$this->binding($m,$settings);
        $record=['version'=>self::VERSION,'market'=>$m,'build'=>$this->build,'binding'=>$binding,
            'offline_digest'=>hash('sha256',self::encode($offline)),
            'read_only'=>['captured_at'=>time(),'report'=>$report],'read_only_review'=>null,
            'trial'=>null,'controlled_evidence'=>[],'final_review'=>null,'revoked'=>false,
            'revision'=>bin2hex(random_bytes(32))];
        // Recapture is deliberately a new evidence chain, never inherits controlled proof.
        if ($old!==null) {
            if (!is_string($old['revision']??null)||!preg_match('/^[a-f0-9]{64}$/D',$old['revision'])) {
                throw new RuntimeException('Invalid qualification revision.');
            }
            $this->write($this->directory.'/archived-'.$old['revision'].'.json',$old);
        }
        $this->write($this->path($m),$record);
        return $record;
    }

    public function current(array $market,array $settings): array
    {
        $m=Journal::market($market); $r=$this->record($m); $offline=$this->requireOffline();
        if (($r['version']??null)!==self::VERSION||($r['build']??null)!==$this->build
            ||self::encode($r['market']??[])!==self::encode($m)||($r['revoked']??null)!==false
            ||($r['binding']??null)!==$this->binding($m,$settings)
            ||($r['offline_digest']??null)!==hash('sha256',self::encode($offline))
            ||!self::validReadOnly($r['read_only']['report']??[])) {
            throw new RuntimeException('Current account-specific qualification evidence is required.');
        }
        return $r;
    }

    public function token(array $record,string $action): string
    { return hash_hmac('sha256',$action."\0".self::encode($record),$this->key(false)); }

    public function requireToken(array $record,string $action,string $token): void
    {
        if (!hash_equals($this->token($record,$action),$token)) { throw new RuntimeException('Stale or mismatched qualification action token.'); }
    }

    public function review(array $market,array $settings,string $stage,string $token,string $reason): array
    {
        $record=$this->current($market,$settings);
        if (!in_array($stage,['read_only','final'],true)||trim($reason)===''||strlen($reason)>500) {
            throw new RuntimeException('An individual review stage and nonempty audit reason are required.');
        }
        $this->requireToken($record,'review_'.$stage,$token);
        if ($stage==='read_only') {
            if ($record['read_only_review']!==null) { throw new RuntimeException('Read-only evidence already reviewed.'); }
            $record['read_only_review']=['at'=>time(),'reason'=>$reason];
        } else {
            if (!self::controlledPassed($record)||$record['final_review']!==null||$record['read_only_review']===null) {
                throw new RuntimeException('Complete controlled-live evidence is required before final review.');
            }
            $record['final_review']=['at'=>time(),'reason'=>$reason];
        }
        return $this->save($record);
    }

    public function save(array $record): array
    {
        $record['revision']=bin2hex(random_bytes(32));
        $this->write($this->path($record['market']),$record);
        return $record;
    }

    public function revoke(array $market,string $token,string $reason): array
    {
        $r=$this->record($market);
        if ($r===null||trim($reason)===''||strlen($reason)>500) { throw new RuntimeException('Existing evidence and a revocation reason are required.'); }
        $this->requireToken($r,'revoke',$token);
        $r['revoked']=true;$r['revocation']=['at'=>time(),'reason'=>$reason];
        return $this->save($r);
    }

    public static function controlledPassed(array $r): bool
    {
        if (($r['trial']['state']??null)!=='verified') { return false; }
        $fills=['buy'=>false,'sell'=>false]; $cancel=false; $ids=[];
        foreach ($r['controlled_evidence']??[] as $e) {
            if (($e['reconciled']??null)!==true||!is_string($e['order_id']??null)
                ||isset($ids[$e['order_id']])||!isset($fills[$e['side']??''])
                ||!is_string($e['m3_order_evidence']['order_digest']??null)
                ||!preg_match('/^[a-f0-9]{64}$/D',$e['m3_order_evidence']['order_digest'])) { return false; }
            $ids[$e['order_id']]=true;
            if (($e['filled']??null)===true) { $fills[$e['side']]=true; }
            if (($e['cancel_verified']??null)===true) { $cancel=true; }
        }
        return $fills['buy']&&$fills['sell']&&$cancel;
    }

    public function requireQualified(array $market,array $settings): void
    {
        $r=$this->current($market,$settings);
        if ($r['read_only_review']===null||$r['final_review']===null||!self::controlledPassed($r)) {
            throw new RuntimeException('Complete reviewed controlled-live qualification is required.');
        }
    }
}

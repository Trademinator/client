<?php
declare(strict_types=1);

namespace Trademinator\Client\M1;

/** Bounded, payload-free evidence. Never reads credentials, wallets or raw logs. */
final class Diagnostics
{
    private static ?string $directory = null;
    private static string $id = '';
    private static string $reserve = '';
    private static array $state = [];
    private static float $nextSample = 0;
    private static string $initialLimit = '';
    private static bool $registered = false;
    private static float $nextWarning=0;
    private static ?array $warning=null;

    public static function memoryDefault(): void
    {
        self::$initialLimit = (string) ini_get('memory_limit');
        $script=basename($_SERVER['SCRIPT_FILENAME']??'');
        $role=match($script) {
            'create-backups.php','verify-backups.php'=>'backup','drain-valuations.php'=>'valuation',
            'visual-worker.php'=>'visual','m6-archive.php'=>'log','scheduled-maintenance.php','sqlite-maintenance.php'=>'maintenance',
            'paper-worker.php'=>'paper','m5-worker.php'=>'execution','calibrate.php'=>'calibration',default=>'daemon'
        };
        $target=WorkerBudget::limit($role);
        if ($target !== self::$initialLimit && ini_set('memory_limit', $target) === false) {
            throw new \RuntimeException('Cannot apply the Trademinator PHP memory limit.');
        }
    }

    public static function takeMemoryWarning():?array { $warning=self::$warning;self::$warning=null;return $warning; }

    public static function start(string $dataDir, string $role): void
    {
        if (self::$directory !== null) { return; }
        try {
            $directory = $dataDir.'/diagnostics';
            if (is_link($directory)) { throw new \RuntimeException('Unsafe diagnostic directory.'); }
            if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new \RuntimeException('Cannot create diagnostic directory.');
            }
            if (PHP_OS_FAMILY !== 'Windows' && !@chmod($directory, 0700)) {
                throw new \RuntimeException('Cannot restrict diagnostic directory.');
            }
            // Creation order breaks filesystem mtime ties during rapid worker restarts.
            self::$id = sprintf('%016x', (int)(microtime(true) * 1000000)).bin2hex(random_bytes(4));
            self::$reserve = str_repeat('R', 524288);
            self::$state = ['schema_version'=>1, 'pid'=>getmypid(), 'role'=>$role,
                'started_at'=>gmdate('c'), 'php'=>PHP_VERSION, 'platform'=>PHP_OS_FAMILY,
                'initial_memory_limit'=>self::$initialLimit, 'memory_limit'=>ini_get('memory_limit'),
                'state'=>'running', 'samples'=>[], 'events'=>[], 'errors'=>[], 'failure'=>null];
            self::$directory = $directory;
            if (!self::$registered) {
                register_shutdown_function([self::class, 'shutdown']);
                self::$registered = true;
            }
            self::sample(true);
        } catch (\Throwable) {
            self::$directory = null;
            self::$reserve = '';
            @fwrite(STDERR, "Diagnostic recording unavailable; check data-directory permissions and free space.\n");
        }
    }

    /** Names and operational numbers only; messages, IDs and payloads are deliberately omitted. */
    public static function event(string $level, string $event, array $context): void
    {
        if (self::$directory === null) { return; }
        if (!preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,95}$/D', $event)) { $event = 'event_name_omitted'; }
        $numbers = [];
        foreach (['exit_code','elapsed_ms','retry_after_seconds','retained_worker_count','market_count',
            'heartbeat_delay_seconds','lease_age_seconds','rows','pages','count'] as $key) {
            $value = $context[$key] ?? null;
            if (is_int($value) || (is_float($value) && is_finite($value))) { $numbers[$key] = $value; }
        }
        $labels = [];
        foreach (['exchange','source_exchange','execution_exchange','stage'] as $key) {
            $value = $context[$key] ?? null;
            if (is_string($value) && preg_match('/^[a-zA-Z][a-zA-Z0-9_]{0,63}$/D', $value)) {
                $labels[$key] = EventRecord::safeText($value, 64);
            }
        }
        $record = ['at'=>gmdate('c'), 'level'=>$level, 'event'=>EventRecord::safeText($event, 96),
            'memory_bytes'=>memory_get_usage(true), 'counters'=>$numbers, 'labels'=>$labels];
        self::$state['events'][] = $record;
        self::$state['events'] = array_slice(self::$state['events'], -48);
        if (in_array($level, ['warning','error','critical'], true)) {
            self::$state['errors'][] = $record;
            self::$state['errors'] = array_slice(self::$state['errors'], -16);
        }
        self::sample();
    }

    public static function sample(bool $force = false): void
    {
        if (self::$directory === null || (!$force && microtime(true) < self::$nextSample)) { return; }
        self::$nextSample = microtime(true) + 30;
        self::$state['samples'][] = ['at'=>gmdate('c'), 'memory_bytes'=>memory_get_usage(true),
            'used_bytes'=>memory_get_usage(false), 'peak_bytes'=>memory_get_peak_usage(true)];
        self::$state['samples'] = array_slice(self::$state['samples'], -60);
        self::$state['memory_limit'] = ini_get('memory_limit');
        $samples=self::$state['samples'];$last=end($samples);$first=$samples[max(0,count($samples)-6)];
        $limit=ini_parse_quantity(ini_get('memory_limit'));$growth=$last['used_bytes']-$first['used_bytes'];
        if(microtime(true)>=self::$nextWarning && (($limit>0 && $last['used_bytes']>=$limit*.8)
            || count($samples)>=6 && $growth>=max(16777216,$limit>0?$limit*.1:67108864))) {
            self::$nextWarning=microtime(true)+300;
            self::$warning=['role'=>self::$state['role'],'used_bytes'=>$last['used_bytes'],'limit_bytes'=>$limit,'growth_bytes'=>$growth,'samples'=>min(6,count($samples))];
            self::$state['memory_warning']=self::$warning;
            @fwrite(STDERR,'Trademinator memory warning: '.json_encode(self::$warning).PHP_EOL);
        }
        self::$state['updated_at'] = gmdate('c');
        self::persist();
    }

    public static function failure(\Throwable $error): void
    {
        if (self::$directory === null) { return; }
        self::$state['state'] = 'failed';
        // No exception messages or arguments: exchange errors can contain signed request bodies.
        $class = $error::class;
        self::$state['failure'] = ['kind'=>'exception', 'class'=>str_contains($class, "\0") ? '[anonymous exception]' : $class,
            'file'=>self::source($error->getFile()), 'line'=>$error->getLine(),
            'trace'=>array_map(static fn(array $frame): array => [
                'file'=>self::source($frame['file'] ?? ''), 'line'=>$frame['line'] ?? null,
            ], array_slice($error->getTrace(), 0, 12))];
        self::sample(true);
    }

    public static function shutdown(): void
    {
        // Release memory before constructing evidence, including after PHP memory exhaustion.
        self::$reserve = '';
        if (self::$directory === null) { return; }
        $last = error_get_last();
        if ($last !== null && in_array($last['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            $oom = preg_match('/Allowed memory size of (\d+) bytes exhausted \(tried to allocate (\d+) bytes\)/',
                $last['message'], $match) === 1;
            self::$state['state'] = 'failed';
            self::$state['failure'] = ['kind'=>$oom ? 'memory_exhausted' : 'fatal',
                'php_error_type'=>$last['type'], 'file'=>self::source($last['file']), 'line'=>$last['line']];
            if ($oom) {
                self::$state['failure']['limit_bytes'] = (int)$match[1];
                self::$state['failure']['allocation_bytes'] = (int)$match[2];
            }
        } elseif (self::$state['state'] !== 'failed') {
            self::$state['state'] = 'stopped';
        }
        self::sample(true);
        self::$directory = null;
    }

    private static function source(string $file): string
    {
        $root = str_replace('\\', '/', dirname(__DIR__)).'/';
        $file = str_replace('\\', '/', $file);
        return str_starts_with($file, $root) ? substr($file, strlen($root)) : '[external source]';
    }

    private static function persist(): void
    {
        try {
            $prefix = self::$state['state'] === 'failed' ? 'failure-' : 'process-';
            $file = self::$directory.'/'.$prefix.self::$id.'.json';
            $new=!is_file($file);
            $temporary = self::$directory.'/.'.self::$id.'.tmp';
            if (is_link($file) || is_link($temporary)) { return; }
            $json = json_encode(self::$state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $handle = @fopen($temporary, 'wb');
            if ($handle === false) { return; }
            try {
                if (PHP_OS_FAMILY !== 'Windows' && !@chmod($temporary, 0600)) { return; }
                if (fwrite($handle, $json) !== strlen($json)) { return; }
            } finally { fclose($handle); }
            if (!@rename($temporary, $file)) { @unlink($temporary); return; }
            if ($prefix === 'failure-') { @unlink(self::$directory.'/process-'.self::$id.'.json'); }
            self::retain($new || $prefix==='failure-');
        } catch (\Throwable) { /* Evidence must never interrupt execution or replace the original failure. */ }
    }

    /** One shared cleanup per five minutes; failures request immediate retention. */
    private static function retain(bool $failure):void
    {
        $path=self::$directory.'/retention.lock';
        if(is_link($path)){return;}
        $h=@fopen($path,'c+');if(!$h){return;}
        try {
            if(!flock($h,LOCK_EX|LOCK_NB)){return;}
            $last=(int)stream_get_contents($h,32);
            if(!$failure && time()-$last<300){return;}
            foreach(['process-','failure-'] as $group) {
                // Retain only the newest 16 candidates in memory, even after a crash storm.
                $keep=[];
                foreach(new \DirectoryIterator(self::$directory) as $f) {
                    if($f->isLink() || !$f->isFile() || !preg_match('/^'.preg_quote($group,'/').'[a-f0-9]{24}\.json$/D',$f->getFilename())){continue;}
                    $keep[$f->getPathname()]=[$f->getMTime(),$f->getFilename()];arsort($keep);
                    if(count($keep)>16){$old=array_key_last($keep);@unlink($old);unset($keep[$old]);}
                }
            }
            rewind($h);ftruncate($h,0);fwrite($h,(string)time());fflush($h);
        } finally {flock($h,LOCK_UN);fclose($h);}
    }

    /** Read-only and offline: usable with a stopped daemon, without exchange or Server access. */
    public static function dataDirectory(?string $configFile, ?string $override): string
    {
        $base = (string)getcwd();
        $values = [];
        if ($configFile !== null) {
            $resolved = realpath($configFile);
            if ($resolved === false || !is_file($resolved)) { throw new \RuntimeException('Configuration file is missing.'); }
            $base = dirname($resolved);
            $bytes = @file_get_contents($resolved, false, null, 0, 1048577);
            if ($bytes === false || strlen($bytes) > 1048576) { throw new \RuntimeException('Configuration is unreadable or exceeds 1 MiB.'); }
            $object = json_decode($bytes);
            if (!$object instanceof \stdClass) { throw new \RuntimeException('Configuration must be a JSON object.'); }
            // Resolve only the directory; full validation needs trading dependencies and is unnecessary here.
            $values = (array)$object;
        }
        $path = $override ?? $values['data_dir'] ?? Paths::defaultDataDir();
        if (!is_string($path)) { throw new \RuntimeException('data_dir must be a local path string.'); }
        return Paths::absolute($path, $base);
    }

    public static function report(string $dataDir): array
    {
        $records = [];
        $skipped = 0;
        $directory = $dataDir.'/diagnostics';
        if (!is_link($directory)) {
            foreach (['failure-', 'process-'] as $prefix) {
                $files = glob($directory.'/'.$prefix.'*.json') ?: [];
                usort($files, static fn(string $a, string $b): int => (@filemtime($b) <=> @filemtime($a)) ?: strcmp($b, $a));
                foreach (array_slice($files, 0, 16) as $file) {
                    if (is_link($file) || !preg_match('/^(failure|process)-[a-f0-9]{24}\.json$/D', basename($file))) { ++$skipped; continue; }
                    $bytes = @file_get_contents($file, false, null, 0, 131073);
                    $record = is_string($bytes) && strlen($bytes) <= 131072 ? json_decode($bytes, true, 16) : null;
                    if (!is_array($record) || ($record['schema_version'] ?? null) !== 1) { ++$skipped; continue; }
                    $records[] = $record;
                }
            }
        }
        $sourceHashes = [];
        foreach (['m1/bootstrap.php','m1/Diagnostics.php','m1/Daemon.php','m4/Runtime.php','m4/Worker.php',
            'vendor/ccxt/ccxt/php/Exchange.php','vendor/ccxt/ccxt/php/async/Exchange.php'] as $relative) {
            $path = dirname(__DIR__).'/'.$relative;
            if (is_file($path)) { $sourceHashes[$relative] = hash_file('sha256', $path); }
        }
        $versions = [];
        $lock = dirname(__DIR__).'/composer.lock';
        if (is_file($lock)) {
            $bytes = @file_get_contents($lock, false, null, 0, 2097152);
            $packages = json_decode($bytes ?: '{}', true)['packages'] ?? [];
            foreach ($packages as $package) {
                if (in_array($package['name'] ?? '', ['ccxt/ccxt','trademinator/profit','trademinator/indicators'], true)) {
                    $versions[$package['name']] = ['version'=>$package['version'] ?? null,
                        'reference'=>$package['source']['reference'] ?? null];
                }
            }
        }
        return ['schema_version'=>1, 'generated_at'=>gmdate('c'), 'php'=>PHP_VERSION,
            'platform'=>PHP_OS_FAMILY, 'collector_memory_limit'=>ini_get('memory_limit'),
            'extensions'=>get_loaded_extensions(), 'dependencies'=>$versions, 'source_hashes'=>$sourceHashes,
            'records'=>$records, 'skipped_records'=>$skipped,
            'scope'=>'Daemon and paper discovery/workers; latest 16 failures and 16 process snapshots. No configuration, raw logs, messages, request/response bodies, balances or credentials.',
            'limitations'=>'No evidence before this patch. SIGKILL, host OOM and power loss cannot run PHP shutdown handlers; a running snapshot may be stale. Sampling is cooperative, normally every 30 seconds.'];
    }
}

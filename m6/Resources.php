<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use Throwable;
use Trademinator\Client\M1\Paths;
use Trademinator\Client\M5\Competition;

/**
 * One sampler per daemon. Workers read the most recent decision rather than
 * probing the machine or launching their own CPU monitors.
 */
final class Resources
{
    private const FILE = '/background-budget.json';
    private const INTERVAL = 10000;
    private static int $next = 0;
    private static float $lag = 0;
    private static array $state = [];
    private static ?array $linux = null;
    private static mixed $probe = null;
    private static mixed $output = null;
    private static int $deadline = 0;

    public static function lag(float $ms): void
    {
        self::$lag = max(self::$lag,$ms);
    }

    public static function status(): array
    {
        return self::$state + ['level'=>'unknown','cpu'=>null,'client_cpu'=>null,'available'=>null];
    }

    /** Pure policy. Times in this method are monotonic milliseconds. */
    public static function decide(array $previous, ?float $cpu, ?float $client, ?float $available,
        float $lag, int $ceiling, int $now): array
    {
        $pressure = match (true) {
            $cpu > 80 => 2, $cpu > 60 => 1, default => 0,
        };
        $last = $previous['pressure'] ?? 0;
        $recover = null;
        if ($pressure < $last) {
            // Missing measurements never count as sustained recovery.
            $recover = $cpu === null ? null : ($previous['recover'] ?? $now);
            if ($recover === null || $now-$recover < 30000) { $pressure = $last; }
            else { $recover = null; }
        }

        $memory = $available === null ? 0 : ($available < 10 ? 2 : ($available < 20 ? 1 : 0));
        $latency = $lag >= 500 ? 2 : ($lag >= 100 ? 1 : 0);
        $severity = max($pressure,$memory,$latency);
        // Account for the daemon's own consumption when estimating headroom.
        // Pressure thresholds always consider total host load.
        $external = max(0,($cpu ?? 60)-($client ?? 0));
        $fraction = $external < 20 ? .75 : ($external < 40 ? .50 : .25);
        $limit = min(max(1,$ceiling), (int)floor((100-$external)*$fraction));
        if ($cpu === null) { $limit = min(5,$limit); }
        if ($severity === 1) { $limit = 1; }
        if ($severity === 2) { $limit = 0; }
        // Increases require stable headroom and ramp up by at most 5 points per sample.
        $prior = $previous['budget'] ?? min(5,$limit);
        $since = $limit > $prior ? ($previous['since'] ?? $now) : null;
        $budget = $since === null ? $limit : min($limit,$prior+($now-$since >= 20000 ? 5 : 0));
        if ($limit>0) { $budget = max(1,$budget); }
        $level = ['normal','reduced','suspended'][$severity];
        $lag_ms = round($lag,1);
        $client_cpu = $client;
        return compact('cpu','client_cpu','available','level','lag_ms','pressure','memory','latency',
            'budget','recover','since','ceiling');
    }

    /** Sample once per interval, even when nobody has the UI open. */
    public static function tick(string $dir, callable $log): void
    {
        $now = (int)(hrtime(true)/1000000);
        if (!self::$probe && $now < self::$next) { return; }
        try {
            if (!self::$probe) { self::$next = $now+self::INTERVAL; }
            $sample = PHP_OS_FAMILY === 'Linux' ? self::linux() : self::probe($now);
            if ($sample === null) { return; }
            [$cpu,$client,$memory] = $sample;
            $old = self::$state;
            $state = self::decide($old,$cpu,$client,$memory,self::$lag,Competition::profile($dir),$now);
            self::$lag = 0;
            self::$state = $state+['at'=>time()];
            $change = [$state['pressure'],$state['level']] !== [$old['pressure']??0,$old['level']??'normal'];
            if ($change) {
                $message = match ($state['level']) {
                    'suspended'=>'Background tasks suspended. Calibration, history retrieval, reports and exports may be delayed.',
                    'reduced'=>'Background tasks reduced. Calibration, history retrieval, reports and exports may be delayed.',
                    default=>'Background processing is recovering automatically.',
                };
                if ($state['pressure'] && $cpu !== null) {
                    $message = 'System CPU '.$cpu.'%. '.$message;
                }
                $log($state['level']==='normal'?'info':'warning','background_'.$state['level'],
                    array_intersect_key($state,array_flip(['cpu','client_cpu','available','lag_ms','budget'])), $message);
            }
            Paths::atomicStatusJson($dir.self::FILE,self::$state);
        } catch (Throwable) {
            // A host probe, a read-only profile, or a log sink must never interrupt the trading loop.
            self::$next = $now+self::INTERVAL;
        }
    }

    private static function shared(string $dir): array
    {
        $file = $dir.self::FILE;
        if (!is_file($file) || is_link($file)) { return []; }
        $sample = json_decode((string)@file_get_contents($file,false,null,0,4096),true);
        if (!is_array($sample) || !is_int($sample['at']??null)) { return []; }
        $age = time()-$sample['at'];
        return $age>=0 && $age<=35 && is_int($sample['budget']??null) ? $sample : [];
    }

    public static function budget(string $dir): int
    {
        $ceiling = Competition::profile($dir);
        return min($ceiling,max(0,self::shared($dir)['budget']??$ceiling));
    }

    /** Critical financial work must never be queued behind optional UI work. */
    public static function allow(string $dir,string $kind): bool
    {
        if (in_array($kind,['execution','reconciliation','monitoring','evaluation'],true)) { return true; }
        $state = self::shared($dir);
        if (!$state) { return true; }
        if ($state['budget']<=0) { return false; }
        return ($state['level']??null)!=='reduced' || !in_array($kind,['maintenance','optimization','consolidation'],true);
    }

    private static function linux(): array
    {
        $memory = (string)@file_get_contents('/proc/meminfo');
        $free = null;
        if (preg_match('/^MemTotal:\s+(\d+)/m',$memory,$total) && (int)$total[1]>0
            && preg_match('/^MemAvailable:\s+(\d+)/m',$memory,$available)) {
            $free = round(100*$available[1]/$total[1],2);
        }
        $line = (string)@file_get_contents('/proc/stat',false,null,0,512);
        if (!preg_match('/^cpu\s+([\d ]+)/',$line,$fields)) { return [null,null,$free]; }
        // guest time is included in user and nice already.
        $counters = array_slice(preg_split('/\s+/',trim($fields[1])),0,8);
        if (count($counters)<4) { return [null,null,$free]; }
        $ticks = array_sum($counters);
        $idle = (int)$counters[3]+(int)($counters[4]??0);
        $own = self::processTicks('self');
        $pids = (string)@file_get_contents('/proc/self/task/'.getmypid().'/children',false,null,0,4096);
        foreach (preg_split('/\s+/',trim($pids),-1,PREG_SPLIT_NO_EMPTY) as $pid) {
            if (preg_match('/^\d+$/D',$pid) && $own!==null) { $own += self::processTicks($pid)??0; }
        }
        $before = self::$linux;
        self::$linux = compact('ticks','idle','own');
        if (!$before || ($elapsed = $ticks-$before['ticks'])<=0) { return [null,null,$free]; }
        $cpu = round(min(100,max(0,100*(1-($idle-$before['idle'])/$elapsed))),2);
        $client = $own===null || $before['own']===null ? null :
            round(min($cpu,max(0,100*($own-$before['own'])/$elapsed)),2);
        return [$cpu,$client,$free];
    }

    private static function processTicks(string $pid): ?int
    {
        $stat = (string)@file_get_contents('/proc/'.$pid.'/stat');
        $end = strrpos($stat,')');
        if ($end === false) { return null; }
        // Process name may contain spaces. Fields 14..17 include reaped children.
        $values = explode(' ',substr($stat,$end+2));
        return count($values)>=15 ? (int)array_sum(array_slice($values,11,4)) : null;
    }

    /** Poll a bounded, read-only OS query without waiting for it on the daemon thread. */
    private static function probe(int $now): ?array
    {
        if (!function_exists('proc_open')) { return [null,null,null]; }
        if (!self::$probe) {
            $pid = getmypid();
            if (PHP_OS_FAMILY==='Darwin') {
                $command = ['/bin/sh','-c',
                    'LC_ALL=C; export LC_ALL; /usr/bin/top -l 2 -s 1 -n 0; /usr/bin/vm_stat; '.
                    '/usr/sbin/sysctl -n hw.memsize hw.logicalcpu; /bin/ps -p '.$pid.' -o %cpu='];
            } elseif (PHP_OS_FAMILY==='Windows') {
                $command = [(getenv('SystemRoot')?:'C:\\Windows').'\\System32\\WindowsPowerShell\\v1.0\\powershell.exe',
                    '-NoProfile','-NonInteractive','-Command',
                    '$ErrorActionPreference="Stop"; $o=Get-CimInstance Win32_OperatingSystem; '.
                    '$c=Get-CimInstance Win32_PerfFormattedData_PerfOS_Processor -Filter "Name=\'_Total\'"; '.
                    '$p=Get-CimInstance Win32_PerfFormattedData_PerfProc_Process -Filter "IDProcess='.$pid.'"; '.
                    'ConvertTo-Json -Compress -InputObject @($c.PercentProcessorTime, '.
                    '($p.PercentProcessorTime/[Environment]::ProcessorCount), (100*$o.FreePhysicalMemory/$o.TotalVisibleMemorySize))'];
            } else { return [null,null,null]; }
            self::$output = tmpfile();
            if (!self::$output) { return [null,null,null]; }
            $null = PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
            self::$probe = @proc_open($command,[['file',$null,'r'],self::$output,['file',$null,'a']],$pipes);
            self::$deadline = $now+8000;
            if (!self::$probe) { fclose(self::$output); return [null,null,null]; }
            return null;
        }
        $status = proc_get_status(self::$probe);
        if ($status['running']) {
            if ($now>self::$deadline) { @proc_terminate(self::$probe); }
            return null;
        }
        proc_close(self::$probe);
        self::$probe = null;
        rewind(self::$output);
        $data = stream_get_contents(self::$output,32768);
        fclose(self::$output);
        if ($status['exitcode']!==0 || !$data) { return [null,null,null]; }
        if (PHP_OS_FAMILY==='Windows') {
            $values = json_decode(trim($data),true);
            if (!is_array($values) || count($values)!==3 || count(array_filter($values,'is_numeric'))!==3) {
                return [null,null,null];
            }
            return array_map(static fn($n)=>round(max(0,min(100,$n)),2),$values);
        }
        $cpu = $client = $available = null;
        if (preg_match_all('/([\d.]+)% idle/',$data,$matches)) { $cpu = round(100-end($matches[1]),2); }
        if (preg_match('/(\d+)\s+(\d+)\s+([\d.]+)\s*$/',$data,$host) && $host[1]>0 && $host[2]>0) {
            $client = round($host[3]/$host[2],2);
            if (preg_match('/page size of (\d+) bytes/',$data,$size)
                && preg_match_all('/Pages (?:free|inactive|speculative):\s+(\d+)/',$data,$pages)) {
                $available = round(min(100,100*array_sum($pages[1])*$size[1]/$host[1]),2);
            }
        }
        return [$cpu,$client,$available];
    }
}

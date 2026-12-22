<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\EventRecord;

/**
 * The daemon only renames the closed file and supervises the worker.
 * The pending file is the recovery point until all levels have been published.
 */
final class LogArchive
{
    public const DAYS = ['debug'=>2, 'info'=>14, 'notice'=>30, 'success'=>30, 'warning'=>90, 'error'=>180, 'critical'=>365];
    private const STEM = 'tm-([0-9]{10})-[a-f0-9]{16}';
    private readonly string $directory;
    private readonly array $days;
    private readonly int $limit;
    private $process = null;
    private ?string $reservation=null;
    private float $next = 0;
    private float $retentionAt=0;
    private bool $pending=false;

    public function __construct(private readonly string $logDir, array $logging = [])
    {
        $this->directory = $logDir.'/archive';
        $this->days = array_intersect_key($logging['retention_days'] ?? [], self::DAYS) + self::DAYS;
        $this->limit = $logging['max_bytes'] ?? 2_147_483_648;
    }

    public function rotate(string $path): void
    {
        if ($path !== $this->logDir.'/client.jsonl' || is_link($this->logDir) || is_link($path) || !is_file($path)
            || is_link($this->directory) || (!is_dir($this->directory) && !mkdir($this->directory, 0700))
            || (PHP_OS_FAMILY !== 'Windows' && !chmod($this->directory, 0700))) {
            throw new RuntimeException('Unsafe log rotation path.');
        }
        clearstatcache(true, $path);
        $modified = filemtime($path);
        if ($modified === false) { throw new RuntimeException('Cannot date the current log.'); }
        $name = sprintf('tm-%010d-%s.pending', min($modified, time()), bin2hex(random_bytes(8)));
        $dest = $this->directory.'/'.$name;
        if (is_link($dest) || file_exists($dest) || !rename($path, $dest)) {
            throw new RuntimeException('Cannot queue log for archival.');
        }
        @chmod($dest, 0600);
        $this->next = 0;$this->pending=true;
    }

    public function poll(): void
    {
        if (is_resource($this->process)) {
            $status=proc_get_status($this->process);if ($status['running']) { return; }
            $code = $status['exitcode'];proc_close($this->process);
            $this->process = null;\Trademinator\Client\M1\WorkerBudget::release($this->reservation);$this->reservation=null;
            if ($code !== 0) { $this->pending=true;$this->next=$code===2?0:hrtime(true)/1e9+60; }
        }
        $now = hrtime(true) / 1e9;
        if ($now < $this->next) { return; }
        $this->next = $now + 60;
        if (!$this->pending && $now<$this->retentionAt) { return; }
        if (is_link($this->logDir) || is_link($this->directory) || !is_dir($this->directory)
            || !function_exists('proc_open') || !function_exists('proc_get_status') || !function_exists('proc_close')) {
            return;
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        // Pass only log settings. Neither the daemon configuration nor its credentials belong here.
        $options = json_encode(['retention_days'=>$this->days, 'max_bytes'=>$this->limit], JSON_THROW_ON_ERROR);
        $this->reservation=\Trademinator\Client\M1\WorkerBudget::reserve(dirname($this->logDir),'log');if($this->reservation===null){return;}
        $command = [PHP_BINARY,'-d','memory_limit='.\Trademinator\Client\M1\WorkerBudget::limit('log'), dirname(__DIR__).'/tools/m6-archive.php', $this->logDir, $options];
        try {
            $this->process = @proc_open($command, [0=>['file',$null,'r'], 1=>['file',$null,'w'], 2=>['file',$null,'w']],
                $pipes, null, self::environment(), ['bypass_shell'=>true]);
        } catch (Throwable) { $this->process = null; }
        if(is_resource($this->process)){$this->pending=false;$this->retentionAt=$now+3600;\Trademinator\Client\M1\WorkerBudget::attach($this->reservation,proc_get_status($this->process)['pid']);}
        else{\Trademinator\Client\M1\WorkerBudget::release($this->reservation);$this->reservation=null;} // The next poll retries the pending file.
    }

    private static function environment(): array
    {
        $env = [];
        foreach (['PATH','SystemRoot','TEMP','TMP','TMPDIR','TRADEMINATOR_MEMORY_LIMIT','TRADEMINATOR_MEMORY_LIMIT_LOG','PHPRC','PHP_INI_SCAN_DIR','LD_LIBRARY_PATH'] as $name) {
            if (getenv($name) !== false) { $env[$name] = getenv($name); }
        }
        return $env;
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            // Kill only the expendable compressor; pending input remains recoverable.
            if (proc_get_status($this->process)['running']) { @proc_terminate($this->process,9); }
            proc_close($this->process);
        }
        $this->process=null;
        \Trademinator\Client\M1\WorkerBudget::release($this->reservation);$this->reservation=null;
    }

    public function __destruct() { $this->close(); }

    /** Worker process only. One writer, including across unclean daemon restarts. */
    public function work(): int
    {
        umask(0077);
        $lock = $this->directory.'/worker.lock';
        if (is_link($this->logDir) || is_link($this->directory) || !is_dir($this->directory) || is_link($lock)) {
            throw new RuntimeException('Unsafe log archive.');
        }
        $handle = fopen($lock, PHP_OS_FAMILY === 'Windows' ? 'c+b' : 'c+be');
        if (!$handle) { throw new RuntimeException('Cannot open archive lock.'); }
        try {
            if (!flock($handle, LOCK_EX | LOCK_NB)) { return 0; }
            $pending = [];
            foreach (scandir($this->directory) ?: [] as $file) {
                if (preg_match('/^'.self::STEM.'\.pending$/D', $file) && $this->regular($file)) {
                    $pending[] = $file;
                }
            }
            $failed = false;
            foreach (array_slice($pending, 0, 16) as $file) {
                try { $this->split($this->directory.'/'.$file); }
                catch (Throwable) { $failed = true; }
            }
            $this->prune();
            return $failed ? 1 : (count($pending) > 16 ? 2 : 0);
        } finally {
            fclose($handle);
        }
    }

    private function regular(string $file): bool
    {
        $path = $this->directory.'/'.$file;
        return !is_link($path) && is_file($path);
    }

    private function split(string $path): void
    {
        $stem = substr($path, 0, -strlen('.pending'));
        $input = fopen($path, 'rb');
        if (!$input) { throw new RuntimeException('Cannot read pending log.'); }
        $files = [];
        $continued = false;
        try {
            // Even a malformed, arbitrarily long record is preserved without loading it all in memory.
            while (($line = fgets($input, 262145)) !== false) {
                $level = $continued ? 'error' : (json_decode($line, true, 16)['level'] ?? 'error');
                $continued = !str_ends_with($line, "\n");
                if (!is_string($level) || !isset(self::DAYS[$level])) { $level = 'error'; }
                if (!isset($files[$level])) { $files[$level] = self::temporary($stem.'.'.$level.'.part'); }
                if (fwrite($files[$level], $line) !== strlen($line)) { throw new RuntimeException('Cannot split log.'); }
            }
            if (!feof($input)) { throw new RuntimeException('Incomplete log read.'); }
            foreach ($files as $level => $output) {
                if (!fflush($output)) { throw new RuntimeException('Cannot flush split log.'); }
                fclose($output);
                $this->publish($stem.'.'.$level);
            }
        } finally {
            fclose($input);
            foreach ($files as $output) { if (is_resource($output)) { fclose($output); } }
        }
        if (PHP_OS_FAMILY !== 'Windows' && function_exists('fsync')) {
            $directory = fopen($this->directory, 'rb');
            if (!$directory) { throw new RuntimeException('Cannot open log archive directory.'); }
            try {
                if (!fsync($directory)) { throw new RuntimeException('Cannot sync log archive directory.'); }
            } finally { fclose($directory); }
        }
        if (!unlink($path)) { throw new RuntimeException('Cannot retire pending log.'); }
    }

    /** Reclaim only staging files for this exact pending rotation. */
    private static function temporary(string $path)
    {
        if (is_link($path) || (is_file($path) && !unlink($path)) || !($stream = fopen($path, 'x+b'))) {
            throw new RuntimeException('Cannot create private archive staging file.');
        }
        return $stream;
    }

    private function publish(string $stem): void
    {
        $source = $stem.'.part';
        $raw = $stem.'.jsonl';
        $xz = $raw.'.xz';
        $temp = $stem.'.xz.part';
        if (is_link($raw) || is_link($xz)) { throw new RuntimeException('Unsafe archive destination.'); }
        // A crash after rename but before retiring the pending file must not duplicate output.
        if (is_file($xz) || is_file($raw)) { unlink($source); return; }
        $compressed = false;
        $out = self::temporary($temp);
        try {
            if (function_exists('proc_open') && function_exists('proc_close')) {
                $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
                $process = @proc_open(['xz', '--format=xz', '--threads=1', '-1', '--stdout'],
                    [0=>['file',$source,'r'], 1=>$out, 2=>['file',$null,'w']], $pipes, null,
                    self::environment(), ['bypass_shell'=>true]);
                $compressed = is_resource($process) && proc_close($process) === 0 && fstat($out)['size'] > 0;
            }
        } catch (Throwable) { $compressed = false; }
        finally { fclose($out); }
        // xz is optional. Keep the exact original JSONL under the same retention policy if absent.
        if (function_exists('fsync')) {
            $handle = fopen($compressed ? $temp : $source, 'r+b');
            if (!$handle) { throw new RuntimeException('Cannot open completed log.'); }
            try {
                if (!fsync($handle)) { throw new RuntimeException('Cannot sync completed log.'); }
            } finally { fclose($handle); }
        }
        if ($compressed) {
            if (!rename($temp, $xz)) { throw new RuntimeException('Cannot publish compressed log.'); }
            unlink($source);
        } else {
            unlink($temp);
            if (!rename($source, $raw)) { throw new RuntimeException('Cannot publish log.'); }
        }
    }

    private function prune(): void
    {
        $active = $this->logDir.'/client.jsonl';
        clearstatcache();
        $bytes = !is_link($active) && is_file($active) ? (int) @filesize($active) : 0;
        $candidates = [];
        $now = time();
        foreach (scandir($this->directory) ?: [] as $name) {
            if (!preg_match('/^'.self::STEM.'\.(pending|([a-z]+)\.jsonl(?:\.xz)?)$/D', $name, $match)
                || !$this->regular($name)) { continue; }
            $path = $this->directory.'/'.$name;
            $size = filesize($path);
            if ($match[2] === 'pending') { $bytes += $size; continue; }
            $level = $match[3];
            if (!isset($this->days[$level])) { continue; }
            $date = (int) $match[1];
            if ($date + $this->days[$level] * 86400 <= $now && @unlink($path)) { continue; }
            $bytes += $size;
            $candidates[] = [EventRecord::LEVELS[$level], $date, $name, $size];
        }
        // Remove lower priorities first, oldest first within each severity. Never remove an active or pending log.
        sort($candidates);
        foreach ($candidates as [, , $name, $size]) {
            if ($bytes <= $this->limit) { break; }
            if ($this->regular($name) && @unlink($this->directory.'/'.$name)) { $bytes -= $size; }
        }
    }
}

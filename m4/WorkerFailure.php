<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use Trademinator\Client\M1\Paths;

/** Publish bounded, payload-free fatal evidence before the supervisor removes the worker directory. */
final class WorkerFailure
{
    private bool $active = true;
    private string $reserve;
    private array $status;

    public function __construct(private readonly string $file, array &$status)
    {
        $this->status =& $status;
        $this->reserve = str_repeat('R', 1048576);
        register_shutdown_function(function (): void {
            if (!$this->active) { return; }
            $this->reserve = '';
            $error = error_get_last();
            if ($error === null || !in_array($error['type'], [E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR], true)) { return; }
            $oom = preg_match('/Allowed memory size of (\d+) bytes exhausted \(tried to allocate (\d+) bytes\)/', $error['message'], $m) === 1;
            $root = str_replace('\\', '/', dirname(__DIR__)).'/';
            $source = str_replace('\\', '/', $error['file']);
            $source = str_starts_with($source, $root) ? substr($source, strlen($root)) : '[external source]';
            $failure = ['kind'=>$oom ? 'memory_exhausted' : 'fatal', 'file'=>$source, 'line'=>$error['line']];
            $message = 'Paper worker stopped after a fatal PHP error at '.$source.':'.$error['line'].'. Inspect the worker diagnostics.';
            if ($oom) {
                $failure += ['limit_bytes'=>(int)$m[1], 'allocation_bytes'=>(int)$m[2]];
                $message = 'Paper worker exhausted its PHP memory limit ('.$m[1].' bytes) at '.$source.':'.$error['line'].'. Inspect the worker diagnostics; restarting alone may repeat the failure.';
            }
            try {
                Paths::atomicStatusJson($this->file, ['state'=>'failed', 'run_id'=>$this->status['run_id'] ?? 'automatic',
                    'updated_at_ms'=>(int)floor(microtime(true)*1000), 'error'=>$message, 'failure'=>$failure]);
            } catch (\Throwable) { /* Preserve the original exit and the independent diagnostics. */ }
        });
    }

    public function finish(): void
    {
        $this->active = false;
        $this->reserve = '';
        unset($this->status);
    }
}

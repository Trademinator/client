<?php
declare(strict_types=1);

// Inject publication at an exact read boundary, without timing-dependent child processes
// or production test hooks. All file reads, stat checks and renames remain real.
namespace Trademinator\Client\M2 {
    function stream_get_contents($handle, int $length): string|false
    {
        $raw = \stream_get_contents($handle, $length);
        \ReadRace::$handles[] = $handle;
        ++\ReadRace::$reads;
        if (\ReadRace::$afterRead !== null) { (\ReadRace::$afterRead)(); }
        return $raw;
    }
    function usleep(int $microseconds): void
    {
        \ReadRace::$delays[] = $microseconds;
        // The previous read must be closed before waiting (also needed on Windows).
        foreach (\ReadRace::$handles as $handle) {
            if (is_resource($handle)) { throw new \LogicException('Retry leaked a descriptor.'); }
        }
        \usleep($microseconds);
    }
}
namespace {
    if (PHP_OS_FAMILY === 'Windows') {
        echo "SKIP atomic replacement of open files requires POSIX file sharing.\n";
        exit(0);
    }
    require dirname(__DIR__).'/m1/bootstrap.php';
    use Trademinator\Client\M1\Paths;
    use Trademinator\Client\M2\CommercialState as State;

    final class ReadRace {
        public static ?Closure $afterRead = null;
        public static int $reads = 0;
        public static array $handles = [], $delays = [];
        public static function reset(string $file): void {
            State::invalidate($file);
            self::$afterRead = null; self::$reads = 0; self::$handles = self::$delays = [];
        }
    }
    function check(bool $ok, string $label): void {
        if (!$ok) { throw new RuntimeException($label); }
        echo "PASS $label\n";
    }
    function rejects(callable $fn, string $message, string $label): void {
        try { $fn(); } catch (Throwable $e) {
            check(str_contains($e->getMessage(), $message), $label); return;
        }
        throw new RuntimeException($label);
    }
    function publish(string $file, array $value): void {
        // Simulate another process: do not invalidate this process's cache.
        file_put_contents($file.'.next', json_encode($value, JSON_THROW_ON_ERROR));
        rename($file.'.next', $file);
    }
    $root = sys_get_temp_dir().'/tm-state-retry-'.bin2hex(random_bytes(6));
    mkdir($root, 0700);
    $file = $root.'/snapshot.json';
    $now = time();
    $allowed = ['protocol_version'=>1, 'checked_at'=>gmdate('c', $now), 'live_disclosures_current'=>true,
        'markets'=>[['id'=>'market', 'exchange'=>'ndax', 'symbol'=>'A/CAD', 'state'=>'active',
            'owned_by_this_instance'=>true, 'paid'=>true, 'paid_until'=>gmdate('c', $now+300),
            'renewal_enabled'=>true, 'permissions'=>['live_trading'=>true, 'paper_trading'=>true, 'intelligence'=>true]]]];
    $denied = $allowed;
    $denied['markets'][0]['permissions'] = ['live_trading'=>false, 'paper_trading'=>false, 'intelligence'=>false];
    try {
        check(State::read($file) === [], 'Initially absent state retains existing behavior');
        Paths::atomicJson($file, $allowed);
        State::read($file); // Prime an older allowed cache entry.
        publish($file, $allowed);
        ReadRace::$afterRead = static function () use ($file, $denied): void {
            if (ReadRace::$reads === 2) { publish($file, $denied); }
        };
        $value = State::read($file);
        check($value === $denied && ReadRace::$reads === 3 && ReadRace::$delays === [1000], 'Atomic replacement retries and returns latest denied state');
        foreach (['live_trading', 'paper_trading', 'intelligence'] as $permission) {
            check(!State::permits($value, 'ndax', 'A/CAD', $permission, $now), 'Retry preserves '.$permission.' denial');
        }
        $reads = ReadRace::$reads;
        State::read($file);
        check(ReadRace::$reads === $reads, 'Successful retry retains unchanged-state cache');
        ReadRace::reset($file);
        publish($file, $allowed);
        ReadRace::$afterRead = static function () use ($file, $denied): void {
            if (ReadRace::$reads < 5) { publish($file, $denied); }
        };
        check(State::read($file) === $denied && ReadRace::$reads === 5, 'State can settle on final permitted attempt');
        check(ReadRace::$delays === [1000,2000,4000,8000], 'Backoff is bounded to 15 ms total');
        ReadRace::reset($file);
        ReadRace::$afterRead = static fn() => publish($file, $allowed);
        rejects(fn()=>State::read($file), 'after 5 attempts', 'Continuous replacement fails closed after five reads');
        check(ReadRace::$reads === 5 && ReadRace::$delays === [1000,2000,4000,8000], 'No sixth read or extra sleep on exhaustion');
        check(!array_filter(ReadRace::$handles, 'is_resource'), 'Exhaustion closes every read descriptor');
        $cache = (new ReflectionClass(State::class))->getProperty('cache')->getValue();
        check(!isset($cache[$file]), 'Exhaustion never caches raced authority');
        ReadRace::reset($file);
        ReadRace::$afterRead = static fn() => unlink($file);
        rejects(fn()=>State::read($file), 'after 5 attempts', 'Disappearance during read cannot become empty emergency state');
        check(ReadRace::$reads === 1 && count(ReadRace::$delays) === 4, 'Disappearance uses the same finite retry budget');
        foreach (['broken', 'null', str_repeat('x',4194305)] as $raw) {
            ReadRace::reset($file); file_put_contents($file, $raw);
            rejects(fn()=>State::read($file), $raw === 'broken' ? 'Syntax error' : ($raw === 'null' ? 'Invalid commercial state' : 'exceeds limit'), 'Invalid or oversized state is rejected without retry');
            check(ReadRace::$reads === 1 && ReadRace::$delays === [], 'Validation failure is not treated as contention');
        }
        ReadRace::reset($file); publish($file, $allowed);
        ReadRace::$afterRead = static function () use ($file): void {
            if (ReadRace::$reads === 1) {
                file_put_contents($file.'.next', 'broken'); rename($file.'.next', $file);
            }
        };
        rejects(fn()=>State::read($file), 'Syntax error', 'Malformed replacement is rejected on retry');
        check(ReadRace::$reads === 2, 'Retry does not swallow malformed JSON');
        if (PHP_OS_FAMILY !== 'Windows') {
            ReadRace::reset($file); publish($file, $allowed);
            file_put_contents($root.'/target', '{}');
            ReadRace::$afterRead = static function () use ($file, $root): void {
                unlink($file); symlink($root.'/target', $file);
            };
            rejects(fn()=>State::read($file), 'Unsafe commercial file', 'Symlink introduced during read is rejected immediately');
            check(ReadRace::$reads === 1 && ReadRace::$delays === [], 'Unsafe file is never retried');
            unlink($file);
        }
        ReadRace::reset($file); publish($file, $allowed);
        $value = State::read($file);
        check(State::permits($value, 'ndax', 'A/CAD', 'live_trading', $now), 'Valid unchanged authority still works');
        check(!State::permits($value, 'ndax', 'A/CAD', 'live_trading', $now+120), 'Cached snapshot still expires at 120 seconds');
        $value['markets'][0]['paid_until'] = gmdate('c', $now);
        check(!State::permits($value, 'ndax', 'A/CAD', 'live_trading', $now), 'Paid-time expiry remains enforced');
        $value = $allowed; $value['live_disclosures_current'] = false;
        check(!State::permits($value, 'ndax', 'A/CAD', 'live_trading', $now), 'Live disclosure requirement remains enforced');
        $value = $allowed; $value['markets'][0]['owned_by_this_instance'] = false;
        check(!State::permits($value, 'ndax', 'A/CAD', 'live_trading', $now), 'Instance ownership remains enforced');
    } finally {
        ReadRace::reset($file);
        foreach (glob($root.'/*') ?: [] as $path) { unlink($path); }
        rmdir($root);
    }
}

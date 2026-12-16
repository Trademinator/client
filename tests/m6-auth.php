<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\Backup;
use Trademinator\Client\M6\Auth;
use Trademinator\Client\M6\Totp;

$checks = 0;
function authCheck(bool $result, string $name): void
{
    global $checks;
    if (!$result) { throw new RuntimeException('FAIL '.$name); }
    ++$checks;
    echo 'PASS '.$name.PHP_EOL;
}
function authDeny(Closure $action, string $expected): void
{
    try { $action(); }
    catch (RuntimeException $e) {
        if ($e->getMessage() !== $expected) { throw $e; }
        authCheck(true, 'denied with '.$expected);
        return;
    }
    throw new RuntimeException('Expected '.$expected);
}

$root = sys_get_temp_dir().'/tm-m6-auth-'.bin2hex(random_bytes(12));
$now = 100000;
$clock = static function () use (&$now): int { return $now; };
$pw = bin2hex(random_bytes(20));
try {
    $auth = new Auth($root, $clock);
    authCheck(!$auth->configured(), 'no default access');
    authDeny(fn() => $auth->login('a', $pw), 'authentication_unavailable');
    authDeny(fn() => $auth->session('a'), 'authentication_required');
    authDeny(fn() => $auth->provision('short', false), 'Use a password of 12 to 1024 UTF-8 bytes on one line.');
    $auth->provision($pw, false);
    authDeny(fn() => $auth->provision($pw, false), 'Already configured. Use --replace to reset access.');
    authCheck($auth->configured() && !$auth->totpEnabled(), 'password-only setup');
    if (PHP_OS_FAMILY !== 'Windows') {
        authCheck((fileperms($root.'/auth.sqlite') & 0777) === 0600, 'private credentials file');
    }
    for ($i = 0; $i < 5; ++$i) { authDeny(fn() => $auth->login('bad-'.$i, 'incorrect'), 'authentication_failed'); }
    authDeny(fn() => $auth->login('fresh', $pw), 'rate_limited');
    $now += 60;
    $a = $auth->login('a', $pw);
    $b = $auth->login('b', $pw, '', true);
    $list = $auth->sessions('a');
    authCheck(count($list) === 2 && $a['id'] !== $b['id'] && array_sum(array_column($list, 'current')) === 1, 'independent sessions');
    authCheck(!str_contains(json_encode($list), $b['token']) && !isset($auth->session('b')['token']), 'no token disclosure');
    $bytes = file_get_contents($root.'/auth.sqlite');
    authCheck(str_contains($bytes, '$argon2id$') && !str_contains($bytes, $pw) && !str_contains($bytes, $a['token']), 'hash and token digest at rest');
    authDeny(fn() => $auth->resume('other', $a['id']), 'authentication_required');
    authDeny(fn() => $auth->authorize('a', 'unregistered', []), 'forbidden');
    authDeny(fn() => $auth->authorize('a', 'confirm', ['confirm'=>1]), 'confirmation_required');
    $auth->authorize('a', 'confirm', ['confirm'=>true]);
    $now += 1799;
    $auth->authorize('a', 'read', []);
    ++$now;
    authCheck(!$auth->session('a')['admin_active'], 'monitoring cannot reset inactivity');
    $auth->authorize('a', 'read', []);
    authDeny(fn() => $auth->authorize('a', 'confirm', ['confirm'=>true]), 'reauthentication_required');
    $auth->reauthenticate('a', $pw);
    $auth->authorize('a', 'critical', ['confirm'=>true]);
    authDeny(fn() => $auth->authorize('a', 'reauth', []), 'reauthentication_required');
    $auth->reauthenticate('a', $pw);
    $now += 60;
    authDeny(fn() => $auth->authorize('a', 'reauth', []), 'reauthentication_required');
    $auth->disconnect('a');
    authDeny(fn() => $auth->session('a'), 'authentication_required');
    $restart = new Auth($root, $clock);
    authCheck($restart->resume('c', $a['token'])['id'] === $a['id'], 'reconnect across daemon restart');
    authCheck($restart->resume('d', $b['token'])['remember'], 'remembered login');
    $restart->reauthenticate('c', $pw);
    $restart->authorize('c', 'reauth', []);
    $restart->revoke('c', $b['id']);
    authDeny(fn() => $auth->session('b'), 'authentication_required');
    authDeny(fn() => $restart->resume('e', $b['token']), 'authentication_required');
    $restart->logout('c');
    authDeny(fn() => $auth->resume('a', $a['token']), 'authentication_required');
    $token = $auth->login('e', $pw, '', true)['token'];
    $auth->disconnect('e');
    $now += 30 * 86400 - 1;
    authCheck(!$auth->resume('e', $token)['admin_active'], 'remembering never bypasses reauthentication');
    ++$now;
    authDeny(fn() => $auth->resume('f', $token), 'authentication_required');
    $token = $auth->login('g', $pw)['token'];
    $auth->disconnect('g');
    $now += 86400;
    authDeny(fn() => $auth->resume('g', $token), 'authentication_required');
    $token = $auth->login('h', $pw)['token'];
    $restart->provision(bin2hex(random_bytes(20)), true);
    authDeny(fn() => $auth->session('h'), 'authentication_required');
    authDeny(fn() => $auth->resume('h', $token), 'authentication_required');
    authDeny(fn() => $auth->login('h', $pw), 'authentication_failed');

    // RFC 6238 appendix B SHA-1 vectors reduced to six digits.
    $seed = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
    foreach ([[59, '287082'], [1111111109, '081804'], [1234567890, '005924']] as [$at, $code]) {
        authCheck(Totp::match($seed, $code, $at, -1) === intdiv($at, 30), 'RFC 6238 at '.$at);
    }
    authCheck(Totp::match($seed, '287082', 59, 1) === null, 'previous step refused');
    authCheck(Totp::match($seed, '287082', 90, -1) === null, 'skew bounded');
    if (extension_loaded('sodium')) {
        $now = 59;
        $restart->provision($pw, true, $seed, '287082');
        authCheck($auth->totpEnabled() && !str_contains(file_get_contents($root.'/auth.sqlite'), $seed), 'encrypted TOTP seed');
        authDeny(fn() => $auth->login('j', $pw, '287082'), 'authentication_failed');
        ++$now;
        authDeny(fn() => $auth->login('j', $pw), 'authentication_failed');
        $auth->login('j', $pw, '359152');
        authDeny(fn() => $restart->login('k', $pw, '359152'), 'authentication_failed');
        $auth->reauthenticate('j', $pw);
        authDeny(fn() => $auth->authorize('j', 'critical', ['confirm'=>true]), 'reauthentication_required');
        $now += 30;
        $auth->reauthenticate('j', $pw, '969429');
        $auth->authorize('j', 'critical', ['confirm'=>true]);
        authCheck(true, 'critical requires fresh second factor');
    }
    echo 'M6 authentication passed '.$checks." checks.\n";
} finally {
    unset($auth, $restart);
    Backup::removeTree($root);
}

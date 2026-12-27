<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup, Config, Paths};
use Trademinator\Client\M6\{Auth, Foundation, Registry, Settings};

function refreshCheck(bool $ok, string $description): void
{
    if (!$ok) { throw new RuntimeException('FAIL '.$description); }
    echo 'PASS '.$description.PHP_EOL;
}

$root = sys_get_temp_dir().'/tm-m6-refresh-'.bin2hex(random_bytes(12));
$old = [];
foreach (['XDG_DATA_HOME','LOCALAPPDATA','HOME'] as $key) {
    $old[$key] = getenv($key);
    putenv($key.'='.$root);
}
$web = null;
try {
    $config = new Config(['data_dir'=>$root.'/fixture']);
    (new Paths($config))->ensure();
    $password = bin2hex(random_bytes(18));
    (new Auth(Settings::directory($config->dataDir)))->provision($password, false);
    $requests = 0;
    $intelligenceRequests = [];
    $fail = true;
    $web = new Foundation($config, static fn(): array => ['mode'=>'paper_trading'],
        static function () use (&$requests, &$fail): void {
            if ($fail) { throw new RuntimeException('Private worker details'); }
            ++$requests;
        }, commercialCommand: static function (string $command, array $args) use (&$intelligenceRequests): array {
            $intelligenceRequests[] = [$command, $args];
            return ['requested'=>true, 'coalesced'=>false];
        });
    $web->start();
    $call = static fn(string $id, string $command, array $args = []): array => $web->request(
        $id, ['v'=>1, 'id'=>$command, 'command'=>$command, 'args'=>$args]
    );

    refreshCheck($call('a', 'hello')['data']['market_refresh'] === true, 'web client can detect refresh support');
    refreshCheck(Registry::describe()['market.refresh']['interfaces'] === ['web'], 'manual refresh is web only');
    refreshCheck($call('a', 'market.refresh')['error'] === 'authentication_required', 'guest cannot request a check');
    foreach (['a','b'] as $id) {
        refreshCheck($call($id, 'auth.login', ['password'=>$password])['ok'], 'authenticated '.$id);
    }
    foreach (['status','activity.history','activity.subscribe','auth.sessions','instances.list'] as $command) {
        refreshCheck($call('a', $command)['ok'] && $requests === 0, $command.' does not schedule checks');
    }
    refreshCheck($call('a', 'market.refresh', ['market'=>'XYZ/CAD'])['error'] === 'invalid_arguments',
        'request cannot specify additional trading scope');
    refreshCheck($call('a', 'market.refresh')['error'] === 'request_failed', 'private dispatch failure is redacted');
    $fail = false;
    refreshCheck($call('a', 'market.refresh')['data'] === ['requested'=>true, 'coalesced'=>false]
        && $requests === 1, 'successful manual check after failure');
    refreshCheck($call('b', 'market.refresh')['data']['coalesced'] && $requests === 1,
        'simultaneous requests across tabs coalesce');
    refreshCheck($call('guest', 'intelligence.refresh', ['market'=>'00000000-0000-0000-0000-000000000001'])['error']==='authentication_required', 'guest cannot pull intelligence');
    refreshCheck($call('a','intelligence.refresh',['market'=>'invalid'])['error']==='invalid_arguments' && $intelligenceRequests===[], 'invalid intelligence scope is rejected before dispatch');
    refreshCheck($call('a','intelligence.refresh',['market'=>'00000000-0000-0000-0000-000000000001','confirm'=>true])['error']==='invalid_arguments', 'intelligence refresh rejects execution arguments');
    refreshCheck($call('a','intelligence.refresh',['market'=>'00000000-0000-0000-0000-000000000001'])['ok'] && $intelligenceRequests===[['intelligence-refresh',['market'=>'00000000-0000-0000-0000-000000000001']]] && $requests===1, 'authenticated intelligence request uses the read-only runtime route, not the evaluation callback');
    refreshCheck($call('a', 'auth.logout')['ok'] && $call('a', 'market.refresh')['error'] === 'authentication_required',
        'authentication required even for coalesced requests');
} finally {
    $web?->close();
    unset($call, $web);
    foreach ($old as $key => $value) { putenv($value === false ? $key : $key.'='.$value); }
    // The WebSocket callbacks can retain Foundation and its auth.sqlite handle in a cycle.
    gc_collect_cycles();
    Backup::removeTree($root);
}

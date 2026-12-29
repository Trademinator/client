<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup, Config, EventRecord, Paths};
use Trademinator\Client\M6\{Auth, Foundation, Registry, Settings};

$checks = 0;
function protocolCheck(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$label); }
    ++$checks;
    echo 'PASS '.$label.PHP_EOL;
}

function protocolError(array $reply, string $code, string|int|null $id): void
{
    protocolCheck($reply === ['v'=>1, 'id'=>$id, 'ok'=>false, 'error'=>$code], 'bounded error '.$code);
}

function protocolData(array $reply, string|int $id): array
{
    if (($reply['ok'] ?? false) !== true || $reply['v'] !== 1 || $reply['id'] !== $id || !is_array($reply['data'])) {
        throw new RuntimeException('Unexpected response to '.$id);
    }
    return $reply['data'];
}

// Use an isolated per-user discovery registry even on macOS and Windows.
$root = sys_get_temp_dir().'/tm-m6-protocol-'.bin2hex(random_bytes(12));
$old = [];
foreach (['XDG_DATA_HOME','LOCALAPPDATA','HOME'] as $key) {
    $old[$key] = getenv($key);
    putenv($key.'='.$root);
}
$secret = bin2hex(random_bytes(16));
$password = bin2hex(random_bytes(16));
$providerFailure = false;
$reads = 0;
$commercialCalls = [];
$web = null;
try {
    $config = new Config([
        'data_dir'=>$root.'/fixture', 'web_ui'=>['name'=>'Foundation fixture'],
        'logging'=>['web_level'=>'info'],
        'command_aliases'=>[
            'health'=>['command'=>'status'],
            'warnings'=>['command'=>'activity.history', 'args'=>['severity'=>'warning', 'market'=>'$pair']],
        ],
    ]);
    $paths = new Paths($config);
    $paths->ensure();
    $web = new Foundation($config, static function () use (&$reads, &$providerFailure, $secret): array {
        ++$reads;
        if ($providerFailure) { throw new RuntimeException('Confidential provider failure '.$secret); }
        return ['state'=>'running', 'mode'=>'local_core', 'trading_enabled'=>false, 'ticks'=>1,
            'exchange'=>['secret'=>$secret], 'token'=>$secret, 'data_dir'=>$secret, 'last_error'=>$secret];
    }, commercialCommand: static function (string $command, array $args) use (&$commercialCalls): array {
        $commercialCalls[] = [$command, $args];
        return $command === 'credits' ? ['balance'=>12] : ['status'=>'queued'];
    });
    $web->start();
    $call = static fn(string $socket, string $command, array $args = []): array => $web->request(
        $socket, ['v'=>1, 'id'=>$command, 'command'=>$command, 'args'=>$args]
    );

    $hello = protocolData($call('guest', 'hello'), 'hello');
    protocolCheck(!$hello['configured'] && $hello['instance']['name'] === 'Foundation fixture'
        && $hello['locale'] === 'en' && !empty($hello['messages']), 'public handshake before local setup');
    protocolCheck(!str_contains(json_encode($hello, JSON_UNESCAPED_SLASHES), $root), 'handshake keeps local paths private');
    protocolError($call('guest', 'auth.login', ['password'=>$password]), 'authentication_unavailable', 'auth.login');
    protocolError($web->request('guest', ['v'=>1,'command'=>'hello']), 'invalid_request', null);
    protocolError($web->request('guest', ['v'=>1,'command'=>'hello','id'=>"request\n"]), 'invalid_request', null);
    protocolError($web->request('guest', ['v'=>2,'command'=>'hello','id'=>3]), 'invalid_request', 3);
    protocolError($web->request('guest', ['v'=>1,'command'=>'hello','id'=>4,'extra'=>$secret]), 'invalid_request', 4);
    protocolError($web->request('guest', ['v'=>1,'command'=>'hello','id'=>5,'args'=>'bad']), 'invalid_request', 5);
    protocolError($call('guest', 'auth.login', ['remember'=>'true']), 'invalid_arguments', 'auth.login');
    protocolError($call('guest', 'auth.login', ['password'=>str_repeat('p', 1025)]), 'invalid_arguments', 'auth.login');
    protocolError($call('guest', 'health'), 'authentication_required', 'health');
    foreach (Registry::describe() as $command => $entry) {
        if ($entry['permission'] === 'public') { continue; }
        protocolError($call('unauthenticated-'.$command, $command), 'authentication_required', $command);
    }
    protocolCheck($reads === 0, 'unauthenticated requests do not touch daemon status');

    foreach (['auth.login','auth.resume','activity.subscribe','auth.revoke'] as $command) {
        $refused = false;
        try { $web->read($command, []); }
        catch (RuntimeException $e) { $refused = $e->getMessage() === 'unknown_command'; }
        protocolCheck($refused, 'local dispatcher rejects browser-only '.$command);
    }
    foreach ([['shadow'=>['command'=>'auth.revoke']], ['status'=>['command'=>'commands']],
              ['alias'=>['command'=>'stop']], ['alias'=>['command'=>'status','args'=>['bad'=>1]]]] as $aliases) {
        $refused = false;
        try { Registry::aliases($aliases); }
        catch (InvalidArgumentException) { $refused = true; }
        protocolCheck($refused, 'invalid alias rejected before activation');
    }

    $setup = new Auth(Settings::directory($config->dataDir));
    $setup->provision($password, false);
    protocolError($call('login', 'auth.login', ['password'=>$secret]), 'authentication_failed', 'auth.login');
    $a = protocolData($call('a', 'auth.login', ['password'=>$password]), 'auth.login');
    $b = protocolData($call('b', 'auth.login', ['password'=>$password, 'remember'=>true]), 'auth.login');
    protocolCheck($a['authenticated'] && $b['remember'] && $a['token'] !== $b['token'], 'distinct concurrent browser sessions');
    $commands = protocolData($call('a', 'commands'), 'commands');
    protocolCheck($commands === $web->read('commands', []) && $commands['commands']['auth.revoke']['confirmation'] === 'reauth',
        'browser and local clients share command descriptions');
    foreach (['stop','reload','market-activate','exchange-adjust','auth.setup','order.submit'] as $command) {
        protocolError($call('a', $command), 'unknown_command', $command);
    }
    $status = protocolData($call('a', 'health'), 'health');
    protocolCheck($status['state'] === 'running' && $status['trading_enabled'] === false
        && $status['admin_active'] && !str_contains(json_encode($status), $secret), 'status projects only safe fields');
    $providerFailure = true;
    protocolError($call('a', 'status'), 'request_failed', 'status');
    $providerFailure = false;
    $local = $web->read('health', []);
    protocolCheck(!str_contains(json_encode($local), $secret) && !isset($local['admin_active']), 'local read has no browser privileges');

    $record = EventRecord::create('warning', 'account_review', ['exchange'=>'bitso','symbol'=>'XRP/USD'], 'fixture');
    // Simulate older log rows written before the current redaction policy.
    $record['context']['nested'] = ['password'=>$password, 'api_key'=>$secret, 'token'=>$a['token'], 'totp'=>$secret];
    $record['private'] = $secret;
    $debug = EventRecord::create('debug', 'debug_only', [], 'fixture');
    file_put_contents($paths->logDir.'/client.jsonl', json_encode($record)."\n".json_encode($debug)."\n");
    protocolError($call('b', 'warnings'), 'invalid_arguments', 'warnings');
    protocolError($call('b', 'activity.history', ['limit'=>0]), 'invalid_arguments', 'activity.history');
    protocolError($call('b', 'activity.subscribe', ['severity'=>'bogus']), 'invalid_arguments', 'activity.subscribe');
    $history = protocolData($call('b', 'warnings', ['pair'=>'XRP/USD']), 'warnings');
    $subscribed = protocolData($call('b', 'activity.subscribe', ['severity'=>'warning','market'=>'XRP/USD']), 'activity.subscribe');
    protocolCheck(count($history['events']) === 1 && $history === $subscribed
        && $history['events'][0]['event'] === 'account_review', 'filters and severity policy agree on history and initial subscription');
    $events = json_encode($history);
    protocolCheck(!str_contains($events, $password) && !str_contains($events, $a['token'])
        && !str_contains($events, $secret), 'legacy activity redacted before browser delivery');

    $sessions = protocolData($call('a', 'auth.sessions'), 'auth.sessions');
    protocolCheck(count($sessions['sessions']) === 2 && !str_contains(json_encode($sessions), $b['token']),
        'session management never exposes another login token');
    $target = ['id'=>$b['id'], 'confirm'=>true];
    protocolError($call('a', 'auth.revoke', $target), 'reauthentication_required', 'auth.revoke');
    protocolData($call('a', 'auth.reauthenticate', ['password'=>$password]), 'auth.reauthenticate');
    protocolError($call('a', 'auth.revoke', ['id'=>$b['id']]), 'confirmation_required', 'auth.revoke');
    protocolData($call('a', 'auth.reauthenticate', ['password'=>$password]), 'auth.reauthenticate');
    $revoked = protocolData($call('a', 'auth.revoke', $target), 'auth.revoke');
    protocolCheck($revoked['revoked'] === true, 'explicit remote session revocation');
    $web->publish($record);
    protocolError($call('b', 'status'), 'authentication_required', 'status');
    protocolError($call('b', 'auth.resume', ['token'=>$b['token']]), 'authentication_required', 'auth.resume');
    $web->disconnect('a');
    protocolError($call('a', 'status'), 'authentication_required', 'status');
    $resumed = protocolData($call('c', 'auth.resume', ['token'=>$a['token']]), 'auth.resume');
    protocolCheck($resumed['id'] === $a['id'] && !isset($resumed['token']), 'reconnect reuses session without echoing bearer');
    $logout = protocolData($call('c', 'auth.logout'), 'auth.logout');
    protocolCheck(!$logout['authenticated'], 'logout ends authenticated access');
    protocolError($call('c', 'activity.history'), 'authentication_required', 'activity.history');
    protocolError($call('d', 'auth.resume', ['token'=>$a['token']]), 'authentication_required', 'auth.resume');
    protocolCheck($reads === 3, 'only authenticated reads and local status reached the provider');
    protocolData($call('commercial', 'auth.login', ['password'=>$password]), 'auth.login');
    protocolCheck(protocolData($call('commercial', 'credits'), 'credits')['balance'] === 12, 'Authenticated browser can read credits without reauthentication');
    $fallback = ['market'=>'11111111-1111-4111-8111-111111111111'];
    protocolError($call('commercial', 'fallback', $fallback), 'reauthentication_required', 'fallback');
    protocolError($call('commercial', 'priority', ['markets'=>'']), 'reauthentication_required', 'priority');
    protocolCheck(count($commercialCalls) === 1, 'Commercial mutations cannot reach the daemon before reauthentication');
    protocolData($call('commercial', 'auth.reauthenticate', ['password'=>$password]), 'auth.reauthenticate');
    protocolData($call('commercial', 'fallback', $fallback), 'fallback');
    protocolCheck(end($commercialCalls) === ['fallback', $fallback], 'Reauthenticated fallback forwards exact selection to the daemon');
    protocolData($call('commercial', 'auth.reauthenticate', ['password'=>$password]), 'auth.reauthenticate');
    protocolData($call('commercial', 'priority', ['markets'=>'']), 'priority');
    protocolCheck(end($commercialCalls) === ['priority', ['markets'=>'']], 'Reauthenticated priority can restore default ordering');
    $review=['account'=>'fixture','action'=>'confirm','ticket'=>str_repeat('b',64),'reason'=>'verified','confirm'=>true];
    $before=count($commercialCalls);
    protocolError($call('commercial','reviews.action',$review),'reauthentication_required','reviews.action');
    protocolError($call('commercial','reviews.action',['confirm'=>false]+$review),'confirmation_required','reviews.action');
    protocolCheck(count($commercialCalls)===$before,'No movement decision before confirmation and fresh authentication');
    protocolData($call('commercial','auth.reauthenticate',['password'=>$password]),'auth.reauthenticate');
    protocolData($call('commercial','reviews.action',$review),'reviews.action');
    protocolCheck(end($commercialCalls)===['reviews.action',$review],'Only the exact reviewed action reaches the daemon');
    protocolError($call('commercial','reviews.action',$review),'reauthentication_required','reviews.action');
    protocolError($call('commercial','reviews.account',['account'=>'fixture','page'=>-1]),'invalid_arguments','reviews.account');
    protocolError($call('commercial','reviews.action',['price'=>'185']+$review),'invalid_arguments','reviews.action');
    protocolData($call('selection','auth.login',['password'=>$password]),'auth.login');
    $selection=['account'=>'fixture','action'=>'confirm','tickets'=>[str_repeat('a',64),str_repeat('b',64)],
        'reason'=>'Verified both events','confirm'=>true];
    foreach ([['tickets'=>[]],['tickets'=>['bad']],['tickets'=>[[]]],['tickets'=>array_fill(0,2,str_repeat('a',64))],
        ['tickets'=>array_map(fn($n)=>hash('sha256',(string)$n),range(1,101))],['ticket'=>$review['ticket']],['action'=>'reject']] as $bad) {
        protocolError($call('selection','reviews.action',$bad+$selection),'invalid_arguments','reviews.action');
    }
    protocolError($call('selection','reviews.action',$selection),'reauthentication_required','reviews.action');
    protocolError($call('selection','reviews.action',['confirm'=>false]+$selection),'confirmation_required','reviews.action');
    protocolData($call('selection','auth.reauthenticate',['password'=>$password]),'auth.reauthenticate');
    protocolData($call('selection','reviews.action',$selection),'reviews.action');
    protocolCheck(end($commercialCalls)===['reviews.action',$selection],'One authenticated request covers the exact selected events');
    protocolError($call('selection','reviews.action',$selection),'reauthentication_required','reviews.action');
    $recheck=['account'=>'fixture','action'=>'recheck_access','confirm'=>true];
    $before=count($commercialCalls);
    protocolError($call('anonymous','reviews.action',$recheck),'authentication_required','reviews.action');
    protocolData($call('recheck','auth.login',['password'=>$password]),'auth.login');
    protocolError($call('recheck','reviews.action',$recheck),'reauthentication_required','reviews.action');
    protocolError($call('recheck','reviews.action',['confirm'=>false]+$recheck),'confirmation_required','reviews.action');
    foreach ([['ticket'=>str_repeat('a',64)],['reason'=>'override'],['tickets'=>[str_repeat('a',64)]]] as $bad) {
        protocolData($call('recheck','auth.reauthenticate',['password'=>$password]),'auth.reauthenticate');
        protocolError($call('recheck','reviews.action',$bad+$recheck),'invalid_arguments','reviews.action');
    }
    protocolCheck(count($commercialCalls)===$before,'Invalid or unauthorized access retries never reach the daemon');
    protocolData($call('recheck','auth.reauthenticate',['password'=>$password]),'auth.reauthenticate');
    protocolData($call('recheck','reviews.action',$recheck),'reviews.action');
    protocolCheck(end($commercialCalls)===['reviews.action',$recheck],'Recheck preserves the exact account scope');
    protocolError($call('recheck','reviews.action',$recheck),'reauthentication_required','reviews.action');
    $upload=['account'=>'fixture','csv'=>"timestamp,from_currency\n",'confirm'=>true];
    protocolData($call('csv-review','auth.login',['password'=>$password]),'auth.login');
    protocolError($call('csv-review','reviews.import',$upload),'reauthentication_required','reviews.import');
    protocolError($call('csv-review','reviews.import',['confirm'=>false]+$upload),'confirmation_required','reviews.import');
    protocolData($call('csv-review','auth.reauthenticate',['password'=>$password]),'auth.reauthenticate');
    protocolData($call('csv-review','reviews.import',$upload),'reviews.import');
    protocolCheck(end($commercialCalls)===['reviews.import',$upload],'Only the confirmed CSV reaches the account handler');
    protocolError($call('csv-review','reviews.import',$upload),'reauthentication_required','reviews.import');
    echo "M6 protocol passed $checks checks.\n";
} finally {
    $web?->close();
    unset($setup, $call, $web);
    foreach ($old as $name => $value) { putenv($value === false ? $name : $name.'='.$value); }
    // The WebSocket callbacks can retain Foundation and its auth.sqlite handle in a cycle.
    gc_collect_cycles();
    Backup::removeTree($root);
}

<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Ratchet\RFC6455\Messaging\Frame;
use Trademinator\Client\M1\{Control,Paths};
use Trademinator\Client\M6\{Auth,Settings};

$checks = 0;
function check(bool $ok, string $why): void {
    global $checks;
    if (!$ok) { throw new RuntimeException($why); }
    $checks++;
}
function launch(string $dir, array $settings): array {
    global $processes;
    Paths::atomicJson($dir.'/config.json', $settings);
    $child = proc_open([PHP_BINARY, dirname(__DIR__).'/bin/client.php','run','--output=json',
        '--config='.$dir.'/config.json','--data-dir='.$dir,'--seconds=45'],
        [0=>['pipe','r'],1=>['file',$dir.'/out','a'],2=>['file',$dir.'/err','a']],$pipes);
    fclose($pipes[0]);
    $processes[$dir] = $child;
    $deadline = microtime(true) + 12;
    while (microtime(true) < $deadline && proc_get_status($child)['running']) {
        usleep(40000);
        try {
            $s = Control::request($dir,'status');
            if ($s['state'] === 'running') { return $s; }
        } catch (Throwable) {}
    }
    throw new RuntimeException('Local daemon failed to start. '.file_get_contents($dir.'/err').file_get_contents($dir.'/out'));
}
function stopFixture(string $dir): void {
    global $processes;
    Control::request($dir,'stop');
    $code = proc_close($processes[$dir]);
    unset($processes[$dir]);
    check($code === 0, 'Clean daemon shutdown');
}
function connectWeb(int $port) {
    $host = "127.0.0.1:$port";
    $ws = stream_socket_client("tcp://$host",$errno,$err,2);
    stream_set_timeout($ws,5);
    fwrite($ws, "GET /ws HTTP/1.1\r\nHost: $host\r\nOrigin: http://$host\r\n"
        ."Connection: Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\n"
        ."Sec-WebSocket-Key: ".base64_encode(random_bytes(16))."\r\n\r\n");
    check(str_contains((string)fgets($ws), '101'), 'WebSocket handshake');
    while (($line = fgets($ws)) !== false && $line !== "\r\n") {}
    return $ws;
}
function receive($ws): array {
    $head = stream_get_contents($ws,2);
    check(strlen($head) === 2 && ord($head[0]) === 129, 'Text message received');
    $length = ord($head[1]);
    if ($length === 126) { $length = unpack('n',stream_get_contents($ws,2))[1]; }
    if ($length === 127) { $length = unpack('J',stream_get_contents($ws,8))[1]; }
    return json_decode(stream_get_contents($ws,$length),true,32,JSON_THROW_ON_ERROR);
}
function rpc($ws, string $command, array $args=[]): array {
    static $seq=0;
    $json = json_encode(['v'=>1,'id'=>++$seq,'command'=>$command,'args'=>$args],JSON_THROW_ON_ERROR);
    fwrite($ws,(new Frame($json))->maskPayload()->getContents());
    $reply = receive($ws);
    check($reply['id'] === $seq && $reply['v'] === 1, 'Version and correlation');
    return $reply;
}
$base = sys_get_temp_dir().'/m6-'.bin2hex(random_bytes(4));
$processes = [];
mkdir($base,0700);
foreach (['XDG_DATA_HOME','LOCALAPPDATA','HOME'] as $name) { putenv($name.'='.$base); }
try {
    $a = $base.'/a';
    $b = $base.'/b';
    (new Paths($a))->ensure();
    (new Paths($b))->ensure();
    $config = ['tick_ms'=>100];
    $first = launch($a,$config);
    $instance = $first['web_ui']['instance'];
    check($first['trading_enabled'] === false && $first['mode'] === 'local_core','Legacy config is safe');
    $ws = connectWeb($instance['port']);
    check(!rpc($ws,'hello')['data']['configured'], 'No default password');
    $password = bin2hex(random_bytes(24));
    (new Auth(Settings::directory($a)))->provision($password,false);
    check(rpc($ws,'hello')['data']['configured'], 'CLI enrollment while running');
    $token = rpc($ws,'auth.login',compact('password'))['data']['token'];
    $ops=rpc($ws,'operations.snapshot');
    check($ops['ok'] && $ops['data']['accounts']===[] && !str_contains(json_encode($ops),$base),'Authenticated dashboard isolates local paths and has no invented wallets');
    check(!rpc($ws,'operations.snapshot',['confirm'=>true])['ok'],'Dashboard rejects write arguments');
    $other = launch($b,['web_ui'=>['port'=>$instance['port']]]);
    check($other['web_ui']['state'] === 'unavailable' && !$other['trading_enabled'], 'Fixed conflict isolates listener failure');
    check($other['web_ui']['instance'] === [] && $other['mode'] === 'local_core',
        'Fixed conflict leaves local control available with no published Web UI');
    $probe = connectWeb($instance['port']);
    check(rpc($probe,'hello')['data']['instance'] === $instance, 'The original instance still serves new connections');
    fclose($probe);
    stopFixture($b);
    $other = launch($b,$config)['web_ui']['instance'];
    check($other['id'] !== $instance['id'] && $other['port'] !== $instance['port'],'Distinct instances');
    $second = connectWeb($other['port']);
    check(!rpc($second,'auth.resume',compact('token'))['ok'],'Session cannot cross instances');
    fclose($second);
    stopFixture($b);
    $history = rpc($ws,'activity.subscribe',['event'=>'configuration_reloaded','search'=>'Updated configuration applied']);
    check($history['data']['events'] === [],'Subscription filters history');
    Control::request($a, 'reload');
    $push = receive($ws);
    check($push['event'] === 'activity' && $push['data']['event'] === 'configuration_reloaded','Filtered daemon push');
    $ticks = rpc($ws,'status')['data']['ticks'];
    fclose($ws);
    usleep(350000);
    check(Control::request($a,'status')['ticks'] > $ticks,'Browser loss does not pause daemon');
    stopFixture($a);
    $after = launch($a,$config);
    check($after['web_ui']['instance'] === $instance,'Instance and port persisted');
    $ws = connectWeb($instance['port']);
    check(rpc($ws,'auth.resume',compact('token'))['ok'],'Session survives restart');
    $report = rpc($ws,'activity.history')['data'];
    check(count($report['events']) > 3 && !str_contains(json_encode($report),$token),'History safe after restart');
    check(rpc($ws,'auth.logout')['ok'] && !rpc($ws,'auth.resume',compact('token'))['ok'],'Logout revokes grant');
    fclose($ws);
    stopFixture($a);
    echo json_encode(['suite'=>'m6-daemon','checks'=>$checks,'status'=>'passed']).PHP_EOL;
} finally {
    foreach ($processes as $dir=>$child) {
        try { Control::request($dir,'stop'); } catch (Throwable) { proc_terminate($child); }
        proc_close($child);
    }
    $tree = new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree,RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        if ($f->isDir() && !$f->isLink()) { rmdir($f->getPathname()); } else { unlink($f->getPathname()); }
    }
    rmdir($base);
}

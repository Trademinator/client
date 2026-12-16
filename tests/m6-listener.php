<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Ratchet\RFC6455\Messaging\Frame;
use Trademinator\Client\M6\{ExclusiveTcpServer, Listener};
use React\EventLoop\StreamSelectLoop;

$checks = 0;
function check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$label); }
    ++$checks;
    echo 'PASS '.$label.PHP_EOL;
}

function client(Listener $listener, ?string $ca = null)
{
    $context = stream_context_create(['ssl' => ['peer_name' => 'localhost', 'cafile' => $ca ?? '']]);
    $s = stream_socket_client('tcp://127.0.0.1:'.$listener->port(), $errno, $reason, 1, STREAM_CLIENT_CONNECT, $context);
    if (!$s) { throw new RuntimeException('Local client connection failed.'); }
    stream_set_blocking($s, false);
    if ($ca !== null) {
        for ($i = 0; $i < 1000; ++$i) {
            $listener->poll();
            $ok = stream_socket_enable_crypto($s, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            if ($ok !== 0) { break; }
            usleep(1000);
        }
        check($ok === true, 'TLS handshake and certificate verification on loopback');
    }
    return $s;
}

function exchangeBytes(Listener $listener, $s, string $request, int $min = 1): string
{
    fwrite($s, $request);
    $response = '';
    for ($i = 0; $i < 500; ++$i) {
        $listener->poll();
        $response .= stream_get_contents($s);
        if (strlen($response) >= $min || feof($s)) { break; }
        usleep(1000);
    }
    return $response;
}

function frame(string $text, bool $final = true, int $op = Frame::OP_TEXT): string
{
    return (new Frame($text, $final, $op))->maskPayload()->getContents();
}

if (extension_loaded('sockets')) {
    $loop = new StreamSelectLoop();
    $native = new ExclusiveTcpServer('127.0.0.1', 0, $loop);
    $address = $native->getAddress();
    $port = (int)parse_url($address, PHP_URL_PORT);
    check($port > 0, 'Native listener reports the actual ephemeral port');
    $native->pause();
    try {
        $other = new ExclusiveTcpServer('127.0.0.1', $port, $loop);
        $other->close();
        $busy = false;
    } catch (RuntimeException $error) {
        $busy = in_array($error->getCode(), [48,98,10048], true);
    }
    check($busy, 'Pausing accepts keeps the TCP reservation');
    $native->resume();
    $native->resume();
    $accepted = 0;
    $native->on('connection', static function ($conn) use (&$accepted): void {
        ++$accepted;
        $conn->end('ok');
    });
    $socket = stream_socket_client($address, $errno, $why, 1);
    stream_set_timeout($socket, 1);
    $loop->addTimer(0.1, $loop->stop(...));
    $loop->run();
    check($accepted === 1 && fread($socket, 2) === 'ok', 'Native listener passes an accepted TCP stream to React once');
    fclose($socket);
    $native->close();
    $native->close();
    check($native->getAddress() === null, 'Closing the native listener releases its stream');
}

$requests = [];
$closed = [];
$handler = function (string $id, array $data, string $ip) use (&$requests): array {
    $requests[] = [$id, $data, $ip];
    return ['ok' => true];
};
$onClose = function (string $id) use (&$closed): void { $closed[] = $id; };
foreach ([['0.0.0.0', []], ['::', []], ['127.0.0.1', ['local_cert' => '']]] as [$bind, $tls]) {
    try {
        new Listener($bind, 0, $handler, $onClose, $tls);
        check(false, 'unsafe bind');
    } catch (InvalidArgumentException) {
        check(true, 'refuse unsafe TLS configuration on '.$bind);
    }
}
$server = new Listener('127.0.0.1', 0, $handler, $onClose);
$host = '127.0.0.1:'.$server->port();
$start = microtime(true);
for ($i = 0; $i < 100; ++$i) { $server->poll(); }
check(microtime(true) - $start < 0.5, 'idle poll never waits for I/O');
$slow = client($server);
fwrite($slow, 'GET /');
$ws = "GET /ws HTTP/1.1\r\nHost: $host\r\nOrigin: http://$host\r\n"
    ."Connection: keep-alive, Upgrade\r\nUpgrade: websocket\r\nSec-WebSocket-Version: 13\r\n"
    ."Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n\r\n";
foreach ([
    ["GET /../config.local.json HTTP/1.1\r\nHost: $host\r\n\r\n", 404, 'no filesystem access'],
    ["GET /api/status HTTP/1.1\r\nHost: $host\r\n\r\n", 404, 'no HTTP control API'],
    ["GET / HTTP/1.1\r\nHost: example.invalid\r\n\r\n", 403, 'reject foreign host'],
    [str_replace("http://$host", 'https://example.invalid', $ws), 403, 'reject foreign origin'],
    [str_replace("Origin: http://$host\r\n", '', $ws), 403, 'reject missing origin'],
    [str_replace("http://$host", "https://$host", $ws), 403, 'reject wrong origin scheme'],
    [str_replace('Version: 13', 'Version: 8', $ws), 400, 'reject obsolete version'],
] as [$request, $status, $label]) {
    $s = client($server);
    $answer = exchangeBytes($server, $s, $request);
    check(str_starts_with($answer, 'HTTP/1.1 '.$status), $label);
    fclose($s);
}
$s = client($server);
$index = exchangeBytes($server, $s, "GET / HTTP/1.1\r\nHost: localhost:".$server->port()."\r\n\r\n", 512);
check(str_starts_with($index, 'HTTP/1.1 200') && str_contains($index, '<!doctype html>'), 'serve bundled HTML on localhost');
fclose($s);
$s = client($server);
$asset = exchangeBytes($server, $s, "GET /bootstrap.min.css HTTP/1.1\r\nHost: $host\r\n\r\n", 50000);
check(str_starts_with($asset, 'HTTP/1.1 200') && str_contains($asset, "frame-ancestors 'none'")
    && str_contains($asset, "connect-src ws://$host") && strlen($asset) > 50000, 'serve only bundled assets with same-origin CSP');
fclose($s);
check(str_contains($index, 'data-bs-theme="dark"') && str_contains($index, "font-src 'self'"),
    'fixed Trademinator theme and same-origin fonts');
foreach (['/app.css'=>'text/css', '/trademinator-logo.webp'=>'image/webp',
          '/instrument-sans-latin-wght-normal.woff2'=>'font/woff2',
          '/instrument-sans-latin-ext-wght-normal.woff2'=>'font/woff2'] as $path => $mime) {
    $s = client($server);
    $expected = file_get_contents(dirname(__DIR__).'/m6/web'.$path);
    if ($path === '/app.css') { $expected = file_get_contents(dirname(__DIR__).'/m6/web/branding.css')."\n".$expected; }
    // Header bytes must not count toward the expected body. HTTP assets close after the last byte.
    $response = exchangeBytes($server, $s, "GET $path HTTP/1.1\r\nHost: $host\r\n\r\n", PHP_INT_MAX);
    check(str_contains($response, "Content-Type: $mime") && str_ends_with($response, $expected), 'complete bundled asset '.$path);
    fclose($s);
}
fclose($slow);

$s = client($server);
$answer = exchangeBytes($server, $s, $ws);
check(str_starts_with($answer, 'HTTP/1.1 101') && str_contains($answer, 's3pPLMBiTxaQ9kYGzzhZRbK+xOo='), 'RFC 6455 upgrade on the HTTP port');
$packet = frame('{"id":', false).frame('x', true, Frame::OP_PING).frame('1}', true, Frame::OP_CONTINUE);
fwrite($s, substr($packet, 0, 3));
$server->poll();
$reply = exchangeBytes($server, $s, substr($packet, 3), 16);
check($reply === "\x8a\x01x\x81\x0b".'{"ok":true}', 'fragmented message, interleaved ping and reply');
check(count($requests) === 1 && $requests[0][1] === ['id' => 1] && $requests[0][2] === '127.0.0.1', 'one complete request and transport IP');
$id = $requests[0][0];
$server->send($id, ['event' => 'tick']);
check(str_contains(exchangeBytes($server, $s, ''), '{"event":"tick"}'), 'server push without a browser request');
fclose($s);
for ($i = 0; $i < 100 && !$closed; ++$i) { $server->poll(); usleep(1000); }
check($closed === [$id], 'disconnect releases only that peer');
foreach ([
    'unmasked' => (new Frame('{}'))->getContents(),
    'oversized' => frame(str_repeat('x', 32769)),
    'binary' => frame('{}', true, Frame::OP_BINARY),
    'invalid JSON' => frame('{'),
    'fragment flood' => frame('', false).str_repeat(frame('', false, Frame::OP_CONTINUE), 33),
] as $label => $bytes) {
    $s = client($server);
    $before = count($closed);
    exchangeBytes($server, $s, $ws);
    exchangeBytes($server, $s, $bytes);
    $server->poll();
    check(count($requests) === 1 && count($closed) === $before + 1, 'reject '.$label.' before dispatch');
    fclose($s);
}
$healthy = client($server);
exchangeBytes($server, $healthy, $ws);
$lagging = client($server);
exchangeBytes($server, $lagging, $ws);
exchangeBytes($server, $lagging, frame('{"id":2}'));
$laggingId = $requests[1][0];
$payload = ['body' => str_repeat('y', 300000)];
for ($i = 0; $i < 3; ++$i) { $server->send($laggingId, $payload); }
check($laggingId !== $id && in_array($laggingId, $closed, true), 'bounded pending writes drop a stalled reader');
fclose($lagging);
$reply = exchangeBytes($server, $healthy, frame('{"id":3}'));
check(str_contains($reply, '{"ok":true}') && $requests[2][0] !== $laggingId, 'independent connection remains responsive');
$before = count($closed);
$server->close();
$server->close();
$server->poll();
check(count($closed) === $before + 1 && end($closed) === $requests[2][0], 'idempotent shutdown releases remaining connection');
fclose($healthy);

$burst = new Listener('127.0.0.1', 0, $handler, $onClose);
$s = client($burst);
exchangeBytes($burst, $s, str_replace($host, '127.0.0.1:'.$burst->port(), $ws));
$before = count($requests);
fwrite($s, str_repeat(frame('{"id":4}'), 20));
for ($i = 0; $i < 100 && count($requests) === $before; ++$i) { $burst->poll(); usleep(1000); }
check(count($requests) > $before && count($requests) <= $before + 16, 'yield to daemon during a burst');
for ($i = 0; $i < 100 && count($requests) < $before + 20; ++$i) { $burst->poll(); usleep(1000); }
check(count($requests) === $before + 20, 'resume queued requests in later polls');
$burst->close();
fclose($s);

$cert = tempnam(sys_get_temp_dir(), 'm6-loopback-');
$conf = tempnam(sys_get_temp_dir(), 'm6-openssl-');
try {
    // CI hosts need not have a default openssl.cnf.
    file_put_contents($conf, "[req]\ndistinguished_name = dn\n[dn]\n[ext]\nsubjectAltName = DNS:localhost\nbasicConstraints = critical,CA:TRUE\n");
    $options = ['config' => $conf, 'digest_alg' => 'sha256', 'private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
    $key = openssl_pkey_new($options);
    $csr = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
    $x509 = openssl_csr_sign($csr, null, $key, 1, $options + ['x509_extensions' => 'ext']);
    openssl_x509_export($x509, $pem);
    openssl_pkey_export($key, $private, null, $options);
    file_put_contents($cert, $pem.$private);
    $server = new Listener('127.0.0.1', 0, $handler, $onClose, ['local_cert' => $cert]);
    $secureHost = '127.0.0.1:'.$server->port();
    $s = client($server, $cert);
    $response = exchangeBytes($server, $s, str_replace([$host, 'http://'], [$secureHost, 'https://'], $ws));
    check(str_starts_with($response, 'HTTP/1.1 101'), 'secure WebSocket upgrade');
    fclose($s);
    $server->close();
} finally {
    unlink($cert);
    unlink($conf);
}
echo "M6 listener: $checks checks passed.".PHP_EOL;

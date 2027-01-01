<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use GuzzleHttp\Psr7\{HttpFactory, Message};
use Ratchet\RFC6455\Handshake\{RequestVerifier, ServerNegotiator};
use React\EventLoop\StreamSelectLoop;
use React\Socket\{Connection, LimitingServer, SecureServer, SocketServer};

/** A private event loop driven exclusively by the daemon. */
final class Listener
{
    private const ASSETS = [
        '/index.html' => 'text/html',
        '/lightweight-charts.js' => 'text/javascript',
        '/resources.js' => 'text/javascript',
        '/inspector.js' => 'text/javascript',
        '/charts.js' => 'text/javascript',
        '/performance.js' => 'text/javascript',
        '/capital-allocation.js' => 'text/javascript',
        '/charts.css' => 'text/css',
        '/inspector.css' => 'text/css',
        '/performance.css' => 'text/css',
        '/sales.js' => 'text/javascript',
        '/exchange-icons.js' => 'text/javascript',
        '/presentation.js' => 'text/javascript',
        '/credits.js' => 'text/javascript',
        '/currency-icons.js' => 'text/javascript',
        '/operators.js' => 'text/javascript',
        '/report-hub.js' => 'text/javascript',
        '/report-export.js' => 'text/javascript',
        '/app.js' => 'text/javascript',
        '/app.css' => 'text/css',
        '/bootstrap.min.css' => 'text/css',
        '/trademinator-icon.webp' => 'image/webp',
        '/trademinator-logo.webp' => 'image/webp',
        '/instrument-sans-latin-wght-normal.woff2' => 'font/woff2',
        '/instrument-sans-latin-ext-wght-normal.woff2' => 'font/woff2',
    ];

    private readonly StreamSelectLoop $loop;
    private readonly LimitingServer $server;
    private readonly \Closure $onMessage;
    private readonly \Closure $onClose;
    private readonly int $port;
    private readonly bool $secure;
    /** @var array<string, WebSocketPeer> */
    private array $peers = [];
    private array $deadlines = [];
    private readonly \SplQueue $inbox;
    private bool $closed = false;

    public function __construct(string $bind, int $port, callable $onMessage, callable $onClose, array $tls = [], int $socketBudget = 64)
    {
        if ($bind === 'localhost') { $bind = '127.0.0.1'; }
        if (!filter_var($bind, FILTER_VALIDATE_IP) || $port < 0 || $port > 65535 || $socketBudget < 1) {
            throw new \InvalidArgumentException('Invalid Web UI listener settings.');
        }
        $this->secure = $tls !== [];
        if (!$this->secure && !self::loopback($bind)) {
            throw new \InvalidArgumentException('A non-loopback Web UI requires TLS.');
        }
        if ($this->secure) {
            $cert = $tls['local_cert'] ?? '';
            $key = $tls['local_pk'] ?? $cert;
            if (!is_file($cert) || !is_readable($cert) || !is_file($key) || !is_readable($key)
                || !($private = @openssl_pkey_get_private(file_get_contents($key), $tls['passphrase'] ?? ''))
                || !@openssl_x509_check_private_key(file_get_contents($cert), $private)) {
                throw new \InvalidArgumentException('Invalid Web UI TLS certificate or key.');
            }
            $tls['crypto_method'] = STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER;
        }
        $this->onMessage = \Closure::fromCallable($onMessage);
        $this->onClose = \Closure::fromCallable($onClose);
        $this->inbox = new \SplQueue();
        $this->loop = new StreamSelectLoop();
        $host = str_contains($bind, ':') ? '['.$bind.']' : $bind;
        $socket = PHP_OS_FAMILY === 'Windows'
            ? new ExclusiveTcpServer($bind, $port, $this->loop)
            : new SocketServer($host.':'.$port, [], $this->loop);
        $this->port = (int)parse_url($socket->getAddress(), PHP_URL_PORT);
        // Count pending TLS handshakes and slow HTTP clients in the same socket budget.
        $this->server = new LimitingServer($socket, $socketBudget, true);
        $this->server->on('connection', function (Connection $conn): void {
            $id = spl_object_id($conn);
            $this->deadlines[$id] = $this->loop->addTimer(8, fn() => $this->drop($conn));
            $conn->on('close', fn() => $this->cancelDeadline($id));
            $conn->on('error', static fn() => $conn->close());
        });
        $http = $this->secure ? new SecureServer($this->server, $this->loop, $tls) : $this->server;
        $http->on('connection', $this->accept(...));
        $this->loop->addPeriodicTimer(20, function (): void {
            foreach ($this->peers as $peer) { $peer->heartbeat(); }
        });
    }

    public function port(): int { return $this->port; }

    public function poll(): void
    {
        if ($this->closed) { return; }
        // StreamSelectLoop executes queued callbacks followed by one zero-timeout select.
        $this->loop->futureTick($this->loop->stop(...));
        $this->loop->run();

        // A costly command (e.g. password verification) ends this turn. Never drain
        // an entire browser burst at the expense of the daemon's other work.
        $until = hrtime(true) + 3000000;
        for ($i = 0; $i < 16 && !$this->inbox->isEmpty(); ++$i) {
            [$id, $json] = $this->inbox->dequeue();
            if (isset($this->peers[$id])) {
                $this->peers[$id]->dispatch($json, $this->onMessage);
            }
            if (hrtime(true) >= $until) { break; }
        }
    }

    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        $this->server->pause();
        foreach ($this->server->getConnections() as $conn) { $this->drop($conn); }
        while (!$this->inbox->isEmpty()) { $this->inbox->dequeue(); }
        $this->server->close();
        $this->loop->stop();
    }

    public function send(string $clientId, array $event): void
    {
        if (isset($this->peers[$clientId])) { $this->peers[$clientId]->send($event); }
    }

    private function drop(Connection $conn): void
    {
        // During TLS negotiation React watches the underlying stream while the connection is paused.
        if (is_resource($conn->stream)) { $this->loop->removeReadStream($conn->stream); }
        $conn->close();
    }

    private function cancelDeadline(int $id): void
    {
        if (isset($this->deadlines[$id])) {
            $this->loop->cancelTimer($this->deadlines[$id]);
            unset($this->deadlines[$id]);
        }
    }

    private function accept(Connection $conn): void
    {
        $bytes = '';
        $conn->on('data', function (string $chunk) use ($conn, &$bytes): void {
            $bytes .= $chunk;
            if (strlen($bytes) > 16384) { $conn->close(); return; }
            if (!str_contains($bytes, "\r\n\r\n")) { return; }
            $conn->removeAllListeners('data');
            try {
                $this->request($conn, $bytes);
            } catch (\Throwable) {
                $conn->close();
            }
        });
    }

    private static function loopback(string $address): bool
    {
        return $address === '::1' || str_starts_with($address, '127.');
    }

    private function request(Connection $conn, string $bytes): void
    {
        // One bodyless HTTP/1.1 GET per connection. Never normalize untrusted paths into the allowlist.
        if (!preg_match('~^GET (/[^ \r\n]*) HTTP/1\.1\r\n~', $bytes, $matches)
            || strpos($bytes, "\r\n\r\n") !== strlen($bytes) - 4) {
            $this->reject($conn, '400 Bad Request');
            return;
        }
        $request = Message::parseRequest($bytes);
        $path = $matches[1] === '/' ? '/index.html' : $matches[1];
        $host = strtolower($request->getHeaderLine('Host'));
        $address = parse_url($conn->getLocalAddress(), PHP_URL_HOST);
        $suffix = $this->port === ($this->secure ? 443 : 80) ? '' : ':'.$this->port;
        $local = self::loopback(trim($address, '[]'));
        if (($host !== $address.$suffix && !($local && $host === 'localhost'.$suffix))
            || $request->hasHeader('Transfer-Encoding') || $request->hasHeader('Content-Length')) {
            $this->reject($conn, '403 Forbidden');
            return;
        }
        $origin = ($this->secure ? 'https://' : 'http://').$host;
        if ($path === '/ws') {
            if ($request->getHeader('Origin') !== [$origin]) {
                $this->reject($conn, '403 Forbidden');
                return;
            }
            $negotiator = new ServerNegotiator(new RequestVerifier(), new HttpFactory());
            $response = $negotiator->handshake($request);
            if ($response->getStatusCode() !== 101 || $request->getHeader('Sec-WebSocket-Version') !== ['13']
                || !preg_match('~^[A-Za-z0-9+/]{22}==$~D', $request->getHeaderLine('Sec-WebSocket-Key'))) {
                $this->reject($conn, '400 Bad Request');
                return;
            }
            $conn->write(Message::toString($response->withoutHeader('X-Powered-By')));
            $this->upgrade($conn);
            return;
        }

        if (!isset(self::ASSETS[$path]) || !is_file(__DIR__.'/web'.$path)) {
            $this->reject($conn, '404 Not Found');
            return;
        }
        $asset = file_get_contents(__DIR__.'/web'.$path);
        // Couple the font and full-logo declarations to the listener that can serve them.
        // An already running, older daemon can still load the rest of the skin on refresh.
        if ($path === '/app.css') { $asset = file_get_contents(__DIR__.'/web/branding.css')."\n".$asset; }
        $charset = str_starts_with(self::ASSETS[$path], 'text/') ? '; charset=utf-8' : '';
        $socketOrigin = ($this->secure ? 'wss://' : 'ws://').$host;
        $conn->end("HTTP/1.1 200 OK\r\nConnection: close\r\nCache-Control: no-store\r\n"
            ."Content-Type: ".self::ASSETS[$path].$charset."\r\n"
            ."Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; img-src 'self' data:; "
            ."connect-src ".$socketOrigin."; frame-ancestors 'none'; base-uri 'none'; form-action 'none'\r\n"
            ."Cross-Origin-Resource-Policy: same-origin\r\nX-Frame-Options: DENY\r\n"
            ."X-Content-Type-Options: nosniff\r\nReferrer-Policy: no-referrer\r\n"
            ."Content-Length: ".strlen($asset)."\r\n\r\n".$asset);
    }

    private function reject(Connection $conn, string $status): void
    {
        $conn->end("HTTP/1.1 ".$status."\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
    }

    private function upgrade(Connection $conn): void
    {
        $id = bin2hex(random_bytes(16));
        $this->cancelDeadline(spl_object_id($conn));
        $this->peers[$id] = new WebSocketPeer($conn, $id, $this->inbox);
        $conn->on('close', function () use ($id): void {
            unset($this->peers[$id]);
            try { ($this->onClose)($id); } catch (\Throwable) { /* Preserve daemon availability. */ }
        });
    }
}

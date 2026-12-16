<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use Evenement\EventEmitter;
use React\EventLoop\LoopInterface;
use React\Socket\{Connection, ServerInterface};
use RuntimeException;

/** Bind a native TCP socket once and pass its stream directly to React's event loop. */
final class ExclusiveTcpServer extends EventEmitter implements ServerInterface
{
    private mixed $stream = null;
    private bool $listening = false;
    private readonly string $address;

    public function __construct(string $bind, int $port, private readonly LoopInterface $loop)
    {
        if (!extension_loaded('sockets')) {
            throw new RuntimeException('Enable the PHP sockets extension for the Windows Web UI.');
        }
        $ipv6 = str_contains($bind, ':');
        $socket = @socket_create($ipv6 ? AF_INET6 : AF_INET, SOCK_STREAM, SOL_TCP);
        if (!$socket) { throw new RuntimeException('Cannot create the Web UI socket.'); }
        try {
            // Winsock defines SO_EXCLUSIVEADDRUSE as ~SO_REUSEADDR. PHP streams would
            // set SO_REUSEADDR before bind, which allows another listener on Windows.
            if (PHP_OS_FAMILY === 'Windows' && !@socket_set_option($socket, SOL_SOCKET, ~SO_REUSEADDR, 1)) {
                throw new RuntimeException('Cannot reserve an exclusive Windows Web UI socket.', socket_last_error($socket));
            }
            if (!@socket_bind($socket, $bind, $port) || !@socket_listen($socket, 511)) {
                $code = socket_last_error($socket);
                // Windows can report WSAEACCES for a port reserved by an exclusive listener.
                if (PHP_OS_FAMILY === 'Windows' && $code === 10013) { $code = 10048; }
                throw new RuntimeException("Cannot listen on Web UI port $port.", $code);
            }
            if (!socket_getsockname($socket, $host, $actualPort) || !socket_set_nonblock($socket)) {
                throw new RuntimeException('Cannot initialize the Web UI listener.');
            }
            $this->address = 'tcp://'.($ipv6 ? "[$host]" : $host).':'.$actualPort;
            $this->stream = socket_export_stream($socket);
            if (!is_resource($this->stream)) { throw new RuntimeException('Cannot export the Web UI socket.'); }
            $this->resume();
        } catch (\Throwable $error) {
            if (is_resource($this->stream)) { $this->close(); } else { socket_close($socket); }
            throw $error;
        }
    }

    public function getAddress(): ?string { return is_resource($this->stream) ? $this->address : null; }

    public function resume(): void
    {
        if ($this->listening || !is_resource($this->stream)) { return; }
        $this->loop->addReadStream($this->stream, function ($server): void {
            $client = @stream_socket_accept($server, 0);
            if (!$client) {
                $this->emit('error', [new RuntimeException('Cannot accept a Web UI connection.')]);
                return;
            }
            $this->emit('connection', [new Connection($client, $this->loop)]);
        });
        $this->listening = true;
    }

    public function pause(): void
    {
        if (!$this->listening) { return; }
        $this->loop->removeReadStream($this->stream);
        $this->listening = false;
    }

    public function close(): void
    {
        if (!is_resource($this->stream)) { return; }
        $this->pause();
        fclose($this->stream);
        $this->stream = null;
        $this->removeAllListeners();
    }
}

<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use RuntimeException;
use Socket;

/** Opt-in, single-hop multicast hints. Discovery conveys no trust or credentials. */
final class DiscoveryLan
{
    private const GROUP = '239.255.87.65';
    private const PORT = 8765;
    private const SERVICE = 'trademinator-client/1';
    private Socket $socket;
    private string $packet;
    private float $next = 0.0;

    public static function privateAddress(string $address): bool
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            && preg_match('/^(10\.|172\.(1[6-9]|2\d|3[01])\.|192\.168\.)/', $address) === 1;
    }

    private static function socket(): Socket
    {
        if (!function_exists('socket_create') || !defined('MCAST_JOIN_GROUP')) {
            throw new RuntimeException('LAN discovery requires PHP sockets with multicast support.');
        }
        $socket = @socket_create(AF_INET, SOCK_DGRAM, SOL_UDP);
        if (!$socket || !socket_set_nonblock($socket)) { throw new RuntimeException('Cannot open LAN discovery socket.'); }
        return $socket;
    }

    public function __construct(array $identity)
    {
        $this->packet = json_encode(['service' => self::SERVICE, 'id' => $identity['id'],
            'name' => $identity['name'], 'port' => $identity['port']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $this->socket = self::socket();
        if (!@socket_set_option($this->socket, IPPROTO_IP, IP_MULTICAST_TTL, 1)
            || !@socket_bind($this->socket, $identity['bind'], 0)) {
            throw new RuntimeException('Cannot bind WebUI LAN advertiser.');
        }
    }

    public function poll(): void
    {
        $now = hrtime(true) / 1e9;
        if ($now < $this->next) { return; }
        $this->next = $now + 1;
        @socket_sendto($this->socket, $this->packet, strlen($this->packet), 0, self::GROUP, self::PORT);
    }

    /** The endpoint always comes from the datagram source, never a supplied URL. */
    public static function decode(string $packet, string $address): ?array
    {
        if (!self::privateAddress($address) || strlen($packet) > 512) { return null; }
        $data = json_decode($packet, true, 3);
        if (($data['service'] ?? null) !== self::SERVICE || !is_string($data['id'] ?? null)
            || !is_string($data['name'] ?? null) || !is_int($data['port'] ?? null)) { return null; }
        try { return Instances::describe($data['id'], $data['name'], $address, $data['port'], true); }
        catch (RuntimeException) { return null; }
    }

    /** Explicit CLI action only. Never block the daemon while waiting for advertisements. */
    public static function collect(): array
    {
        $socket = self::socket();
        if (!@socket_set_option($socket, SOL_SOCKET, SO_REUSEADDR, 1)
            || !@socket_bind($socket, '0.0.0.0', self::PORT)
            || !@socket_set_option($socket, IPPROTO_IP, MCAST_JOIN_GROUP, ['group' => self::GROUP, 'interface' => 0])) {
            throw new RuntimeException('Cannot join the LAN discovery group.');
        }
        $found = [];
        $deadline = hrtime(true) + 1_600_000_000;
        for ($i = 0; $i < 512 && hrtime(true) < $deadline; ++$i) {
            $read = [$socket]; $write = $except = null;
            if (!@socket_select($read, $write, $except, 0, 100000)) { continue; }
            if (!@socket_recvfrom($socket, $packet, 513, 0, $address, $port)) { continue; }
            $entry = self::decode($packet, $address);
            if ($entry !== null) { $found[$entry['id'].'@'.$entry['url']] = $entry; }
        }
        return array_values($found);
    }
}

<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Control, Paths};

/** Instance identity belongs to one data directory. Discovery is per OS user. */
final class Instances
{
    private const FIRST = 8765;
    private const LAST = 8864;
    private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';
    private array $identity = [];
    private ?DiscoveryLan $lan = null;
    private string $record = '';
    private $lease = null;

    public function __construct(private readonly string $dir, private readonly array $settings) {}

    private static function uuid(): string
    {
        $time = sprintf('%012x', (int) floor(microtime(true) * 1000));
        $random = bin2hex(random_bytes(10));
        return substr($time, 0, 8).'-'.substr($time, 8).'-7'.substr($random, 0, 3).'-'
            .dechex(8 | (hexdec($random[3]) & 3)).substr($random, 4, 3).'-'.substr($random, 7, 12);
    }

    /** A successful bind is the reservation. Never probe and release before listening. */
    public function listen(callable $factory): object
    {
        if ($this->identity !== []) { throw new RuntimeException('Instance is already listening.'); }
        $file = $this->dir.'/instance.json';
        $state = is_file($file) || is_link($file) ? self::read($file) : ['id' => self::uuid()];
        if (!is_string($state['id'] ?? null) || !preg_match(self::UUID, $state['id'])) {
            throw new RuntimeException('Invalid WebUI instance identity.');
        }
        $id = $state['id'];
        $name = $this->settings['name'] ?? '';
        if ($name === '') { $name = 'Trademinator '.substr($id, -6); }
        $bind = $this->settings['bind'] ?? '127.0.0.1';
        $port = $this->settings['port'] ?? 0;
        $tls = !empty($this->settings['tls']['local_cert']);
        $advertise = $this->settings['advertise'] ?? false;
        if (!self::validName($name) || !is_string($bind) || !filter_var($bind, FILTER_VALIDATE_IP)
            || !is_int($port) || $port < 0 || $port > 65535 || !is_bool($advertise)) {
            throw new RuntimeException('Invalid WebUI instance settings.');
        }
        if ($advertise && (!$tls || !DiscoveryLan::privateAddress($bind))) {
            throw new RuntimeException('LAN advertising requires TLS and a specific private IPv4 address.');
        }
        $ports = $port ? [$port] : range(self::FIRST, self::LAST);
        $prior = $state['auto_port'] ?? null;
        if (!$port && in_array($prior, $ports, true)) {
            $ports = array_unique([$prior, ...$ports]);
        }
        foreach ($ports as $candidate) {
            try {
                $listener = $factory($candidate);
                break;
            } catch (RuntimeException $error) {
                $busy = in_array($error->getCode(), [48, 98, 10048], true)
                    || preg_match('/EADDRINUSE|already in use|occupied/i', $error->getMessage());
                if (!$busy) { throw $error; }
                if ($port) { throw new RuntimeException("Configured WebUI port $port is already in use.", 0, $error); }
            }
        }
        if (!isset($listener)) { throw new RuntimeException('No available WebUI port in '.self::FIRST.'–'.self::LAST.'.'); }
        try {
            if (!$port) { $state['auto_port'] = $candidate; }
            Paths::atomicJson($file, $state);
            $this->identity = self::describe($id, $name, $bind, $candidate, $tls);
            if ($advertise) { $this->lan = new DiscoveryLan($this->identity); }
            $this->publish();
            return $listener;
        } catch (Throwable $error) {
            $this->close();
            if (is_callable([$listener, 'close'])) { $listener->close(); }
            throw $error;
        }
    }

    public static function validName(mixed $name): bool
    {
        return is_string($name) && trim($name) !== '' && strlen($name) <= 128
            && preg_match('/^[^\p{Cc}\p{Cf}]+$/uD', $name) === 1;
    }

    /** Project only the five public fields, including for untrusted multicast packets. */
    public static function describe(string $id, string $name, string $bind, int $port, bool $tls): array
    {
        if (!preg_match(self::UUID, $id) || !self::validName($name) || !filter_var($bind, FILTER_VALIDATE_IP)
            || $port < 1 || $port > 65535) { throw new RuntimeException('Invalid instance metadata.'); }
        $host = match ($bind) {
            '0.0.0.0' => '127.0.0.1', '::' => '[::1]',
            default => str_contains($bind, ':') ? "[$bind]" : $bind,
        };
        $url = ($tls ? 'https://' : 'http://').$host.':'.$port.'/';
        return compact('id', 'name', 'bind', 'port', 'url');
    }

    public function identity(): array { return $this->identity; }
    public function poll(): void { $this->lan?->poll(); }

    private static function registry(): string
    {
        $dir = Paths::defaultDataDir().'/discovery';
        if (is_link(dirname($dir)) || is_link($dir)
            || (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir))) {
            throw new RuntimeException('Cannot create private WebUI discovery registry.');
        }
        if (PHP_OS_FAMILY === 'Windows') { Control::hardenWindowsDirectory($dir); }
        elseif ((function_exists('posix_geteuid') && fileowner($dir) !== posix_geteuid()) || !chmod($dir, 0700)) {
            throw new RuntimeException('Cannot secure WebUI discovery registry.');
        }
        return $dir;
    }

    /** A lease survives while this daemon runs. After a crash a stale record is ignored. */
    private function publish(): void
    {
        $base = self::registry().'/'.$this->identity['id'];
        if (is_link($base.'.lock')) { throw new RuntimeException('Unsafe WebUI registry lock.'); }
        $lease = fopen($base.'.lock', 'c+b');
        if (!$lease || !flock($lease, LOCK_EX | LOCK_NB)) {
            if ($lease) { fclose($lease); }
            throw new RuntimeException('This WebUI instance UUID is already running.');
        }
        @chmod($base.'.lock', 0600);
        $this->lease = $lease;
        $this->record = $base.'.json';
        Paths::atomicStatusJson($this->record, $this->identity);
    }

    public function close(): void
    {
        $this->lan = null;
        if ($this->lease) {
            @unlink($this->record);
            fclose($this->lease);
            $this->lease = null;
        }
        $this->identity = [];
    }

    private static function read(string $file): array
    {
        if (is_link($file) || !is_file($file)) { return []; }
        $json = @file_get_contents($file, false, null, 0, 4097);
        if (!$json || strlen($json) > 4096) { return []; }
        $record = json_decode($json, true, 4);
        return is_array($record) ? $record : [];
    }

    private static function manual(mixed $url, mixed $label = null): array
    {
        if (!is_string($url) || !preg_match('~^(https?)://(\[[a-f0-9:]+\]|[a-z0-9.-]+)(?::([1-9][0-9]{0,4}))?/?$~iD', $url, $parts)) {
            throw new RuntimeException('Expected a WebUI origin without credentials, path, query or fragment.');
        }
        $scheme = strtolower($parts[1]);
        $host = strtolower($parts[2]);
        $port = (int) ($parts[3] ?? ($scheme === 'https' ? 443 : 80));
        // Match the listener's strict Host policy. A DNS alias cannot be used to bypass it.
        $address = trim($host, '[]');
        $family = str_starts_with($host, '[') ? FILTER_FLAG_IPV6 : FILTER_FLAG_IPV4;
        if ($port > 65535 || ($host !== 'localhost' && !filter_var($address, FILTER_VALIDATE_IP, $family))) {
            throw new RuntimeException('Use a numeric WebUI address or localhost and a valid port.');
        }
        if ($family === FILTER_FLAG_IPV6) { $host = '['.inet_ntop(inet_pton($address)).']'; }
        if ($scheme !== 'https' && !str_starts_with($host, '127.') && !in_array($host, ['[::1]', 'localhost'], true)) {
            throw new RuntimeException('Use HTTPS for a remote WebUI address.');
        }
        $name = $label ?? "$host:$port";
        if (!self::validName($name)) { throw new RuntimeException('Invalid saved instance label.'); }
        return ['name' => $name, 'url' => "$scheme://$host:$port/"];
    }

    /** Bookmarks are URLs, never login state. No connection is opened to a candidate. */
    public static function discover(array $options): array
    {
        $dir = self::registry();
        $result = ['local' => [], 'saved' => [], 'manual' => [], 'lan' => []];
        if (isset($options['manual'])) { $result['manual'][] = self::manual($options['manual'], $options['label'] ?? null); }
        if (isset($options['save'], $options['forget'])) { throw new RuntimeException('Choose either save or forget.'); }
        if (isset($options['save']) || isset($options['forget'])) {
            $entry = self::manual($options['save'] ?? $options['forget'], $options['label'] ?? null);
            $path = $dir.'/saved-'.hash('sha256', $entry['url']).'.json';
            if (isset($options['save'])) { Paths::atomicJson($path, $entry); }
            elseif (is_file($path) && !unlink($path)) { throw new RuntimeException('Cannot remove saved instance.'); }
        }
        foreach (scandir($dir) ?: [] as $filename) {
            if (!str_ends_with($filename, '.json')) { continue; }
            $entry = self::read($dir.'/'.$filename);
            if (!is_string($entry['url'] ?? null) || !self::validName($entry['name'] ?? null)) { continue; }
            if ($filename === 'saved-'.hash('sha256', $entry['url']).'.json') {
                try { $result['saved'][] = self::manual($entry['url'], $entry['name']); } catch (RuntimeException) {}
                continue;
            }
            $id = $entry['id'] ?? null;
            if (!is_string($id) || !preg_match(self::UUID, $id) || $filename !== $id.'.json'
                || !is_string($entry['bind'] ?? null) || !is_int($entry['port'] ?? null)) { continue; }
            $file = $dir.'/'.$id.'.lock';
            if (is_link($file) || !is_file($file) || !($lease = @fopen($file, 'rb'))) { continue; }
            $locked = flock($lease, LOCK_SH | LOCK_NB, $wouldBlock);
            fclose($lease);
            if ($locked || !$wouldBlock) { continue; }
            try {
                $result['local'][] = self::describe($id, $entry['name'], $entry['bind'], $entry['port'], str_starts_with($entry['url'], 'https://'));
            } catch (RuntimeException) {}
        }
        if (($options['lan'] ?? false) === true) { $result['lan'] = DiscoveryLan::collect(); }
        return $result;
    }
}

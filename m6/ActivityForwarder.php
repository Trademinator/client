<?php

declare(strict_types=1);

namespace Trademinator\Client\M6;

use InvalidArgumentException;
use Throwable;
use Trademinator\Client\M1\EventRecord;

/** Best-effort summaries only. Never forward the raw payload, account IDs or exception text. */
final class ActivityForwarder
{
    private const PRIORITY = ['debug' => 7, 'info' => 6, 'notice' => 5, 'success' => 5, 'warning' => 4, 'error' => 3, 'critical' => 2];
    private readonly string $native;
    private readonly array $remote;
    private array $sockets = [];
    private array $retryAfter = [];

    public function __construct(array $settings)
    {
        self::validateSettings($settings);
        $this->native = $settings['native_log'] ?? '';
        $this->remote = $settings['remote_syslog'] ?? [];
    }

    public static function validateSettings(array $settings): void
    {
        $settings += ['native_log' => '', 'remote_syslog' => []];
        $native = $settings['native_log'];
        if (!is_string($native) || ($native !== '' && !isset(EventRecord::LEVELS[$native]))) {
            throw new InvalidArgumentException('native_log requires a severity or an empty string.');
        }
        $targets = $settings['remote_syslog'];
        if (!is_array($targets) || !array_is_list($targets) || count($targets) > 16) {
            throw new InvalidArgumentException('remote_syslog supports up to 16 receivers.');
        }
        $seen = [];
        foreach ($targets as $target) {
            if (!is_array($target) || array_diff_key($target, ['url' => true, 'level' => true])
                || !is_string($target['url'] ?? null) || strlen($target['url']) > 80
                || !preg_match('~^udp://(?:([0-9.]+)|\[([a-fA-F0-9:]+)\]):([1-9][0-9]{0,4})$~D', $target['url'], $parts)
                || !filter_var($parts[1] ?: $parts[2], FILTER_VALIDATE_IP)
                || (int)$parts[3] > 65535 || isset($seen[$target['url']])) {
                throw new InvalidArgumentException('Use a distinct udp://IP:port syslog receiver with a literal IP address.');
            }
            if (array_key_exists('level', $target) && (!is_string($target['level']) || !isset(EventRecord::LEVELS[$target['level']]))) {
                throw new InvalidArgumentException('Invalid remote syslog severity.');
            }
            $seen[$target['url']] = true;
        }
    }

    public function publish(array $entry, string $logLevel): void
    {
        if ($this->native === '' && !$this->remote) { return; }
        $level = $entry['level'];
        $rank = EventRecord::LEVELS[$level];
        $priority = self::PRIORITY[$level];
        $summary = json_encode([
            'level' => $level, 'event' => $entry['event'],
            'exchange' => EventRecord::safeText($entry['exchange'] ?? '', 64),
            'market' => EventRecord::safeText($entry['market'] ?? '', 64),
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        if ($this->native !== '' && $rank >= EventRecord::LEVELS[$this->native]) {
            if (PHP_OS_FAMILY === 'Windows') {
                // PHP uses the Windows Application event log for this platform.
                try {
                    if (@openlog('Trademinator', LOG_PID, LOG_USER)) { @syslog($priority, $summary); @closelog(); }
                } catch (Throwable) { /* An optional sink must not stop the daemon. */ }
            } else {
                $path = PHP_OS_FAMILY === 'Darwin' ? '/var/run/syslog' : '/dev/log';
                $this->datagram('udg://'.$path, '<'.(8 + $priority).'>Trademinator['.getmypid().']: '.$summary);
            }
        }
        foreach ($this->remote as $target) {
            if ($rank < EventRecord::LEVELS[$target['level'] ?? $logLevel]) { continue; }
            $this->datagram($target['url'], '<'.(8 + $priority).'>1 '.$entry['at'].' - Trademinator '.getmypid().' - - '.$summary);
        }
    }

    /** A full or missing receiver drops an event. No DNS, retries in-line or unbounded queues. */
    private function datagram(string $url, string $data): void
    {
        $now = hrtime(true) / 1e9;
        if (($this->retryAfter[$url] ?? 0) > $now) { return; }
        try {
            if (!isset($this->sockets[$url])) {
                $socket = @stream_socket_client($url, $errno, $error, 0, STREAM_CLIENT_CONNECT);
                if ($socket && @stream_set_blocking($socket, false)) { $this->sockets[$url] = $socket; }
            }
            if (isset($this->sockets[$url]) && @fwrite($this->sockets[$url], $data) === strlen($data)) { return; }
        } catch (Throwable) { /* Back off on a failed stream or disabled transport. */ }
        unset($this->sockets[$url]);
        $this->retryAfter[$url] = $now + 5;
    }
}

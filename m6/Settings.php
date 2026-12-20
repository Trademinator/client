<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use InvalidArgumentException;
use Trademinator\Client\M1\{EventRecord, Paths};

final class Settings
{
    public static function web(mixed $values, ?string $base): array
    {
        $defaults = [
            'enabled' => true, 'name' => '', 'bind' => '127.0.0.1', 'port' => 0, 'tls' => [],
            'advertise' => false, 'locale' => 'en', 'socket_budget' => 64, 'chart_cache_mb'=>512, 'reporting_timezone'=>null,
        ];
        if (!is_array($values) || array_diff_key($values, $defaults)) {
            throw new InvalidArgumentException('Invalid web_ui option.');
        }
        $s = $values + $defaults;
        if ($s['reporting_timezone']!==null && (!is_string($s['reporting_timezone'])
            || !in_array($s['reporting_timezone'],\DateTimeZone::listIdentifiers(),true))) {
            throw new InvalidArgumentException('Invalid web_ui.reporting_timezone.');
        }
        if ($s['bind'] === 'localhost') { $s['bind'] = '127.0.0.1'; }
        if ($s['port'] === 'auto') { $s['port'] = 0; }
        if (!is_int($s['chart_cache_mb']) || $s['chart_cache_mb']<4 || $s['chart_cache_mb']>16384
            || !is_bool($s['enabled']) || !is_bool($s['advertise'])
            || ($s['name'] !== '' && !Instances::validName($s['name']))
            || !is_int($s['port']) || $s['port'] < 0 || $s['port'] > 65535
            || !is_string($s['bind']) || !filter_var($s['bind'], FILTER_VALIDATE_IP)
            || !is_int($s['socket_budget']) || $s['socket_budget'] < 1 || $s['socket_budget'] > 512
            || !is_string($s['locale']) || !is_array($s['tls']) || array_diff(array_keys($s['tls']), ['local_cert','local_pk'])) {
            throw new InvalidArgumentException('Invalid web_ui settings.');
        }
        $s['locale'] = Languages::locale($s['locale']);
        foreach ($s['tls'] as $key => $path) {
            if (!is_string($path)) { throw new InvalidArgumentException('Expected a local TLS file.'); }
            $s['tls'][$key] = Paths::absolute($path, $base);
        }
        if (($s['tls'] || !in_array($s['bind'], ['127.0.0.1', '::1'], true)) && empty($s['tls']['local_cert'])) {
            throw new InvalidArgumentException('LAN access requires a TLS certificate.');
        }
        if ($s['advertise'] && (!DiscoveryLan::privateAddress($s['bind']) || !$s['tls'])) {
            throw new InvalidArgumentException('LAN discovery requires TLS and a private IPv4 address.');
        }
        return $s;
    }

    public static function logging(mixed $values): array
    {
        $defaults = [
            'console_level' => 'debug', 'web_level' => 'debug', 'native_log' => '', 'remote_syslog' => [],
            'retention_days' => LogArchive::DAYS, 'max_bytes' => 2147483648,
        ];
        if (!is_array($values) || array_diff_key($values, $defaults)) {
            throw new InvalidArgumentException('Invalid logging option.');
        }
        $s = $values + $defaults;
        foreach (['console_level','web_level'] as $key) {
            if (!is_string($s[$key]) || !isset(EventRecord::LEVELS[$s[$key]])) {
                throw new InvalidArgumentException('Unknown logging severity.');
            }
        }
        if (!is_int($s['max_bytes']) || $s['max_bytes'] < 4096 || !is_array($s['retention_days'])
            || array_diff_key($s['retention_days'], LogArchive::DAYS)) {
            throw new InvalidArgumentException('Invalid logging retention settings.');
        }
        $s['retention_days'] += LogArchive::DAYS;
        foreach ($s['retention_days'] as $days) {
            if (!is_int($days) || $days < 1 || $days > 3650) { throw new InvalidArgumentException('Invalid log retention days.'); }
        }
        Activity::validateSettings($s);
        return $s;
    }

    public static function directory(string $data): string
    {
        $path = $data.'/m6';
        if (is_link($path) || (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path))
            || (PHP_OS_FAMILY !== 'Windows' && !chmod($path, 0700))) {
            throw new \RuntimeException('Cannot open private Web UI state directory.');
        }
        return $path;
    }
}

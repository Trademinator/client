<?php

declare(strict_types=1);

namespace Trademinator\Client\M6;

use InvalidArgumentException;
use Trademinator\Client\M1\EventRecord;

/** Only M1 Daemon::log owns the on-disk log. Replaying it never forwards an event. */
final class Activity
{
    private readonly string $logDir;
    private readonly int $keep;
    private readonly int $minimum;
    private readonly ActivityForwarder $forwarder;

    public function __construct(string $dir, array $settings = [])
    {
        $this->logDir = $settings['log_dir'] ?? dirname($dir).'/logs';
        $this->keep = min(100, max(1, $settings['log_keep'] ?? 5));
        $this->minimum = EventRecord::LEVELS[$settings['web_level'] ?? 'debug'];
        $this->forwarder = new ActivityForwarder($settings);
    }

    public static function validateSettings(array $settings): void
    {
        ActivityForwarder::validateSettings($settings);
    }

    public function record(array $event, string $logLevel = 'info'): array
    {
        $entry = self::entry($event);
        $this->forwarder->publish($entry, $logLevel);
        return $entry;
    }

    /** Whitelist the envelope. Apply today's redaction policy to older files too. */
    private static function entry(array $event): array
    {
        if (!is_string($event['level'] ?? null) || !isset(EventRecord::LEVELS[$event['level']])
            || !is_string($event['event'] ?? null) || !is_array($event['context'] ?? null)
            || !is_string($event['message'] ?? null) || !is_string($event['run_id'] ?? null)
            || !is_string($event['at'] ?? null) || !preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/D', $event['at'])) {
            throw new InvalidArgumentException('Invalid activity entry.');
        }
        $entry = EventRecord::create($event['level'], $event['event'], $event['context'], $event['run_id'], $event['message']);
        $entry['at'] = $event['at'];
        $entry['severity'] = $entry['level'];
        $context = $entry['context'];
        $exchange = $context['exchange'] ?? $context['source_exchange'] ?? $context['execution_exchange'] ?? null;
        $market = $context['symbol'] ?? $context['market'] ?? $context['request']['symbol'] ?? null;
        $entry['exchange'] = is_string($exchange) ? $exchange : null;
        $entry['market'] = is_string($market) ? $market : null;
        return $entry;
    }

    public static function filters(array $filters): array
    {
        $defaults = ['severity' => '', 'exchange' => '', 'market' => '', 'event' => '', 'search' => '', 'limit' => 100];
        if (array_diff_key($filters, $defaults)) { throw new InvalidArgumentException('Unknown activity filter.'); }
        $filters += $defaults;
        foreach (['severity', 'exchange', 'market', 'event', 'search'] as $key) {
            if (!is_string($filters[$key]) || strlen($filters[$key]) > 128) {
                throw new InvalidArgumentException('Expected a short activity filter.');
            }
            $filters[$key] = trim($filters[$key]);
        }
        $filters['severity'] = strtolower($filters['severity']);
        if ($filters['severity'] !== '' && !isset(EventRecord::LEVELS[$filters['severity']])) {
            throw new InvalidArgumentException('Unknown activity severity.');
        }
        if (!is_int($filters['limit']) || $filters['limit'] < 1 || $filters['limit'] > 500) {
            throw new InvalidArgumentException('Activity limit must be between 1 and 500.');
        }
        return $filters;
    }

    /** Exact severity, exchange and market. Event and free text are literal substrings. */
    public static function matches(array $event, array $filters): bool
    {
        foreach (['severity', 'market'] as $key) {
            if (($filters[$key] ?? '') !== '' && strcasecmp($event[$key] ?? '', $filters[$key]) !== 0) { return false; }
        }
        if (($filters['exchange'] ?? '') !== '') {
            $found = false;
            foreach ([$event['exchange'] ?? null, $event['context']['source_exchange'] ?? null, $event['context']['execution_exchange'] ?? null] as $exchange) {
                if (is_string($exchange) && strcasecmp($exchange, $filters['exchange']) === 0) { $found = true; break; }
            }
            if (!$found) { return false; }
        }
        if (($filters['event'] ?? '') !== '' && stripos($event['event'], $filters['event']) === false) { return false; }
        if (($filters['search'] ?? '') === '') { return true; }
        $text = $event['event'].' '.$event['message'].' '.json_encode($event['context'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        return mb_stripos($text, $filters['search'], 0, 'UTF-8') !== false;
    }

    /** Most recent matches in chronological order, bounded for the socket and the daemon tick. */
    public function history(array $filters = [], int $remaining = 196608): array
    {
        $filters = self::filters($filters);
        $events = [];
        $scanned = 0;
        foreach ($this->lines() as $line) {
            if (++$scanned > 1024) { break; }
            $row = json_decode($line, true, 16);
            if (!is_array($row) || ($row['schema_version'] ?? null) !== 1 || !is_string($row['level'] ?? null)
                || (EventRecord::LEVELS[$row['level']] ?? -1) < $this->minimum) { continue; }
            try { $entry = self::entry($row); }
            catch (InvalidArgumentException) { continue; }
            if (!self::matches($entry, $filters)) { continue; }
            $remaining -= strlen(json_encode($entry, JSON_THROW_ON_ERROR)) + 1;
            if ($remaining < 0) { break; }
            $events[] = $entry;
            if (count($events) >= $filters['limit']) { break; }
        }
        return array_reverse($events);
    }

    /** Walk backwards across rotations. Ignore partial writes, torn lines and symlinks. */
    private function lines(): \Generator
    {
        if (is_link($this->logDir)) { return; }
        $budget = 524288;
        for ($i = 0; $i <= $this->keep && $budget > 0; $i++) {
            $path = $this->logDir.'/client.jsonl'.($i === 0 ? '' : '.'.$i);
            clearstatcache(true, $path);
            if (is_link($path) || !is_file($path)) { continue; }
            $stream = @fopen($path, 'rb');
            if (!$stream) { continue; }
            try {
                $offset = fstat($stream)['size'] ?? 0;
                $partial = '';
                $first = true;
                while ($offset > 0 && $budget > 0) {
                    $size = min($offset, $budget, 32768);
                    $offset -= $size;
                    $budget -= $size;
                    if (fseek($stream, $offset) !== 0) { break; }
                    $chunk = fread($stream, $size);
                    if ($chunk === false || strlen($chunk) !== $size) { break; }
                    if ($first && !str_contains($chunk, "\n")) { continue; }
                    $lines = explode("\n", $chunk.$partial);
                    if ($first) { array_pop($lines); $first = false; }
                    $partial = $offset > 0 ? array_shift($lines) ?? '' : '';
                    while (($line = array_pop($lines)) !== null) {
                        if ($line !== '') { yield $line; }
                    }
                }
            } finally { fclose($stream); }
        }
    }
}

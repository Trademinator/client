<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use Closure;
use RuntimeException;

/**
 * Fixed-range account history over the CCXT reader. Empty intervals advance the
 * range, never finish it. Raw full pages are split at exact nanosecond boundaries.
 * Parent responses are evidence to re-find, not additional financial records.
 */
final class CryptocomHistory
{
    public const WINDOW_MS = 23 * 60 * 60 * 1000;
    public const FUNDING_WINDOW_MS = 89 * 86400000;
    public const RETENTION_MS = 180 * 86400000;
    private array $stats = [];
    private array $completed = [];
    private readonly array $scope;

    public function __construct(private readonly Closure $read, private readonly int $limit,
        private readonly int $maxPages, private readonly ?int $prefixUntil=null, private readonly bool $externalBudget=false)
    {
        if ($limit < 1 || $limit > 1000 || $maxPages < 1 || $maxPages > 10000) {
            throw new RuntimeException('Invalid Crypto.com history budget.');
        }
    }

    public static function requireCoverage(int $since, int $until): void
    {
        // Nanoseconds must remain exact on every supported PHP platform.
        if (PHP_INT_SIZE < 8 || $since < 0 || $until <= 0 || $since >= $until
            || $until > intdiv(PHP_INT_MAX, 1000000)) {
            throw new RuntimeException('Invalid Crypto.com history scope.');
        }
        $oldest = max(1, $until - self::RETENTION_MS);
        if ($since < $oldest) { throw new HistoryCoverageError($since, $oldest, $until); }
    }

    /** M5 must consume the certificate for this fresh snapshot and original boundary. */
    public static function requireSnapshot(array $batch, array $context): void
    {
        $since = $context['transfer_since_ms'] ?? $context['since_ms'] ?? null;
        $coverage = $batch['cryptocom_history_coverage'] ?? [];
        if (!is_int($since) || !is_array($coverage) || ($coverage['complete'] ?? null) !== true
            || ($coverage['requested_since_ms'] ?? null) !== $since
            || ($coverage['captured_since_ms'] ?? null) !== $since
            || !is_int($batch['started_at_ms'] ?? null) || !is_int($batch['at_ms'] ?? null)
            || $batch['at_ms'] < $batch['started_at_ms']
            || ($coverage['captured_until_ms'] ?? null) !== $batch['started_at_ms'] + 1
            || ($batch['cryptocom_trade_ledger_verified'] ?? null) !== true
            || ($batch['cryptocom_funding_effects_verified'] ?? null) !== true) {
            throw new RuntimeException('Crypto.com requires complete bounded history and verified ledger effects.');
        }
        self::requireCoverage($since, $coverage['captured_until_ms']);
    }

    /** @return list<array{id:string,timestamp_ns:string,timestamp:int,data:array}> */
    public function collect(string $kind, int $since, int $until): array
    {
        self::requireCoverage($since, $until);
        if (!in_array($kind, ['trades', 'ledger', 'deposits', 'withdrawals'], true)
            || isset($this->stats[$kind])) {
            throw new RuntimeException('Invalid Crypto.com history source.');
        }
        if (!isset($this->scope)) { $this->scope = [$since, $until]; }
        elseif ($this->scope !== [$since, $until]) {
            throw new RuntimeException('Invalid Crypto.com history scope.');
        }
        $this->stats[$kind] = ['requests' => 0, 'windows' => 0, 'splits' => 0, 'records' => 0];
        $rows = in_array($kind, ['deposits', 'withdrawals'], true)
            ? $this->funding($kind, $since, $until) : $this->timed($kind, $since, $until);
        $this->stats[$kind]['records'] = count($rows);
        $this->completed[$kind] = true;
        usort($rows, static fn ($a, $b) => bccomp($a['timestamp_ns'], $b['timestamp_ns'], 0)
            ?: strcmp($a['id'], $b['id']));
        return $rows;
    }

    private function page(string $kind, string $from, string $to, int $limit, int $page = 0): array
    {
        if (!$this->externalBudget && $this->stats[$kind]['requests'] >= $this->maxPages) {
            throw new RuntimeException('Crypto.com history page budget exhausted; history is incomplete.');
        }
        ++$this->stats[$kind]['requests'];
        $result = ($this->read)('cryptocom_history_page', [$kind, $from, $to, $limit, $page], [
            'phase' => 'cryptocom_'.$kind,
            'page' => $this->stats[$kind]['requests'], 'limit' => $limit,
            'window' => $this->stats[$kind]['windows'],
            'pagination_mode' => in_array($kind, ['deposits', 'withdrawals'], true) ? 'page' : 'bounded_time',
            'since_ms' => (int)bcdiv($from, '1000000', 0),
            'until_ms' => (int)bcdiv($to, '1000000', 0),
            'cursor_present' => false,
        ]);
        if (!is_array($result) || !is_array($result['rows'] ?? null) || !array_is_list($result['rows'])
            || !is_int($result['count'] ?? null) || $result['count'] !== count($result['rows'])
            || $result['count'] > $limit) {
            throw new RuntimeException('Invalid Crypto.com history page.');
        }
        $seen = [];
        foreach ($result['rows'] as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null) || $row['id'] === ''
                || !is_string($row['timestamp_ns'] ?? null)
                || !preg_match('/^(?:0|[1-9][0-9]{0,18})$/D', $row['timestamp_ns'])
                || !is_int($row['timestamp'] ?? null) || !is_array($row['data'] ?? null)
                || bccomp($row['timestamp_ns'], (string)PHP_INT_MAX, 0) > 0
                || bcdiv($row['timestamp_ns'], '1000000', 0) !== (string)$row['timestamp']
                || isset($seen[$row['id']])) {
                throw new RuntimeException('Invalid Crypto.com history identity or timestamp.');
            }
            $seen[$row['id']] = true;
        }
        return $result['rows'];
    }

    private function timed(string $kind, int $since, int $until): array
    {
        $limit = min($this->limit, 100);
        $seen = new RecordIndex();$leaves=new RecordIndex();
        for ($start = $since; $start < $until; $start = $end) {
            $end = min($until, $start + self::WINDOW_MS);
            if($this->prefixUntil!==null && $start<$this->prefixUntil){$end=min($end,$this->prefixUntil);}
            ++$this->stats[$kind]['windows'];
            $stack = [[bcmul((string)$start, '1000000', 0), bcmul((string)$end, '1000000', 0)]];
            while ($stack !== []) {
                [$from, $to] = array_pop($stack);
                $rows = $this->page($kind, $from, $to, $limit);
                foreach ($rows as $row) {
                    if (bccomp($row['timestamp_ns'], $from, 0) < 0 || bccomp($row['timestamp_ns'], $to, 0) >= 0) {
                        throw new RuntimeException('Crypto.com returned history outside the requested interval.');
                    }
                    if (isset($seen[$row['id']]) && $seen[$row['id']] !== $row) {
                        throw new RuntimeException('Conflicting Crypto.com history identity.');
                    }
                    $seen[$row['id']] = $row;
                }
                if (count($rows) < $limit) {
                    foreach ($rows as $row) {
                        if (isset($leaves[$row['id']])) {
                            throw new RuntimeException('Crypto.com history repeated an identity across disjoint intervals.');
                        }
                        $leaves[$row['id']] = $row;
                    }
                    continue;
                }
                $span = bcsub($to, $from, 0);
                if (bccomp($span, '1', 0) <= 0) {
                    throw new RuntimeException('Crypto.com history timestamp is saturated; history is incomplete.');
                }
                $mid = bcadd($from, bcdiv($span, '2', 0), 0);
                ++$this->stats[$kind]['splits'];
                // Depth first, chronologically. [from,mid) and [mid,to) have no gap.
                $stack[] = [$mid, $to];
                $stack[] = [$from, $mid];
            }
        }
        if (count($leaves) !== count($seen)) {
            throw new RuntimeException('Crypto.com history changed while subdividing a full interval.');
        }
        return iterator_to_array($leaves,false);
    }

    private function funding(string $kind, int $since, int $until): array
    {
        $limit = min($this->limit, 200);
        $seen = new RecordIndex();
        for ($start = $since; $start < $until; $start = $end) {
            $end = min($until, $start + self::FUNDING_WINDOW_MS);
            // Funding docs do not settle endpoint inclusivity. Overlap a full
            // millisecond on the left and filter only after counting raw rows.
            $lower = max(0, $start - 1);
            ++$this->stats[$kind]['windows'];
            $inWindow = new RecordIndex();
            for ($page = 0; ; ++$page) {
                $rows = $this->page($kind, bcmul((string)$lower, '1000000', 0),
                    bcmul((string)$end, '1000000', 0), $limit, $page);
                foreach ($rows as $row) {
                    $time = $row['timestamp'];
                    if ($time < $lower || $time > $end) {
                        throw new RuntimeException('Crypto.com returned history outside the requested interval.');
                    }
                    if (isset($inWindow[$row['id']])) {
                        throw new RuntimeException('Crypto.com funding pagination repeated an identity.');
                    }
                    $inWindow[$row['id']] = true;
                    if (isset($seen[$row['id']]) && ($seen[$row['id']] !== $row || $time > $start)) {
                        throw new RuntimeException('Conflicting Crypto.com history identity.');
                    }
                    if ($time >= $since && $time < $until) { $seen[$row['id']] = $row; }
                }
                if (count($rows) < $limit) { break; }
            }
        }
        return iterator_to_array($seen,false);
    }

    public function report(int $since, int $until): array
    {
        self::requireCoverage($since, $until);
        // A report can certify only the immutable range actually traversed by
        // this collector. It cannot relabel four narrower or unrelated scans.
        if (!isset($this->scope) || $this->scope !== [$since, $until]) {
            throw new RuntimeException('Invalid Crypto.com history scope.');
        }
        return ['complete' => count($this->completed) === 4,
            'requested_since_ms' => $since, 'captured_since_ms' => $since, 'captured_until_ms' => $until,
            'retention_policy' => 'conservative_180_days_within_published_six_months',
            'window_ms' => self::WINDOW_MS, 'sources' => $this->stats];
    }
}

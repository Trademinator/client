<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
require_once __DIR__.'/fixtures/ccxt-offline-transport.php';

use Trademinator\Client\M3\{CryptocomHistory,CryptocomReadClient,HistoryCoverageError,Normalize};
use function React\Async\await;
use function React\Promise\resolve;

$checks = 0;
function check(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException($message); }
    ++$checks;
    echo 'PASS '.$message.PHP_EOL;
}
function refuses(callable $fn, string $message, ?string $contains = null, ?string $class = null): Throwable
{
    try { $fn(); }
    catch (Throwable $error) {
        check(($contains === null || str_contains($error->getMessage(), $contains))
            && ($class === null || $error instanceof $class), $message.' ('.get_class($error).')');
        return $error;
    }
    throw new RuntimeException($message.' unexpectedly succeeded.');
}
function cryptoNs(int $milliseconds, int $remainder = 0): string
{
    return bcadd(bcmul((string)$milliseconds, '1000000', 0), (string)$remainder, 0);
}
function cryptoRow(string $id, string $nanoseconds, array $data = []): array
{
    return ['id' => $id, 'timestamp_ns' => $nanoseconds,
        'timestamp' => (int)bcdiv($nanoseconds, '1000000', 0),
        'data' => $data === [] ? ['id' => $id, 'amount' => '1'] : $data];
}
function cryptoPage(array $rows): array
{
    return ['rows' => array_values($rows), 'count' => count($rows)];
}
/**
 * An independent, descending exchange fixture. Timed reads use [from,to);
 * funding reads include both millisecond endpoints and support page numbers.
 * Every request is retained so tests can establish the actual covered range.
 */
function cryptoHistoryReader(array $dataset, array &$calls, ?Closure $rewrite = null): Closure
{
    return static function (string $method, array $args, array $context) use ($dataset, &$calls, $rewrite): array {
        if ($method !== 'cryptocom_history_page' || count($args) !== 5) {
            throw new RuntimeException('Unexpected offline history request.');
        }
        [$kind, $from, $to, $limit, $page] = $args;
        $call = ['method' => $method, 'args' => $args, 'context' => $context];
        $calls[] = $call;
        $funding = in_array($kind, ['deposits', 'withdrawals'], true);
        $rows = array_values(array_filter($dataset, static fn (array $row): bool =>
            bccomp($row['timestamp_ns'], $from, 0) >= 0
            && ($funding ? bccomp($row['timestamp_ns'], $to, 0) <= 0
                : bccomp($row['timestamp_ns'], $to, 0) < 0)));
        usort($rows, static fn (array $a, array $b): int =>
            bccomp($b['timestamp_ns'], $a['timestamp_ns'], 0) ?: strcmp($b['id'], $a['id']));
        $rows = array_slice($rows, $funding ? $page * $limit : 0, $limit);
        if ($rewrite !== null) { $rows = $rewrite($rows, $call, count($calls)); }
        return cryptoPage($rows);
    };
}

$base = 1740000000000;
$window = CryptocomHistory::WINDOW_MS;
$fundingWindow = CryptocomHistory::FUNDING_WINDOW_MS;

// Fixed coverage is independent of whether any earlier interval contains rows.
$calls = [];
$late = cryptoRow('after-two-empty-windows', cryptoNs($base + 2 * $window + 1));
$history = new CryptocomHistory(cryptoHistoryReader([$late], $calls), 1000, 20);
$rows = $history->collect('trades', $base, $base + 2 * $window + 123);
check(count($rows) === 1 && $rows[0]['id'] === $late['id'] && count($calls) === 3,
    'empty 23-hour windows advance until the fixed end and retain later history');
$expectedStart = cryptoNs($base);
foreach ($calls as $index => $call) {
    [, $from, $to, $limit, $page] = $call['args'];
    check($from === $expectedStart
        && bccomp(bcsub($to, $from, 0), cryptoNs($window), 0) <= 0
        && $limit === 100 && $page === 0
        && $call['context']['pagination_mode'] === 'bounded_time'
        && $call['context']['window'] === $index + 1,
        'timed interval '.($index + 1).' is contiguous, bounded, and capped at 100 raw rows');
    $expectedStart = $to;
}
check($expectedStart === cryptoNs($base + 2 * $window + 123),
    'timed coverage reaches the exact exclusive millisecond boundary');
check($history->report($base, $base + 2 * $window + 123)['complete'] === false,
    'one completed source does not certify all account-history sources');
refuses(fn () => $history->collect('trades', $base, $base + 1),
    'a source cannot be silently collected twice', 'Invalid Crypto.com history source');

// The parent is a saturated sample. Children must independently recover it and
// may expose additional rows that were not present in that sample.
$dataset = [];
for ($i = 0; $i < 150; ++$i) {
    $dataset[] = cryptoRow(sprintf('split-%03d', $i), cryptoNs($base + $i * 2, 17));
}
$calls = [];
$history = new CryptocomHistory(cryptoHistoryReader($dataset, $calls), 1000, 20);
$rows = $history->collect('trades', $base, $base + 300);
check(count($rows) === 150 && count(array_unique(array_column($rows, 'id'))) === 150
    && count($calls) === 3 && $calls[0]['args'][3] === 100,
    'a full 100-row parent is subdivided and all 150 raw identities are recovered once');
check($calls[1]['args'][1] === $calls[0]['args'][1]
    && $calls[1]['args'][2] === $calls[2]['args'][1]
    && $calls[2]['args'][2] === $calls[0]['args'][2]
    && $rows[0]['id'] === 'split-000' && $rows[149]['id'] === 'split-149',
    'nanosecond child intervals partition the parent without gaps and output is chronological');
check($history->report($base, $base + 300)['sources']['trades'] ===
    ['requests' => 3, 'windows' => 1, 'splits' => 1, 'records' => 150],
    'coverage statistics count raw requests, splits, and unique verified leaves');

$sameMillisecond = [];
for ($i = 0; $i < 150; ++$i) {
    $sameMillisecond[] = cryptoRow(sprintf('same-ms-%03d', $i), cryptoNs($base, 100 + $i));
}
$calls = [];
$rows = (new CryptocomHistory(cryptoHistoryReader($sameMillisecond, $calls), 100, 100))
    ->collect('trades', $base, $base + 1);
check(count($rows) === 150 && count(array_unique(array_column($rows, 'timestamp'))) === 1
    && count(array_unique(array_column($rows, 'timestamp_ns'))) === 150,
    'distinct nanosecond trades in one millisecond survive saturated-page subdivision');

$parentRows = [];
for ($i = 0; $i < 100; ++$i) {
    $parentRows[] = cryptoRow(sprintf('parent-%03d', $i), cryptoNs($base + ($i < 50 ? 0 : 1), $i + 10));
}
foreach (['disappeared', 'changed'] as $change) {
    $calls = [];
    $reader = cryptoHistoryReader($parentRows, $calls,
        static function (array $rows, array $call, int $number) use ($change): array {
            if ($number === 1) { return $rows; }
            $result = [];
            foreach ($rows as $row) {
                if ($row['id'] === 'parent-000') {
                    if ($change === 'disappeared') { continue; }
                    $row['data']['amount'] = '2';
                }
                $result[] = $row;
            }
            return $result;
        });
    refuses(fn () => (new CryptocomHistory($reader, 100, 10))->collect('trades', $base, $base + 2),
        'a '.$change.' parent record invalidates the subdivided history',
        $change === 'disappeared' ? 'changed while subdividing' : 'Conflicting Crypto.com history identity');
}

$collisions = [];
for ($i = 0; $i < 100; ++$i) {
    $collisions[] = cryptoRow('collision-'.$i, cryptoNs($base, 123456));
}
$calls = [];
$reader = cryptoHistoryReader($collisions, $calls);
refuses(fn () => (new CryptocomHistory($reader, 100, 100))
    ->collect('trades', $base, $base + 1),
    'a saturated single nanosecond fails closed instead of losing colliding records',
    'timestamp is saturated');
$last = $calls[array_key_last($calls)]['args'];
check(bcsub($last[2], $last[1], 0) === '1',
    'saturation is diagnosed at an exact one-nanosecond interval');

$calls = [];
$reader = cryptoHistoryReader($dataset, $calls);
refuses(fn () => (new CryptocomHistory($reader, 100, 1))
    ->collect('trades', $base, $base + 300),
    'a subdivision request beyond the page budget rejects incomplete coverage', 'page budget exhausted');
check(count($calls) === 1, 'the request budget is enforced before another callback executes');
$calls = [];
$reader = cryptoHistoryReader([], $calls);
refuses(fn () => (new CryptocomHistory($reader, 100, 1))
    ->collect('ledger', $base, $base + $window + 1),
    'empty responses do not bypass the total request budget', 'page budget exhausted');

// Invalid response envelopes must never masquerade as a successful empty page.
$valid = cryptoRow('valid', cryptoNs($base, 10));
$badPages = [
    'missing rows' => ['count' => 0],
    'missing raw count' => ['rows' => []],
    'non-list rows' => ['rows' => ['row' => $valid], 'count' => 1],
    'string raw count' => ['rows' => [], 'count' => '0'],
    'raw count mismatch' => ['rows' => [$valid], 'count' => 0],
    'duplicate IDs within one page' => ['rows' => [$valid, $valid], 'count' => 2],
];
foreach ($badPages as $label => $response) {
    refuses(fn () => (new CryptocomHistory(static fn () => $response, 100, 10))
        ->collect('trades', $base, $base + 1),
        $label.' is rejected rather than treated as empty history', 'Invalid Crypto.com history');
}
$tooMany = [];
for ($i = 0; $i < 101; ++$i) { $tooMany[] = cryptoRow('too-many-'.$i, cryptoNs($base, $i)); }
refuses(fn () => (new CryptocomHistory(static fn () => cryptoPage($tooMany), 100, 10))
    ->collect('trades', $base, $base + 1),
    'an endpoint returning more than the requested raw limit is rejected', 'Invalid Crypto.com history page');
$invalidRows = [
    'empty identity' => array_replace($valid, ['id' => '']),
    'numeric identity' => array_replace($valid, ['id' => 123]),
    'nanoseconds coerced to float' => array_replace($valid, ['timestamp_ns' => (float)$valid['timestamp_ns']]),
    'noncanonical nanoseconds' => array_replace($valid, ['timestamp_ns' => '0'.$valid['timestamp_ns']]),
    'inconsistent millisecond timestamp' => array_replace($valid, ['timestamp' => $base + 1]),
    'missing normalized payload' => array_replace($valid, ['data' => null]),
];
foreach ($invalidRows as $label => $row) {
    refuses(fn () => (new CryptocomHistory(static fn () => cryptoPage([$row]), 100, 10))
        ->collect('trades', $base, $base + 1),
        $label.' cannot enter a history result', 'Invalid Crypto.com history identity or timestamp');
}
foreach ([cryptoNs($base - 1, 999999), cryptoNs($base + 1)] as $outside) {
    refuses(fn () => (new CryptocomHistory(static fn () => cryptoPage([cryptoRow('outside', $outside)]), 100, 10))
        ->collect('ledger', $base, $base + 1),
        'timed history rejects a row outside its half-open query interval', 'outside the requested interval');
}
$movedCalls = 0;
$moved = static function (string $method, array $args) use (&$movedCalls): array {
    ++$movedCalls;
    return cryptoPage([cryptoRow('reused-identity', bcadd($args[1], '1', 0))]);
};
refuses(fn () => (new CryptocomHistory($moved, 100, 10))
    ->collect('ledger', $base, $base + $window + 1),
    'the same identity moved to a disjoint window is rejected', 'Conflicting Crypto.com history identity');
check($movedCalls === 2, 'disjoint-window identity conflicts are detected on the second response');

// Funding's boundary contract is deliberately different: millisecond overlap
// with raw page counts, followed by a filter to the requested half-open scope.
$fundingEnd = $base + 2 * $fundingWindow + 86400000;
$fundingRows = [
    cryptoRow('before-scope', cryptoNs($base - 1)),
    cryptoRow('at-scope-start', cryptoNs($base)),
    cryptoRow('before-boundary', cryptoNs($base + $fundingWindow - 1)),
    cryptoRow('at-boundary', cryptoNs($base + $fundingWindow)),
    cryptoRow('after-boundary', cryptoNs($base + $fundingWindow + 1)),
    cryptoRow('before-scope-end', cryptoNs($fundingEnd - 1)),
    cryptoRow('at-exclusive-scope-end', cryptoNs($fundingEnd)),
];
$calls = [];
$rows = (new CryptocomHistory(cryptoHistoryReader($fundingRows, $calls), 1000, 20))
    ->collect('deposits', $base, $fundingEnd);
check(array_column($rows, 'id') === ['at-scope-start', 'before-boundary', 'at-boundary',
    'after-boundary', 'before-scope-end'],
    'funding overlaps deduplicate boundary rows while excluding both out-of-scope endpoints');
check(count($calls) === 3 && $calls[0]['args'][1] === cryptoNs($base - 1)
    && $calls[0]['args'][2] === cryptoNs($base + $fundingWindow)
    && $calls[1]['args'][1] === cryptoNs($base + $fundingWindow - 1)
    && $calls[1]['args'][2] === cryptoNs($base + 2 * $fundingWindow)
    && $calls[2]['args'][1] === cryptoNs($base + 2 * $fundingWindow - 1)
    && $calls[2]['args'][2] === cryptoNs($fundingEnd),
    'funding uses 89-day windows with an exact one-millisecond left overlap');
check(!array_filter($calls, static fn (array $call): bool =>
    $call['args'][3] !== 200 || $call['args'][4] !== 0 || $call['context']['pagination_mode'] !== 'page'),
    'funding requests cap raw page size at 200 and use explicit zero-based pages');

$pending = [];
for ($i = 0; $i < 200; ++$i) {
    $pending[] = cryptoRow('pending-'.$i, cryptoNs($base + 2 + $i),
        ['id' => 'pending-'.$i, 'status' => 'pending']);
}
$confirmed = cryptoRow('confirmed-after-pending-page', cryptoNs($base + 1),
    ['id' => 'confirmed-after-pending-page', 'status' => 'ok']);
$calls = [];
$rows = (new CryptocomHistory(cryptoHistoryReader([...$pending, $confirmed], $calls), 1000, 10))
    ->collect('withdrawals', $base, $base + 1000);
check(count($calls) === 2 && array_column(array_column($calls, 'args'), 4) === [0, 1]
    && count($rows) === 201
    && count(array_filter($rows, static fn (array $row): bool => $row['data']['status'] === 'ok')) === 1,
    'a full pending funding page advances by raw count and does not hide a later confirmed transfer');

$repeatedPage = [cryptoRow('repeat-a', cryptoNs($base)), cryptoRow('repeat-b', cryptoNs($base + 1))];
$calls = [];
$repeatReader = static function (string $method, array $args, array $context) use (&$calls, $repeatedPage): array {
    $calls[] = $args;
    return cryptoPage($repeatedPage);
};
refuses(fn () => (new CryptocomHistory($repeatReader, 2, 10))->collect('withdrawals', $base, $base + 10),
    'a repeated full funding page fails instead of looping or claiming completion',
    'funding pagination repeated an identity');
check(count($calls) === 2 && $calls[0][4] === 0 && $calls[1][4] === 1,
    'funding repetition is detected after advancing the explicit page number');
foreach ([cryptoNs($base - 2), cryptoNs($base + 11)] as $outside) {
    refuses(fn () => (new CryptocomHistory(static fn () => cryptoPage([cryptoRow('outside', $outside)]), 200, 10))
        ->collect('deposits', $base, $base + 10),
        'funding rejects a row beyond its allowed overlapping request interval', 'outside the requested interval');
}
$calls = [];
$boundary = cryptoRow('changing-funding-boundary', cryptoNs($base + $fundingWindow), ['amount' => '1']);
$changingFunding = cryptoHistoryReader([$boundary], $calls,
    static function (array $rows, array $call, int $number): array {
        if ($number > 1 && $rows !== []) { $rows[0]['data']['amount'] = '2'; }
        return $rows;
    });
refuses(fn () => (new CryptocomHistory($changingFunding, 200, 10))
    ->collect('deposits', $base, $base + $fundingWindow + 1),
    'funding overlap cannot silently replace a changed boundary record', 'Conflicting Crypto.com history identity');

// Retention is an explicit coverage failure, not a silently adjusted start.
$until = $base + CryptocomHistory::RETENTION_MS;
CryptocomHistory::requireCoverage($base, $until);
check(true, 'the exact conservative 180-day boundary is accepted');
foreach ([0, $base - 1] as $since) {
    $calls = [];
    $history = new CryptocomHistory(cryptoHistoryReader([], $calls), 100, 10);
    $error = refuses(fn () => $history->collect('trades', $since, $until),
        'unsupported history start '.$since.' is rejected before any read', null, HistoryCoverageError::class);
    check($calls === [] && $error->diagnostic['requested_since_ms'] === $since
        && $error->diagnostic['earliest_supported_since_ms'] === $base
        && $error->diagnostic['capture_until_ms'] === $until
        && $error->diagnostic['history_coverage_complete'] === false,
        'coverage diagnostics preserve the requested start and disclose the unsupported interval');
}
foreach ([[-1, $base], [$base + 1, $base], [0, 0],
    [$base, intdiv(PHP_INT_MAX, 1000000) + 1]] as [$since, $until]) {
    refuses(fn () => CryptocomHistory::requireCoverage($since, $until),
        'invalid or nanosecond-overflowing coverage bounds are rejected', 'Invalid Crypto.com history scope');
}
foreach ([[0, 10], [1001, 10], [100, 0], [100, 10001]] as [$limit, $pages]) {
    refuses(fn () => new CryptocomHistory(static fn () => cryptoPage([]), $limit, $pages),
        'invalid request or page budgets are rejected', 'Invalid Crypto.com history budget');
}
$calls = [];
$history = new CryptocomHistory(cryptoHistoryReader([], $calls), 100, 20);
foreach (['trades', 'ledger', 'deposits', 'withdrawals'] as $kind) {
    check($history->collect($kind, $base, $base + 1) === [], 'empty '.$kind.' source is independently covered');
}
$report = $history->report($base, $base + 1);
check($report['complete'] === true && $report['requested_since_ms'] === $base
    && $report['captured_since_ms'] === $base && $report['captured_until_ms'] === $base + 1
    && count($report['sources']) === 4 && count($calls) === 4,
    'all four successfully traversed sources produce a fixed, unchanged coverage report');

// A certificate is tied to one nonempty interval. Callers cannot combine
// sources from different cutoffs or relabel verified rows with a wider scope.
$calls = [];
$emptyScopeHistory = new CryptocomHistory(cryptoHistoryReader([], $calls), 100, 20);
refuses(fn () => $emptyScopeHistory->collect('trades', $base, $base),
    'a zero-width capture cannot certify an empty account', 'Invalid Crypto.com history scope');
check($calls === [], 'zero-width scope is refused before any exchange read');
foreach ([[$base + 1, $base + 10], [$base, $base + 11]] as [$changedSince, $changedUntil]) {
    $calls = [];
    $boundHistory = new CryptocomHistory(cryptoHistoryReader([], $calls), 100, 20);
    $boundHistory->collect('trades', $base, $base + 10);
    refuses(fn () => $boundHistory->collect('ledger', $changedSince, $changedUntil),
        'later sources cannot change the first source capture interval', 'Invalid Crypto.com history scope');
    check(count($calls) === 1, 'a mismatched source interval is rejected before another request');
}
$unstarted = new CryptocomHistory(static fn () => cryptoPage([]), 100, 20);
refuses(fn () => $unstarted->report($base, $base + 10),
    'report cannot assign coverage to a collector that has not started', 'Invalid Crypto.com history scope');
$calls = [];
$boundHistory = new CryptocomHistory(cryptoHistoryReader([], $calls), 100, 20);
foreach (['trades', 'ledger', 'deposits', 'withdrawals'] as $kind) {
    $boundHistory->collect($kind, $base, $base + 10);
}
check($boundHistory->report($base, $base + 10)['complete'] === true,
    'all four sources certify the exact originally bound interval');
foreach ([[$base - 1, $base + 10], [$base, $base + 11], [$base + 1, $base + 10],
    [$base, $base + 9]] as [$changedSince, $changedUntil]) {
    refuses(fn () => $boundHistory->report($changedSince, $changedUntil),
        'a completed report cannot widen or otherwise change the captured interval',
        'Invalid Crypto.com history scope');
}

// Exercise the real pinned CCXT signer and number=strval decoder, replacing
// only fetch(). No fixture can fall through to a real HTTP request.
final class CryptocomFixture extends CryptocomReadClient
{
    use CcxtOfflineTransport;
    public array $calls = [];
    public array $results = [];
    public array $envelopes = [];

    public function __construct()
    {
        parent::__construct(['apiKey' => 'fixture-only', 'secret' => 'fixture-only-secret',
            'number' => 'strval', 'enableRateLimit' => false]);
        $markets = [];
        foreach (['XRP', 'BTC'] as $base) {
            $markets[] = ['id' => $base.'_USD', 'symbol' => $base.'/USD', 'base' => $base, 'quote' => 'USD',
                'baseId' => $base, 'quoteId' => 'USD', 'type' => 'spot', 'spot' => true, 'active' => true,
                'contract' => false, 'swap' => false, 'future' => false, 'option' => false, 'settle' => null,
                'precision' => ['amount' => '0.00000001', 'price' => '0.00000001'], 'limits' => [], 'info' => []];
        }
        $this->set_markets($markets);
        $this->results = [
            'private/get-trades' => ['data' => []],
            'private/get-transactions' => ['data' => []],
            'private/get-deposit-history' => ['deposit_list' => []],
            'private/get-withdrawal-history' => ['withdrawal_list' => []],
            'private/get-open-orders' => ['data' => []],
        ];
    }

    public function fetch($url, $method = 'GET', $headers = null, $body = null)
    {
        if ($method !== 'POST' || !is_string($body)) {
            throw new RuntimeException('Unexpected offline Crypto.com HTTP request.');
        }
        $request = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $endpoint = $request['method'] ?? null;
        $allowed = ['private/get-trades', 'private/get-transactions', 'private/get-deposit-history',
            'private/get-withdrawal-history', 'private/get-open-orders', 'private/get-order-detail'];
        if (!in_array($endpoint, $allowed, true)
            || parse_url($url, PHP_URL_PATH) !== '/exchange/v1/'.$endpoint
            || ($request['api_key'] ?? null) !== 'fixture-only'
            || !is_string($request['sig'] ?? null) || strlen($request['sig']) !== 64
            || !isset($request['nonce'], $request['id']) || !is_array($request['params'] ?? null)) {
            throw new RuntimeException('Unexpected offline Crypto.com signed read request.');
        }
        $params = $request['params'];
        $this->calls[] = ['method' => $endpoint, 'params' => $params];
        if (array_key_exists($endpoint, $this->envelopes)) {
            $response = $this->envelopes[$endpoint];
        } else {
            if (!array_key_exists($endpoint, $this->results)) {
                throw new RuntimeException('Missing offline Crypto.com result fixture.');
            }
            $result = $this->results[$endpoint];
            if ($result instanceof Closure) { $result = $result($params, count($this->calls)); }
            $response = ['id' => 1, 'method' => $endpoint, 'code' => 0, 'result' => $result];
        }
        return resolve($this->parse_json(json_encode($response, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)));
    }
}
function cryptoRawTrade(string $id = 'T1', string $order = 'O1', int $at = 1740000000000): array
{
    return ['account_id' => 'fixture-native-account', 'journal_type' => 'TRADING', 'side' => 'BUY',
        'instrument_name' => 'XRP_USD', 'trade_id' => $id, 'order_id' => $order, 'trade_match_id' => 'match-'.$id,
        'create_time' => $at, 'create_time_ns' => cryptoNs($at, 123),
        'traded_price' => '3', 'traded_quantity' => '2', 'fees' => '-0.03', 'fee_instrument_name' => 'USD',
        'taker_side' => 'TAKER', 'client_oid' => 'fixture-client-'.$order];
}
function cryptoRawJournal(string $id, string $currency, string $quantity, string $type = 'TRADING',
    int $at = 1740000000000): array
{
    return ['account_id' => 'fixture-native-account', 'journal_id' => $id, 'journal_type' => $type,
        'instrument_name' => $currency, 'transaction_qty' => $quantity, 'transaction_cost' => $quantity,
        'realized_pnl' => '0', 'trade_id' => 'T1', 'order_id' => 'O1', 'trade_match_id' => 'match-T1',
        'event_timestamp_ms' => $at, 'event_timestamp_ns' => cryptoNs($at, 123)];
}
function cryptoRawOrder(string $id = 'O1', string $status = 'FILLED', int $at = 1740000000000): array
{
    return ['account_id' => 'fixture-native-account', 'order_id' => $id, 'client_oid' => 'fixture-client-'.$id,
        'order_type' => 'LIMIT', 'time_in_force' => 'GOOD_TILL_CANCEL', 'side' => 'BUY', 'exec_inst' => [],
        'quantity' => '2', 'limit_price' => '3', 'order_value' => '6', 'avg_price' => '3',
        'cumulative_quantity' => '2', 'cumulative_value' => '6', 'cumulative_fee' => '0.03',
        'status' => $status, 'instrument_name' => 'XRP_USD', 'fee_instrument_name' => 'USD',
        'create_time' => $at, 'create_time_ns' => cryptoNs($at, 123), 'update_time' => $at + 1];
}
function cryptoRawFunding(string $id, string $kind, int $at = 1740000000000, int|string|null $status = null): array
{
    return ['id' => $id, 'currency' => 'XRP', 'amount' => '1.5', 'fee' => '0.01',
        'create_time' => $at, 'update_time' => $at + 1, 'status' => $status ?? ($kind === 'deposit' ? '1' : '5'),
        'address' => 'fixture-wallet-address', 'txid' => 'fixture-funding-hash', 'network_id' => 'XRP'];
}
function cryptoTransportPage(CryptocomFixture $client, string $kind, int $at = 1740000000000): array
{
    return await($client->cryptocom_history_page($kind, cryptoNs($at), cryptoNs($at + 1000),
        in_array($kind, ['deposits', 'withdrawals'], true) ? 200 : 100));
}

$client = new CryptocomFixture();
$decoded = $client->parse_json('{"code":0,"create_time":1740000000000,"create_time_ns":1740000000000000123}');
check($decoded['code'] === 0 && $decoded['create_time'] === 1740000000000
    && $decoded['create_time_ns'] === 1740000000000000123,
    'real CCXT strval JSON decoding retains integer timestamps and nanoseconds exactly');
$raw = cryptoRawTrade('6142909898247428343');
$raw['trade_id'] = 6142909898247428343;
$raw['create_time_ns'] = (int)$raw['create_time_ns'];
$client->results['private/get-trades'] = ['data' => [$raw]];
$startNs = cryptoNs($base, 1);
$endNs = cryptoNs($base + 1000, 5);
$page = await($client->cryptocom_history_page('trades', $startNs, $endNs, 100));
$trade = $page['rows'][0];
check($client->calls === [['method' => 'private/get-trades',
    'params' => ['start_time' => (int)$startNs, 'end_time' => (int)$endNs, 'limit' => 100]]],
    'raw trades send exact nanosecond bounds and the 100-row limit through the signed v1 endpoint');
check($page['count'] === 1 && $trade['id'] === '6142909898247428343'
    && $trade['timestamp_ns'] === cryptoNs($base, 123) && $trade['timestamp'] === $base
    && $trade['data']['cost'] === '6'
    && $trade['data']['fees'] === [['currency' => 'USD', 'cost' => '0.03']],
    'trade evidence preserves large IDs, exact timestamps, gross value, and the actual charged fee');
check(!isset($trade['data']['info']) && !isset($trade['data']['account_id']) && !isset($trade['data']['client_oid']),
    'raw private account metadata does not cross the normalized trade boundary');

$client = new CryptocomFixture();
$client->results['private/get-trades'] = ['data' => [array_replace(cryptoRawTrade(),
    ['d' => 'wrong-public-id', 'i' => 'BTC_USD', 's' => 'SELL', 'p' => '999', 'q' => '999', 't' => $base - 1])]];
$trade = cryptoTransportPage($client, 'trades')['rows'][0]['data'];
check($trade['id'] === 'T1' && $trade['symbol'] === 'XRP/USD' && $trade['side'] === 'BUY'
    && $trade['price'] === '3' && $trade['amount'] === '2' && $trade['timestamp'] === $base,
    'public short-field aliases cannot override private trade evidence in the CCXT parser');
$client->results['private/get-trades'] = ['data' => [array_replace(cryptoRawTrade(),
    ['traded_price' => '1', 'traded_quantity' => '0.123456789012345678901234', 'fees' => '0'])]];
$trade = cryptoTransportPage($client, 'trades')['rows'][0]['data'];
check($trade['amount'] === '0.123456789012345678901234'
    && $trade['cost'] === '0.123456789012345678901234' && $trade['fees'] === [],
    '24-place financial decimals survive the real parser without a floating-point round trip');

$client->results['private/get-trades'] = ['data' => [array_replace(cryptoRawTrade(), ['fees'=>'0.03'])]];
$rebate = cryptoTransportPage($client, 'trades')['rows'][0]['data'];
check($rebate['fees'][0]['cost'] === '-0.03', 'positive raw maker rebate becomes a signed fee credit');

$badTrades = [
    'nonzero fee credits' => ['fee_credits' => '0.01'],
    'inconsistent nanosecond timestamp' => ['create_time_ns' => cryptoNs($base + 1)],
    'unknown native spot market' => ['instrument_name' => 'UNKNOWN_USD'],
    'explicit derivative instrument type' => ['instrument_type' => 'PERPETUAL_SWAP'],
    'isolated margin without an isolation ID' => ['isolation_type' => 'ISOLATED_MARGIN'],
    'nonzero realized PnL' => ['realized_pnl' => '1'],
    'negative exchange identity' => ['trade_id' => '-1'],
    'missing stable order identity' => ['order_id' => '0'],
    'significant product below ledger precision' => ['traded_price' => '0.1', 'traded_quantity' => '0.000000000000000000000001'],
];
foreach ($badTrades as $label => $changes) {
    $client = new CryptocomFixture();
    $client->results['private/get-trades'] = ['data' => [array_replace(cryptoRawTrade(), $changes)]];
    refuses(fn () => cryptoTransportPage($client, 'trades'), $label.' fails closed at the raw adapter', 'Crypto.com');
}

$client = new CryptocomFixture();
$client->results['private/get-transactions'] = ['data' => [
    cryptoRawJournal('J-BASE', 'XRP', '2'),
    cryptoRawJournal('J-QUOTE', 'USD', '-6'),
    cryptoRawJournal('J-FEE', 'USD', '-0.03', 'TRADE_FEE'),
]];
$page = cryptoTransportPage($client, 'ledger');
$journal = array_column($page['rows'], 'data', 'id');
check($page['count'] === 3 && array_keys($journal) === ['J-BASE', 'J-QUOTE', 'J-FEE']
    && $journal['J-QUOTE']['amount'] === '6' && $journal['J-QUOTE']['direction'] === 'out'
    && $journal['J-QUOTE']['transaction_cost'] === '-6'
    && $journal['J-FEE']['type'] === 'TRADE_FEE'
    && count(array_unique(array_column($journal, 'order_id'))) === 1,
    'three journal IDs survive a shared order ID with signed amounts and original journal types');
check($client->calls[0] === ['method' => 'private/get-transactions',
    'params' => ['start_time' => (int)cryptoNs($base), 'end_time' => (int)cryptoNs($base + 1000), 'limit' => 100]],
    'ledger requests use the raw account-wide transactions endpoint without a currency filter');
$native = cryptoRawJournal('J-DEPOSIT', 'XRP', '1', 'DEPOSIT');
$native['trade_id'] = 0;
$native['order_id'] = '0';
$client->results['private/get-transactions'] = ['data' => [$native]];
$entry = cryptoTransportPage($client, 'ledger')['rows'][0]['data'];
check($entry['trade_id'] === null && $entry['order_id'] === null && $entry['type'] === 'DEPOSIT',
    'optional zero trade and order IDs stay absent on non-trade journal entries');
foreach (['journal_id' => null, 'instrument_name' => 'XRP_USD', 'trade_id' => '0'] as $field => $value) {
    $client = new CryptocomFixture();
    $client->results['private/get-transactions'] = ['data' => [
        array_replace(cryptoRawJournal('J-BAD', 'USD', '-6'), [$field => $value])]];
    refuses(fn () => cryptoTransportPage($client, 'ledger'),
        'invalid ledger '.$field.' cannot supply journal proof', 'Crypto.com');
}

$client = new CryptocomFixture();
$client->results['private/get-trades'] = ['data' => [cryptoRawTrade()]];
cryptoTransportPage($client, 'trades');
$otherAccount = array_replace(cryptoRawJournal('J-OTHER', 'XRP', '2'), ['account_id' => 'another-native-account']);
$client->results['private/get-transactions'] = ['data' => [$otherAccount]];
refuses(fn () => cryptoTransportPage($client, 'ledger'),
    'a journal from a different native account cannot join the same capture', 'account scope is inconsistent');
$client->cryptocom_begin_capture();
check(cryptoTransportPage($client, 'ledger')['count'] === 1,
    'begin_capture explicitly resets native-account binding for a new capture');
$client->envelopes['private/get-trades'] = ['code' => 0, 'method' => 'private/get-trades',
    'account_id' => 'fixture-native-account', 'result' => ['data' => []]];
refuses(fn () => cryptoTransportPage($client, 'trades'),
    'an empty response with a conflicting envelope account is still rejected', 'account scope is inconsistent');

$client = new CryptocomFixture();
$client->results['private/get-withdrawal-history'] = ['withdrawal_list' => [cryptoRawFunding('W1', 'withdrawal')]];
$page = await($client->cryptocom_history_page('withdrawals', cryptoNs($base - 1),
    cryptoNs($base + 1000), 200, 7));
$withdrawal = $page['rows'][0]['data'];
check($client->calls[0] === ['method' => 'private/get-withdrawal-history',
    'params' => ['start_ts' => $base - 1, 'end_ts' => $base + 1000, 'page_size' => 200, 'page' => 7]],
    'funding sends millisecond bounds, page_size, and explicit page through the raw endpoint');
check($page['count'] === 1 && $withdrawal['type'] === 'withdrawal' && $withdrawal['status'] === 'ok'
    && $withdrawal['fee'] === ['currency' => 'XRP', 'cost' => '0.01']
    && $withdrawal['network'] === 'XRP' && $withdrawal['txid'] === 'fixture-funding-hash',
    'completed withdrawals without client_wid retain endpoint-defined kind, actual fee, network, and hash');

$client = new CryptocomFixture();
$pendingRaw = [];
for ($i = 0; $i < 200; ++$i) {
    $native = cryptoRawFunding('raw-pending-'.$i, 'withdrawal', $base + 1, '1');
    unset($native['fee']);
    $pendingRaw[] = $native;
}
$confirmedRaw = cryptoRawFunding('raw-confirmed', 'withdrawal', $base + 2);
$client->results['private/get-withdrawal-history'] = static fn (array $params): array =>
    ['withdrawal_list' => $params['page'] === 0 ? $pendingRaw : [$confirmedRaw]];
$rawReader = static fn (string $method, array $args): array => await($client->{$method}(...$args));
$rows = (new CryptocomHistory($rawReader, 200, 5))->collect('withdrawals', $base, $base + 1000);
$operations = [];
foreach ($rows as $row) {
    $operation = Normalize::operation($row['data'], 'withdrawal');
    if ($operation !== null) { $operations[] = $operation; }
}
check(count($rows) === 201 && count($operations) === 1 && $operations[0]['id'] === 'withdrawal:raw-confirmed'
    && array_column(array_column($client->calls, 'params'), 'page') === [0, 1],
    'real raw pending rows count toward pagination before confirmed-funding normalization');
foreach ([
    'missing completed fee' => ['fee' => null],
    'unknown funding status' => ['status' => '99'],
    'fee in another currency' => ['fee_currency' => 'USD'],
    'funding update predating creation' => ['update_time' => $base - 1],
    'ambiguous address query' => ['address' => 'fixture-wallet?tag=1?discarded'],
] as $label => $changes) {
    $client = new CryptocomFixture();
    $native = array_replace(cryptoRawFunding('D-BAD', 'deposit'), $changes);
    if ($label === 'missing completed fee') { unset($native['fee']); }
    $client->results['private/get-deposit-history'] = ['deposit_list' => [$native]];
    refuses(fn () => cryptoTransportPage($client, 'deposits'), $label.' cannot become confirmed funding', 'Crypto.com');
}

$client = new CryptocomFixture();
$client->results['private/get-order-detail'] = cryptoRawOrder();
$detail = await($client->cryptocom_order('O1'));
check($client->calls === [['method' => 'private/get-order-detail', 'params' => ['order_id' => 'O1']]]
    && $detail['order']['id'] === 'O1' && $detail['order']['status'] === 'filled'
    && $detail['order']['amount'] === '2' && $detail['order']['filled'] === '2'
    && $detail['order']['cost'] === '6' && $detail['fee_currency'] === 'USD'
    && $detail['fee_amount'] === '0.03' && $detail['updated_ms'] === $base + 1,
    'flat order-detail results retain explicit cumulative quantity, gross value, and actual fee evidence');
$client->results['private/get-order-detail']['cumulative_fee'] = '-0.03';
check(await($client->cryptocom_order('O1'))['fee_amount'] === '0.03',
    'a negative raw cumulative order fee retains its magnitude for aggregate reconciliation');
$client->results['private/get-order-detail'] = array_replace(cryptoRawOrder('O1', 'CANCELED'),
    ['cumulative_quantity' => '1', 'cumulative_value' => '3', 'cumulative_fee' => '0.01']);
check(await($client->cryptocom_order('O1'))['order']['status'] === 'cancelled',
    'a cancelled partially filled order remains terminal while retaining its executed quantity');
foreach (['cumulative_quantity', 'cumulative_value', 'cumulative_fee'] as $missing) {
    $client = new CryptocomFixture();
    $native = cryptoRawOrder();
    unset($native[$missing]);
    $client->results['private/get-order-detail'] = $native;
    refuses(fn () => await($client->cryptocom_order('O1')),
        'missing raw '.$missing.' cannot be supplied by CCXT safe_order inference', 'Crypto.com');
}
$client = new CryptocomFixture();
$client->results['private/get-order-detail'] = ['order_info' => cryptoRawOrder()];
refuses(fn () => await($client->cryptocom_order('O1')),
    'a legacy nested order result is not accepted as the v1 flat order object', 'Crypto.com');
$client->results['private/get-order-detail'] = cryptoRawOrder('O2');
refuses(fn () => await($client->cryptocom_order('O1')),
    'order-detail identity must equal the requested order ID', 'identity does not match');

$client = new CryptocomFixture();
$openRaw = [];
foreach (['NEW', 'PENDING', 'ACTIVE'] as $index => $status) {
    $openRaw[] = array_replace(cryptoRawOrder('OPEN-'.$index, $status),
        ['cumulative_quantity' => $index === 2 ? '1' : '0',
            'cumulative_value' => $index === 2 ? '3' : '0', 'cumulative_fee' => $index === 2 ? '0.01' : '0']);
}
$client->results['private/get-open-orders'] = ['data' => $openRaw];
$open = await($client->cryptocom_open_orders());
check(array_column(array_column($open, 'order'), 'status') === ['open', 'open', 'partially_filled']
    && $client->calls[0] === ['method' => 'private/get-open-orders', 'params' => []],
    'NEW and PENDING are normalized as open and ACTIVE fills remain partially open without a local history filter');
$manyOpen = [];
for ($i = 0; $i < 101; ++$i) {
    $manyOpen[] = array_replace($openRaw[0], ['order_id' => 'MANY-'.$i, 'client_oid' => 'client-many-'.$i]);
}
$client->results['private/get-open-orders'] = ['data' => $manyOpen];
check(count(await($client->cryptocom_open_orders())) === 101,
    'the current open-order list is not truncated to the 100-row history cap');
$client->results['private/get-open-orders'] = ['data' => [$openRaw[0], $openRaw[0]]];
refuses(fn () => await($client->cryptocom_open_orders()),
    'duplicate open-order identities invalidate the whole current-state response', 'open-order evidence is incomplete');
$client->results['private/get-open-orders'] = ['data' => [cryptoRawOrder()]];
refuses(fn () => await($client->cryptocom_open_orders()),
    'a terminal order in the open-order endpoint is rejected', 'open-order evidence is incomplete');

foreach ([
    'missing success code' => ['method' => 'private/get-trades', 'result' => ['data' => []]],
    'nonzero response code' => ['code' => 1, 'method' => 'private/get-trades', 'result' => ['data' => []]],
    'wrong method echo' => ['code' => 0, 'method' => 'private/get-transactions', 'result' => ['data' => []]],
    'missing result' => ['code' => 0, 'method' => 'private/get-trades'],
    'missing raw data list' => ['code' => 0, 'method' => 'private/get-trades', 'result' => []],
    'associative raw data' => ['code' => 0, 'method' => 'private/get-trades',
        'result' => ['data' => ['unexpected-key' => cryptoRawTrade()]]],
] as $label => $envelope) {
    $client = new CryptocomFixture();
    $client->envelopes['private/get-trades'] = $envelope;
    refuses(fn () => cryptoTransportPage($client, 'trades'),
        $label.' is not mistaken for an empty accepted page', 'Crypto.com');
}
$client = new CryptocomFixture();
$client->results['private/get-trades'] = ['data' => [cryptoRawTrade(), cryptoRawTrade()]];
refuses(fn () => cryptoTransportPage($client, 'trades'),
    'duplicate raw trade IDs are rejected before a collector receives the page', 'page repeats an identity');
$overflow = [];
for ($i = 0; $i < 101; ++$i) { $overflow[] = cryptoRawTrade('TOO-MANY-'.$i); }
$client->results['private/get-trades'] = ['data' => $overflow];
refuses(fn () => cryptoTransportPage($client, 'trades'),
    'raw response counts above the endpoint cap are rejected before parsing', 'history page is invalid');
foreach ([
    ['trades', cryptoNs($base), cryptoNs($base + 1), 101, 0],
    ['ledger', cryptoNs($base), cryptoNs($base + 1), 100, 1],
    ['deposits', cryptoNs($base), cryptoNs($base + 1), 201, 0],
    ['withdrawals', cryptoNs($base), cryptoNs($base + 1), 200, -1],
    ['trades', cryptoNs($base), cryptoNs($base), 100, 0],
    ['unknown', cryptoNs($base), cryptoNs($base + 1), 100, 0],
] as $args) {
    $client = new CryptocomFixture();
    refuses(fn () => await($client->cryptocom_history_page(...$args)),
        'invalid raw request scope or endpoint-specific pagination is refused', 'request scope is invalid');
    check($client->calls === [], 'invalid raw request is rejected before the transport boundary');
}

echo json_encode(['milestone' => 'M3 Crypto.com history', 'status' => 'passed', 'checks' => $checks,
    'network_requests' => 0, 'exchange_orders_submitted' => 0], JSON_PRETTY_PRINT).PHP_EOL;

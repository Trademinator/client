<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';
require_once __DIR__.'/fixtures/ccxt-offline-transport.php';

use React\Promise\PromiseInterface;
use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M3\{Accounting,CcxtAccount,CryptocomReadClient,HistoryCoverageError,Normalize,Reconciler,Settings,SyncDiagnostics};
use Trademinator\Client\M5\{CcxtSnapshot,Comptability,ExchangePort,FinancialQualification,QualificationLedger,ReadOnlyQualification};
use function React\Async\await;
use function React\Promise\resolve;

$checks = 0;
function check(bool $condition, string $message): void {
    global $checks;
    if (!$condition) { throw new RuntimeException('FAIL '.$message); }
    ++$checks; echo 'PASS '.$message.PHP_EOL;
}
function refuses(callable $call, string $message, ?string $expected = null): Throwable {
    try { $call(); } catch (Throwable $error) {
        check($expected === null || $error->getMessage() === $expected, $message); return $error;
    }
    throw new RuntimeException('FAIL '.$message);
}

final class CryptoSnapshotFixture extends CryptocomReadClient
{
    use CcxtOfflineTransport;
    public array $calls = [], $fixtureTrades = [], $fixtureJournal = [], $fixtureDeposits = [], $fixtureWithdrawals = [], $fixtureOrders = [], $fixtureOpen = [];
    public array $fixtureWallet = ['total' => ['USD' => '90', 'ETH' => '0.99'],
        'free' => ['USD' => '90', 'ETH' => '0.99'], 'used' => ['USD' => '0', 'ETH' => '0']];
    public int $fixtureFrom, $balancesRead = 0, $openReads = 0;
    public bool $changeBalance = false, $changeOpen = false;
    public function __construct() {
        parent::__construct(['apiKey' => 'fixture-key', 'secret' => 'fixture-secret',
            'number' => 'strval', 'enableRateLimit' => false]);
        $this->set_markets([
            ['id' => 'ETH_USD', 'symbol' => 'ETH/USD', 'type' => 'spot', 'spot' => true,
                'base' => 'ETH', 'quote' => 'USD', 'baseId' => 'ETH', 'quoteId' => 'USD',
                'precision' => ['amount' => '0.00000001', 'price' => '0.01'], 'limits' => []],
            ['id' => 'BTC_USD', 'symbol' => 'BTC/USD', 'type' => 'spot', 'spot' => true,
                'base' => 'BTC', 'quote' => 'USD', 'baseId' => 'BTC', 'quoteId' => 'USD',
                'precision' => ['amount' => '0.00000001', 'price' => '0.01'], 'limits' => []],
        ]);
        $this->has['fetchTicker'] = false;
        $this->fixtureFrom = (int)floor(microtime(true) * 1000) - 60000;
        $tradeAt = $this->fixtureFrom + 30000;
        $ns = bcmul((string)$tradeAt, '1000000', 0);
        $this->fixtureTrades = [['account_id' => 'fixture-native', 'journal_type' => 'TRADING',
            'trade_id' => '92233720368547758081', 'order_id' => '92233720368547758082',
            'instrument_name' => 'ETH_USD', 'side' => 'BUY', 'traded_quantity' => '1',
            'traded_price' => '10', 'fees' => '-0.01', 'fee_instrument_name' => 'ETH',
            'create_time' => $tradeAt, 'create_time_ns' => $ns]];
        $this->fixtureOrders = ['92233720368547758082' => ['account_id' => 'fixture-native',
            'order_id' => '92233720368547758082', 'instrument_name' => 'ETH_USD', 'side' => 'BUY',
            'order_type' => 'LIMIT', 'status' => 'FILLED', 'quantity' => '1', 'limit_price' => '10',
            'cumulative_quantity' => '1', 'cumulative_value' => '10', 'cumulative_fee' => '0.01',
            'fee_instrument_name' => 'ETH', 'exec_inst' => [],
            'create_time' => $tradeAt - 1000, 'create_time_ns' => bcmul((string)($tradeAt - 1000), '1000000', 0),
            'update_time' => $tradeAt]];
        $this->fixtureDeposits = [['id' => '101', 'currency' => 'USD', 'amount' => '100', 'fee' => '0',
            'status' => 1, 'create_time' => $this->fixtureFrom + 1000, 'update_time' => $this->fixtureFrom + 2000,
            'address' => '', 'txid' => 'fixture-funding']];
        $this->fixtureJournal = [
            $this->entry('201', 'ONCHAIN_DEPOSIT', 'USD', '100', $this->fixtureFrom + 2000),
            $this->entry('202', 'TRADING', 'ETH', '1', $tradeAt, true),
            $this->entry('203', 'TRADING', 'USD', '-10', $tradeAt, true),
            $this->entry('204', 'TRADE_FEE', 'ETH', '-0.01', $tradeAt, true),
        ];
    }
    public function entry(string $id, string $type, string $currency, string $quantity, int $at, bool $trade = false): array {
        return ['account_id' => 'fixture-native', 'journal_id' => $id, 'journal_type' => $type,
            'instrument_name' => $currency, 'transaction_qty' => $quantity, 'transaction_cost' => '0',
            'realized_pnl' => '0', 'event_timestamp_ms' => $at,
            'event_timestamp_ns' => bcmul((string)$at, '1000000', 0)]
            + ($trade ? ['trade_id' => '92233720368547758081', 'order_id' => '92233720368547758082'] : []);
    }
    public function fetch($url, $method = 'GET', $headers = null, $body = null) {
        if ($method !== 'POST' || !is_string($body)) { throw new RuntimeException('Unexpected fixture transport.'); }
        $request = json_decode($body, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if (!isset($request['api_key'], $request['sig'])) { throw new RuntimeException('Expected CCXT signed read.'); }
        $operation = $request['method']; $params = $request['params'];
        $this->calls[] = [$operation, $params];
        switch ($operation) {
            case 'private/get-trades':
            case 'private/get-transactions':
                $isTrade = $operation === 'private/get-trades';
                $field = $isTrade ? 'create_time_ns' : 'event_timestamp_ns';
                $data = array_values(array_filter($isTrade ? $this->fixtureTrades : $this->fixtureJournal,
                    static fn ($row) => bccomp($row[$field], (string)$params['start_time'], 0) >= 0
                        && bccomp($row[$field], (string)$params['end_time'], 0) < 0));
                $result = ['data' => array_slice($data, 0, $params['limit'])]; break;
            case 'private/get-deposit-history':
            case 'private/get-withdrawal-history':
                $deposit = $operation === 'private/get-deposit-history';
                $data = array_values(array_filter($deposit ? $this->fixtureDeposits : $this->fixtureWithdrawals,
                    static fn ($row) => $row['create_time'] >= $params['start_ts'] && $row['create_time'] <= $params['end_ts']));
                $result = [$deposit ? 'deposit_list' : 'withdrawal_list' =>
                    array_slice($data, $params['page'] * $params['page_size'], $params['page_size'])]; break;
            case 'private/get-open-orders':
                ++$this->openReads;
                $data = $this->fixtureOpen;
                if ($this->changeOpen && $this->openReads > 1) {
                    $order = reset($this->fixtureOrders); $order['status'] = 'ACTIVE'; $order['quantity'] = '2';
                    $data[] = $order;
                }
                $result = ['data' => $data]; break;
            case 'private/get-order-detail':
                $result = $this->fixtureOrders[$params['order_id']] ?? throw new \ccxt\OrderNotFound('fixture missing order'); break;
            default: throw new RuntimeException('Fixture forbids exchange writes and unknown requests.');
        }
        return resolve($this->parse_json(json_encode(['code' => 0, 'method' => $operation, 'result' => $result], JSON_THROW_ON_ERROR)));
    }
    public function fetch_balance($params = []): PromiseInterface {
        ++$this->balancesRead; $wallet = $this->fixtureWallet;
        if ($this->changeBalance && $this->balancesRead > 1) { $wallet['total']['USD'] = $wallet['free']['USD'] = '91'; }
        return resolve($wallet);
    }
}

function policy(CryptoSnapshotFixture $fixture, string $account = 'crypto-fixture'): array {
    return Settings::validate(['accounts' => [['account_id' => $account, 'exchange' => 'cryptocom',
        'api_key_env' => 'CRYPTO_UNUSED', 'secret_env' => 'CRYPTO_UNUSED_SECRET', 'history_since_ms' => $fixture->fixtureFrom]]]);
}
function reader(CryptoSnapshotFixture $fixture, string $account = 'crypto-fixture'): CcxtAccount {
    $settings = policy($fixture, $account);
    return new CcxtAccount('cryptocom', $settings, $settings['accounts'][0], $fixture);
}
function capture(CryptoSnapshotFixture $fixture, ?array $context = null): array {
    return await(reader($fixture)->snapshot($context ?? ['symbols' => ['BTC/USD'], 'since_ms' => $fixture->fixtureFrom,
        'transfer_since_ms' => $fixture->fixtureFrom, 'known_orders' => []]));
}

$fixture = new CryptoSnapshotFixture();
$batch = capture($fixture);
check($batch['complete'] && $batch['cryptocom_history_coverage']['complete']
    && count($batch['trades']) === 1 && count($batch['orders']) === 1 && count($batch['operations']) === 1,
    'account-wide Crypto.com capture includes manual trading outside the requested market');
check($batch['trades'][0]['id'] === '92233720368547758081'
    && $batch['trades'][0]['fees'] === [['currency' => 'ETH', 'cost' => '0.01']],
    'exact exchange identities and actual base fee survive the real CCXT decoder');
check(count(array_filter($fixture->calls, static fn ($c) => $c[0] === 'private/get-trades')) === 1
    && !array_filter($fixture->calls, static fn ($c) => isset($c[1]['instrument_name']) || isset($c[1]['isolation_id'])),
    'one unfiltered trade scan covers every instrument without per-market requests');
check($fixture->openReads === 2 && $fixture->balancesRead === 2, 'complete open orders and wallet are reconfirmed');
check($batch['cryptocom_funding_effects_verified'] && $batch['cryptocom_funding_verification'] === 'category_totals_only'
    && !$batch['cryptocom_funding_identity_verified'], 'funding consistency does not claim an undocumented reference linkage');

$db = new Database(':memory:'); $ledger = new Ledger($db); $account = $ledger->createAccount('cryptocom', 'fixture');
$accountPolicy = policy($fixture, $account)['accounts'][0];
$batch['movement_scope']['account'] = $account;
$reconciler = new Reconciler($db);
$reconciler->validateInventory($account, $batch, $accountPolicy);
check($reconciler->apply($account, $batch, $accountPolicy)['reconciled'] && $ledger->accountState($account)['reconciled'],
    'verified funding, actual trade fee and full order replay through M3 and reconcile wallet');
$before = $db->pdo()->query('SELECT COUNT(*) FROM operations')->fetchColumn();
$reconciler->apply($account, $batch, $accountPolicy);
check($db->pdo()->query('SELECT COUNT(*) FROM operations')->fetchColumn() === $before, 'repeated captured history is financially idempotent');

$fixture = new CryptoSnapshotFixture();
$overlap = capture($fixture, ['symbols' => ['BTC/USD'], 'since_ms' => $fixture->fixtureFrom + 45000,
    'transfer_since_ms' => $fixture->fixtureFrom, 'known_orders' => []]);
check(count($overlap['trades']) === 1 && count($overlap['operations']) === 1
    && $overlap['cryptocom_history_coverage']['requested_since_ms'] === $fixture->fixtureFrom,
    'original accounting boundary preserves full fills and late-settling funding beyond incremental overlap');

foreach (['changeBalance', 'changeOpen'] as $flag) {
    $unstable = new CryptoSnapshotFixture(); $unstable->$flag = true;
    refuses(fn () => capture($unstable), $flag.' blocks an unstable snapshot');
}
$missing = new CryptoSnapshotFixture(); $missing->fixtureJournal = array_slice($missing->fixtureJournal, 0, 3);
refuses(fn () => capture($missing), 'missing actual fee journal prevents financial capture', 'Crypto.com trade ledger evidence is incomplete.');
$unknown = new CryptoSnapshotFixture();
$unknown->fixtureJournal[] = $unknown->entry('205', 'SUBACCOUNT_TX', 'USD', '0', $unknown->fixtureFrom + 40000);
refuses(fn () => capture($unknown), 'unsupported wallet activity blocks even a zero-quantity journal', 'Crypto.com ledger activity requires review.');
$missing = new CryptoSnapshotFixture(); $missing->fixtureOrders = [];
check(refuses(fn () => capture($missing), 'missing authoritative order is never fabricated as filled') instanceof \ccxt\OrderNotFound,
    'missing-order exception identity remains available to normal diagnostics');

$empty = new CryptoSnapshotFixture();
$empty->fixtureTrades = $empty->fixtureJournal = $empty->fixtureDeposits = $empty->fixtureOrders = [];
$empty->fixtureWallet = ['free' => [], 'used' => [], 'total' => []];
$emptyBatch = capture($empty);
check($emptyBatch['complete'] && $emptyBatch['trades'] === [] && $emptyBatch['operations'] === []
    && $emptyBatch['cryptocom_funding_verification'] === 'empty', 'unused account can complete its explicitly supported requested interval');

$epoch = new CryptoSnapshotFixture();
$epochReader = reader($epoch);
$error = refuses(fn () => await($epochReader->snapshot(['symbols' => [], 'since_ms' => 0, 'known_orders' => []])),
    'epoch request becomes a coverage review before private history reads');
$safe = SyncDiagnostics::describe($error, 'cryptocom');
check($error instanceof HistoryCoverageError && $safe['reason'] === 'history_retention_limit'
    && $safe['requested_since_ms'] === 0 && !$safe['history_coverage_complete']
    && $epoch->calls === [] && $epoch->balancesRead === 0,
    'retention error retains the requested boundary and makes no speculative history requests');
check($epochReader->failureContext($error)['operation'] === 'cryptocom_history_coverage', 'coverage failure exposes a safe actionable stage');

$settings = policy($empty); $settings['accounts'][0]['history_params']['fetch_my_trades'] = ['params' => ['instrument_name' => 'ETH_USD']];
$filtered = new CcxtAccount('cryptocom', $settings, $settings['accounts'][0], $empty);
refuses(fn () => await($filtered->snapshot(['symbols' => [], 'since_ms' => $empty->fixtureFrom, 'known_orders' => []])),
    'custom filters cannot narrow authoritative account history', 'Crypto.com account history requires the built-in unfiltered policy.');

final class CryptoReadVenue implements ExchangePort
{
    public function __construct(public array $fixtureWallet) {}
    public function rules(array $market): array { return ['buy_gtd' => false, 'highest_fee' => '0.005']; }
    public function openOrders(array $market): array { return []; }
    public function balances(array $market): array { return $this->fixtureWallet; }
    public function order(array $market, string $exchangeId): array { throw new RuntimeException('Unexpected order lookup.'); }
    public function cancel(array $market, string $exchangeId): void { throw new RuntimeException('Exchange writes forbidden.'); }
    public function submit(array $market, array $order, ?Closure $beforeWrite=null): array { throw new RuntimeException('Exchange writes forbidden.'); }
}
$emptyVenue = new CryptoReadVenue([]);
$m = ['account_id' => 'crypto-fixture', 'exchange' => 'cryptocom', 'symbol' => 'ETH/USD'];
$scope = ['since_ms' => $empty->fixtureFrom, 'known_orders' => [], 'symbols' => ['ETH/USD']];
$read = new ReadOnlyQualification($emptyVenue, fn ($id, $ctx) => await(reader($empty)->snapshot($ctx)));
$report = $read->check($m, $scope);
check($report['read_only_snapshot_verified'] && !$report['live_execution_qualified']
    && $report['cryptocom_history_coverage']['complete'], 'M5 exposes complete bounded evidence without live authorization');
$json = json_encode($report, JSON_THROW_ON_ERROR);
check(!str_contains($json, 'fixture-native') && !str_contains($json, 'fixture-key')
    && !str_contains($json, 'fixture-secret') && !str_contains($json, 'confirm_token') && !str_contains($json, 'transaction_qty'),
    'shared M5 report has no native identities, signatures, raw journal amounts or action tokens');
$unsafe = new ReadOnlyQualification($emptyVenue, static fn ($id, $ctx) => ['complete' => true,
    'started_at_ms' => (int)floor(microtime(true) * 1000), 'at_ms' => (int)floor(microtime(true) * 1000),
    'orders' => [], 'trades' => [], 'balances' => []]);
refuses(fn () => $unsafe->check($m, $scope), 'legacy complete flag cannot replace bounded Crypto.com evidence',
    'Crypto.com requires complete bounded history and verified ledger effects.');
$coverageDrift = [
    'narrower origin' => static function (array $batch): array {
        ++$batch['cryptocom_history_coverage']['requested_since_ms'];
        ++$batch['cryptocom_history_coverage']['captured_since_ms'];
        return $batch;
    },
    'stale capture end' => static function (array $batch): array {
        --$batch['cryptocom_history_coverage']['captured_until_ms'];
        return $batch;
    },
];
foreach ($coverageDrift as $name => $change) {
    $drifted = new ReadOnlyQualification($emptyVenue,
        fn ($id, $ctx) => $change(await(reader($empty)->snapshot($ctx))));
    refuses(fn () => $drifted->check($m, $scope), 'M5 read-only gate refuses '.$name.' despite complete evidence flags',
        'Crypto.com requires complete bounded history and verified ledger effects.');
}

$temp = sys_get_temp_dir().'/tm-cryptocom-snapshot-'.bin2hex(random_bytes(8));
Backup::ensureDirectory($temp);
try {
    $source = new Database($temp.'/client.sqlite'); $sourceLedger = new Ledger($source);
    $sourceId = $sourceLedger->createAccount('cryptocom', 'fixture-copy');
    $registeredMarket = (new Accounting($source))->market($sourceId, 'ETH/USD');
    $source->pdo()->prepare("UPDATE markets SET state='ACTIVE' WHERE id=?")->execute([$registeredMarket['id']]);
    $financialFixture = new CryptoSnapshotFixture();
    $financialPolicy = policy($financialFixture, $sourceId)['accounts'][0];
    $financialMarket = ['account_id' => $sourceId, 'exchange' => 'cryptocom', 'symbol' => 'ETH/USD'];
    $copy = new QualificationLedger($temp.'/client.sqlite');
    $financial = new FinancialQualification($copy, new CryptoReadVenue(Normalize::balances($financialFixture->fixtureWallet)),
        fn ($id, $ctx) => await(reader($financialFixture, $sourceId)->snapshot($ctx)));
    $financialReport = $financial->check($financialMarket, $financialPolicy);
    check($financialReport['isolated_replay'] && $financialReport['m3_wallet_reconciled']
        && !$financialReport['live_execution_qualified'], 'M5 financial qualification replays complete Crypto.com evidence only in the private copy');
    check((int)$source->pdo()->query('SELECT COUNT(*) FROM operations')->fetchColumn() === 0
        && (int)$source->pdo()->query('SELECT COUNT(*) FROM orders')->fetchColumn() === 0,
        'read-only qualification leaves source operations and orders untouched');
    unset($financial); $copy->close(); unset($copy);
    $bridge = new Comptability($source, $financialPolicy, static fn ($id, $ctx) => ['complete' => true,
        'started_at_ms' => (int)floor(microtime(true) * 1000), 'at_ms' => (int)floor(microtime(true) * 1000),
        'orders' => [], 'trades' => [], 'balances' => []]);
    refuses(fn () => $bridge->reconcile($financialMarket, [], 0), 'M5 accounting bridge also refuses an unverified legacy Crypto.com snapshot',
        'Crypto.com requires complete bounded history and verified ledger effects.');
    foreach ($coverageDrift as $name => $change) {
        $bridge = new Comptability($source, $financialPolicy,
            fn ($id, $ctx) => $change(await(reader($empty, $sourceId)->snapshot($ctx))));
        refuses(fn () => $bridge->reconcile($financialMarket, [], 0), 'M5 accounting gate refuses '.$name.' despite complete evidence flags',
            'Crypto.com requires complete bounded history and verified ledger effects.');
    }
} finally {
    unset($financial, $bridge, $copy, $sourceLedger, $source); gc_collect_cycles(); Backup::removeTree($temp);
}

putenv('CRYPTO_FACTORY_KEY=fixture-only'); putenv('CRYPTO_FACTORY_SECRET=fixture-only');
$factoryPolicy = ['account_id' => 'crypto-fixture', 'exchange' => 'cryptocom', 'history_since_ms' => $empty->fixtureFrom,
    'api_key_env' => 'CRYPTO_FACTORY_KEY', 'secret_env' => 'CRYPTO_FACTORY_SECRET'];
$factorySettings = Settings::validate(['accounts' => [$factoryPolicy]]);
$snapshot = CcxtSnapshot::create('cryptocom', $factorySettings, $factoryPolicy);
check($snapshot->readerClass() === CryptocomReadClient::class, 'M5 factory selects the shared bounded M3 reader');
$snapshot->close();
$m3Factory = new CcxtAccount('cryptocom', $factorySettings, $factoryPolicy);
check($m3Factory->publicClient() instanceof CryptocomReadClient, 'normal M3 factory uses the same bounded reader');
$m3Factory->close(); putenv('CRYPTO_FACTORY_KEY'); putenv('CRYPTO_FACTORY_SECRET');

echo json_encode(['suite' => 'm3-cryptocom-snapshot', 'status' => 'passed', 'checks' => $checks,
    'network_requests' => 0, 'exchange_orders_submitted' => 0, 'exchange_orders_cancelled' => 0], JSON_THROW_ON_ERROR).PHP_EOL;

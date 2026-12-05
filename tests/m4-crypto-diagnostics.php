<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';

use Trademinator\Client\M1\Config;
use Trademinator\Client\M4\{FailureDiagnostics,Live,LiveFeed,Server,Settings,Store};

$checks = 0;
function verifyCrypto(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException($label); }
    $checks++;
    echo 'PASS '.$label.PHP_EOL;
}

$source = new \ccxt\ExchangeError('cryptocom ');
$diagnostic = FailureDiagnostics::describe($source, 'cryptocom', 'source_book', 'rest');
verifyCrypto(($diagnostic['message_uninformative'] ?? false) === true
    && ($diagnostic['exception_class'] ?? null) === \ccxt\ExchangeError::class
    && str_contains($diagnostic['message'], 'source_book')
    && ($diagnostic['transport'] ?? null) === 'rest',
    'Bare Crypto.com errors expose class, operation and transport without pretending to know the cause');
$informative = FailureDiagnostics::describe(new RuntimeException('Invalid public numeric field'), 'cryptocom', 'source_trades', 'rest');
verifyCrypto($informative['message'] === 'Invalid public numeric field'
    && $informative['message_uninformative'] === false,
    'Existing specific errors retain their original message');
$secretMessage = 'sensitive payload must not be serialized';
$chained = FailureDiagnostics::describe(new RuntimeException('', 0, new RuntimeException($secretMessage)), 'cryptocom', 'source_book', 'rest');
verifyCrypto(($chained['previous_exception_class'] ?? null) === RuntimeException::class
    && !str_contains(json_encode($chained), $secretMessage),
    'Exception causes expose class only, never the previous message or payload');

$fallback = (new ReflectionClass(LiveFeed::class))->newInstanceWithoutConstructor();
(new ReflectionProperty(LiveFeed::class, 'lastTransport'))->setValue($fallback, 'rest');
(new ReflectionProperty(LiveFeed::class, 'lastBookWebsocketFailureClass'))->setValue($fallback, \ccxt\NetworkError::class);
verifyCrypto($fallback->failureContext() === [
    'transport' => 'rest',
    'websocket_fallback_exception_class' => \ccxt\NetworkError::class,
], 'Failed WebSocket followed by REST retains both transport and upstream error class');

$old = getenv('M4_CRYPTO_DIAG_TEST_KEY');
putenv('M4_CRYPTO_DIAG_TEST_KEY=fixture-only');
$dir = sys_get_temp_dir().'/m4-crypto-diag-'.bin2hex(random_bytes(6));
try {
    $config = new Config(['data_dir' => $dir, 'server_api_key_env' => 'M4_CRYPTO_DIAG_TEST_KEY']);
    $store = new Store($dir.'/paper');
    $settings = Settings::validate([
        'account' => 'fixture', 'source_exchange' => 'cryptocom', 'execution_exchange' => 'cryptocom',
        'reporting_currency' => 'USD', 'balances' => ['USD' => '1000', 'BTC' => '0'],
        'markets' => ['BTC/USD' => [
            'tick_size' => '0.01', 'amount_step' => '0.00001', 'minimum_amount' => '0.001',
            'minimum_cost' => '1', 'period_ms' => 900000, 'evaluation_ms' => 300000,
            'intelligence' => [
                'subscription' => '00000000-0000-4000-8000-000000000001',
                'model_id' => '00000000-0000-4000-8000-000000000002',
                'period' => '15m', 'warmup' => 3,
            ],
        ]],
    ]);
    $server = new Server($config, static fn(): array => ['signal' => ['action' => 'hold']]);
    foreach (['book' => 'source_book', 'trades' => 'source_trades', 'candles' => 'source_candles'] as $failure => $operation) {
        $run = 'crypto-'.$failure;
        $store->create($run, $settings);
        $feed = new class($failure) {
            public function __construct(private readonly string $failure) {}
            public function market(string $symbol): array { return ['spot' => true]; }
            public function book(string $symbol): array
            {
                if ($this->failure === 'book') { throw new \ccxt\ExchangeError('cryptocom '); }
                return ['transport' => 'rest', 'timestamp' => (int) floor(microtime(true) * 1000),
                    'bids' => [['99', '5']], 'asks' => [['100', '5']]];
            }
            public function trades(string $symbol, ?int $since): array
            {
                if ($this->failure === 'trades') { throw new \ccxt\ExchangeError('cryptocom '); }
                return [];
            }
            public function candles(string $symbol, string $period, int $limit): array
            {
                if ($this->failure === 'candles') { throw new \ccxt\ExchangeError('cryptocom '); }
                $step = 900000;
                $open = intdiv((int) floor(microtime(true) * 1000), $step) * $step;
                return [[$open-3*$step, '100', '101', '99', '100', '5'],
                    [$open-2*$step, '100', '101', '99', '100', '5'],
                    [$open-$step, '100', '101', '99', '100', '5']];
            }
            public function close(): void {}
        };
        $events = [];
        $report = Live::run($store, $run, $server, 1,
            static function (array $record) use (&$events): void { $events[] = $record; },
            static fn(): object => $feed);
        $pauses = array_values(array_filter($events, static fn($e): bool => $e['event'] === 'paper_paused'));
        $detail = $pauses[0]['context'] ?? [];
        verifyCrypto(count($pauses) === 1 && ($detail['operation'] ?? null) === $operation
            && ($detail['exception_class'] ?? null) === \ccxt\ExchangeError::class
            && ($detail['message_uninformative'] ?? null) === true
            && str_contains($detail['message'] ?? '', $operation)
            && ($detail['retry_after_ms'] ?? null) === 5000,
            'Live '.$failure.' failure reports actionable diagnostics and unchanged backoff');
        verifyCrypto(!$report['verified'] && count($report['gaps']) === 1
            && $report['orders'] === 0 && $report['fills'] === 0,
            'Live '.$failure.' failure preserves the gap and cannot execute orders');
        verifyCrypto($store->replay($run, $run.'-replay')['matched'],
            'Live '.$failure.' failure retains exact deterministic ledger replay');
    }
    echo json_encode(['suite' => 'm4-crypto-diagnostics', 'checks' => $checks,
        'status' => 'passed', 'network_requests' => 0, 'exchange_orders_submitted' => 0],
        JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    if ($old === false) { putenv('M4_CRYPTO_DIAG_TEST_KEY'); }
    else { putenv('M4_CRYPTO_DIAG_TEST_KEY='.$old); }
}

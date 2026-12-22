<?php

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M3\CryptocomLedgerEvidence;

$checks = 0;
$check = static function (bool $ok, string $name) use (&$checks): void {
    if (!$ok) { throw new RuntimeException('FAIL '.$name); }
    ++$checks;
    echo 'PASS '.$name.PHP_EOL;
};
$reject = static function (callable $run, string $name) use ($check): void {
    try { $run(); }
    catch (RuntimeException $error) {
        $check(str_starts_with($error->getMessage(), 'Crypto.com '), $name);
        return;
    }
    $check(false, $name);
};
$trade = static fn (string $id, string $order, string $side = 'BUY', string $amount = '2',
    string $cost = '20', array $fees = [['currency' => 'ETH', 'cost' => '0.01']], int $at = 1001): array => [
        'id' => $id, 'order' => $order, 'symbol' => 'ETH/USD', 'side' => $side,
        'amount' => $amount, 'cost' => $cost, 'price' => '10', 'fees' => $fees, 'timestamp' => $at,
    ];
$order = static fn (string $id, string $side = 'BUY', string $amount = '2', string $filled = '2',
    string $cost = '20', string $currency = 'ETH', string $fee = '0.01', string $status = 'filled'): array => [
        'order' => ['id' => $id, 'symbol' => 'ETH/USD', 'side' => $side, 'type' => 'LIMIT', 'status' => $status,
            'amount' => $amount, 'filled' => $filled, 'cost' => $cost, 'price' => '10', 'timestamp' => 1000,
            'client_order_id' => null],
        'fee_currency' => $currency, 'fee_amount' => $fee, 'updated_ms' => 1100,
    ];
$entry = static fn (string $id, string $type, string $currency, string $amount, string $direction,
    ?string $tradeId = 'T1', ?string $orderId = 'O1'): array => [
        'id' => $id, 'type' => $type, 'currency' => $currency, 'amount' => $amount, 'direction' => $direction,
        'timestamp' => 1001, 'trade_id' => $tradeId, 'order_id' => $orderId,
    ];
$operation = static fn (string $id, string $kind, string $currency, string $amount, array $fees = []): array => [
    'id' => $kind.':'.$id, 'kind' => $kind, 'currency' => $currency, 'amount' => $amount,
    'fees' => $fees, 'timestamp' => 1001,
];

$trades = [$trade('T1', 'O1')];
$orders = ['O1' => $order('O1')];
$entries = [
    $entry('J1', 'TRADING', 'ETH', '2', 'in'),
    $entry('J2', 'TRADING', 'USD', '20', 'out'),
    $entry('J3', 'TRADE_FEE', 'ETH', '0.01', 'out'),
];

CryptocomLedgerEvidence::verifyOrders([], []);
$empty = CryptocomLedgerEvidence::audit([], [], []);
$check($empty['cryptocom_ledger_entry_count'] === 0 && $empty['cryptocom_funding_verification'] === 'empty'
    && $empty['cryptocom_funding_identity_verified'] === true, 'empty bounded capture has no fabricated financial movements');

CryptocomLedgerEvidence::verifyOrders($orders, $trades);
$report = CryptocomLedgerEvidence::audit($entries, $trades, []);
$check($report['cryptocom_trade_ledger_verified'] && $report['cryptocom_ledger_entry_count'] === 3
    && $report['cryptocom_trade_fee_entry_count'] === 1, 'distinct native journal IDs verify BUY gross legs and actual base fee');

$rebates=[$trade('T1','O1','BUY','2','20',[['currency'=>'ETH','cost'=>'-0.01']])];
$creditEntries=$entries;$creditEntries[2]['direction']='in';
CryptocomLedgerEvidence::verifyOrders($orders,$rebates);
$check(CryptocomLedgerEvidence::audit($creditEntries,$rebates,[])['cryptocom_trade_ledger_verified'],
    'maker rebate requires matching incoming fee evidence and cumulative fee magnitude');
$reject(static fn()=>CryptocomLedgerEvidence::audit($entries,$rebates,[]), 'outgoing fee evidence cannot substantiate a rebate');

$sell = [$trade('T2', 'O2', 'SELL', '1', '12', [['currency' => 'USD', 'cost' => '0.02']])];
CryptocomLedgerEvidence::verifyOrders(['O2' => $order('O2', 'SELL', '1', '1', '12', 'USD', '0.02')], $sell);
$sellEntries = [
    $entry('S1', 'TRADING', 'ETH', '1', 'out', 'T2', 'O2'),
    $entry('S2', 'TRADING', 'USD', '12', 'in', 'T2', 'O2'),
    $entry('S3', 'TRADE_FEE', 'USD', '0.02', 'out', 'T2', 'O2'),
];
$check(CryptocomLedgerEvidence::audit($sellEntries, $sell, [])['cryptocom_trade_ledger_verified'],
    'SELL gross legs and actual quote fee remain independently verified');

$partial = ['O1' => $order('O1', 'BUY', '3', '2', '20', 'ETH', '0.01', 'cancelled')];
$split = [$trade('T1', 'O1', 'BUY', '0.75', '7.5', [['currency' => 'ETH', 'cost' => '0.002']]),
    $trade('T2', 'O1', 'BUY', '1.25', '12.5', [['currency' => 'ETH', 'cost' => '0.008']], 1002)];
CryptocomLedgerEvidence::verifyOrders($partial, $split);
$check(true, 'cancelled partial order requires and accepts all cumulative execution evidence');
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($partial, [$split[1]]),
    'missing earlier fill cannot become complete order history');

$bad = $orders;
$bad['O1']['order']['cost'] = null;
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'missing native cumulative cost is not inferred from price');
$bad = $orders;
$bad['O1']['order']['cost'] = '20.000000000000000000000001';
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'smallest ledger-scale cumulative cost mismatch blocks replay');
$bad = $orders;
$bad['O1']['fee_amount'] = '0.010000000000000000000001';
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'cumulative fee discrepancy is not rounded away');
$bad = $orders;
$bad['O1']['fee_currency'] = 'USD';
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'aggregate fee currency cannot overwrite actual fill currency');
$bad = $orders;
$bad['O1']['order']['side'] = 'SELL';
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'trade and order side disagreement blocks replay');
$bad = $orders;
$bad['O1']['order']['symbol'] = 'ETH/USDC';
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'different quote asset cannot satisfy order evidence');
$bad = $orders;
$bad['O1']['updated_ms'] = 1000;
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'fill after authoritative order update blocks an unstable capture');
$bad = $orders;
$bad['O1']['order']['timestamp'] = 1002;
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'fill cannot predate its order');
$bad = $orders;
$bad['O1']['order']['status'] = 'unknown';
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($bad, $trades), 'unknown order status cannot be fabricated as terminal');
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders([], $trades), 'orphan execution requires authoritative order evidence');
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders($orders, [$trades[0], $trades[0]]),
    'repeated execution IDs cannot inflate cumulative totals');
$reject(static fn () => CryptocomLedgerEvidence::verifyOrders(['O2' => $orders['O1']], $trades),
    'order map cannot alias a different exchange identity');

$free = [$trade('T1', 'O1', 'BUY', '2', '20', [])];
CryptocomLedgerEvidence::verifyOrders(['O1' => $order('O1', 'BUY', '2', '2', '20', 'ETH', '0')], $free);
$check(CryptocomLedgerEvidence::audit(array_slice($entries, 0, 2), $free, [])['cryptocom_trade_ledger_verified'],
    'explicit zero actual fees require no invented fee posting');

$third = [$trade('T1', 'O1', 'BUY', '2', '20', [['currency' => 'CRO', 'cost' => '0.1']])];
CryptocomLedgerEvidence::verifyOrders(['O1' => $order('O1', 'BUY', '2', '2', '20', 'CRO', '0.1')], $third);
$thirdEntries = array_slice($entries, 0, 2);
$thirdEntries[] = $entry('J3', 'TRADE_FEE', 'CRO', '0.1', 'out');
$check(CryptocomLedgerEvidence::audit($thirdEntries, $third, [])['cryptocom_trade_ledger_verified'],
    'explicit third-currency charge requires its own exact ledger posting');

$reject(static fn () => CryptocomLedgerEvidence::audit(array_slice($entries, 1), $trades, []),
    'missing base posting cannot be inferred from trade quantity');
$reject(static fn () => CryptocomLedgerEvidence::audit(array_slice($entries, 0, 2), $trades, []),
    'missing actual fee posting blocks replay');
$bad = $entries;
$bad[0]['amount'] = '1.99';
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []),
    'net receipt cannot silently replace gross base trade evidence');
$bad = $entries;
$bad[0]['direction'] = 'out';
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []), 'opposite trade posting direction blocks replay');
$bad = $entries;
$bad[2]['order_id'] = 'O2';
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []), 'fee cannot be borrowed from another order');
$bad = $entries;
$bad[2]['trade_id'] = 'T2';
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []), 'unmatched fee trade identity blocks replay');
$bad = $entries;
$bad[2]['direction'] = 'in';
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []), 'rebate cannot masquerade as a charged fee');
$bad = $entries;
$bad[] = $entry('J4', 'TRADE_FEE', 'USD', '0.1', 'out');
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []), 'extra fee posting cannot be ignored');
$bad = $entries;
$bad[] = $entry('J1', 'TRADING', 'ETH', '2', 'in');
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []), 'duplicate journal identity is rejected before accounting');
$bad = $entries;
$bad[] = $entry('J4', 'SUBACCOUNT_TX', 'USD', '0', 'in', null, null);
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, $trades, []), 'unsupported zero-quantity journal still requires review');

$operations = [
    $operation('deposit-private-id', 'deposit', 'USD', '100', [['currency' => 'USD', 'cost' => '1']]),
    $operation('withdrawal-private-id', 'withdrawal', 'ETH', '10', [['currency' => 'ETH', 'cost' => '0.2']]),
];
$funding = [
    $entry('different-deposit-journal-id', 'ONCHAIN_DEPOSIT', 'USD', '99', 'in', null, null),
    $entry('different-withdrawal-journal-id', 'WITHDRAW', 'ETH', '10', 'out', null, null),
    $entry('separate-withdrawal-fee', 'WITHDRAW_FEE', 'ETH', '0.2', 'out', null, null),
];
$report = CryptocomLedgerEvidence::audit($funding, [], $operations);
$check($report['cryptocom_funding_effects_verified'] === true
    && $report['cryptocom_funding_verification'] === 'category_totals_only'
    && $report['cryptocom_funding_identity_verified'] === false,
    'funding effects match without inventing journal-to-operation identities');
$check(!str_contains(json_encode($report, JSON_THROW_ON_ERROR), 'private-id')
    && !str_contains(json_encode($report, JSON_THROW_ON_ERROR), 'journal-id'), 'audit report contains counts and verification scope only');

$embedded = [$funding[0], $entry('withdrawal-total', 'ONCHAIN_WITHDRAWAL', 'ETH', '10.2', 'out', null, null)];
$check(CryptocomLedgerEvidence::audit($embedded, [], $operations)['cryptocom_funding_effects_verified'],
    'full withdrawal debit is compared to the operation wallet effect exactly once');
$bad = $embedded;
$bad[] = $funding[2];
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, [], $operations), 'separate and embedded withdrawal fee cannot be counted twice');
$reject(static fn () => CryptocomLedgerEvidence::audit($funding, [], []), 'funding journal without funding history is rejected');
$reject(static fn () => CryptocomLedgerEvidence::audit([], [], $operations), 'funding history without journal effects is rejected');
$bad = $operations;
$bad[] = $operations[0];
$reject(static fn () => CryptocomLedgerEvidence::audit($funding, [], $bad), 'duplicate native funding operation identity is rejected');
$bad = $funding;
$bad[0]['amount'] = '100';
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, [], $operations), 'deposit fee is neither ignored nor inferred twice');
$canceling = [$entry('deposit', 'DEPOSIT', 'USD', '10', 'in', null, null),
    $entry('withdrawal', 'WITHDRAW', 'USD', '10', 'out', null, null)];
$reject(static fn () => CryptocomLedgerEvidence::audit($canceling, [], []),
    'opposing funding categories cannot cancel away missing history');
$bad = [$entry('refund', 'ROLLBACK_WITHDRAW', 'ETH', '1', 'in', null, null)];
$reject(static fn () => CryptocomLedgerEvidence::audit($bad, [], []), 'rollback requires explicit supported financial interpretation');

echo json_encode(['suite' => 'm3-cryptocom-evidence', 'status' => 'passed', 'checks' => $checks,
    'network_requests' => 0, 'exchange_orders_submitted' => 0, 'exchange_orders_cancelled' => 0], JSON_THROW_ON_ERROR).PHP_EOL;

<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Throwable;

/**
 * Corroborates one bounded Crypto.com capture without creating operations.
 * Funding totals are corroboration only: no documented journal-to-funding
 * identity is assumed and no transfer link or fee is manufactured here.
 */
final class CryptocomLedgerEvidence
{
    private const ORDER_ERROR = 'Crypto.com order execution evidence is incomplete.';
    private const TRADE_ERROR = 'Crypto.com trade ledger evidence is incomplete.';
    private const FUNDING_ERROR = 'Crypto.com funding ledger effects do not match.';
    private const LEDGER_ERROR = 'Crypto.com ledger activity requires review.';

    private static function check(bool $condition, string $message): void
    {
        if (!$condition) { throw new RuntimeException($message); }
    }

    private static function id(mixed $value, string $message): string
    {
        try { return Normalize::id($value); }
        catch (Throwable) { throw new RuntimeException($message); }
    }

    private static function currency(mixed $value, string $message): string
    {
        try { return Normalize::currency($value); }
        catch (Throwable) { throw new RuntimeException($message); }
    }

    private static function decimal(mixed $value, string $message): string
    {
        try { return Numbers::decimal($value); }
        catch (Throwable) { throw new RuntimeException($message); }
    }

    private static function timestamp(mixed $value, string $message): int
    {
        self::check(is_int($value) && $value >= 0, $message);
        return $value;
    }

    private static function fees(mixed $rows, string $message): array
    {
        self::check(is_array($rows) && array_is_list($rows), $message);
        $fees = [];
        foreach ($rows as $row) {
            self::check(is_array($row), $message);
            $currency = self::currency($row['currency'] ?? null, $message);
            self::check(!array_key_exists($currency, $fees), $message);
            $fees[$currency] = Fees::decimal($row['cost'] ?? null);
        }
        return $fees;
    }

    private static function trades(array $rows, string $message): array
    {
        $trades = [];
        foreach ($rows as $row) {
            self::check(is_array($row), $message);
            $id = self::id($row['id'] ?? null, $message);
            self::check(!array_key_exists($id, $trades), $message);
            try { $symbol = Normalize::symbol($row['symbol'] ?? null); }
            catch (Throwable) { throw new RuntimeException($message); }
            [$base, $quote] = explode('/', $symbol);
            self::check($base !== $quote && in_array($row['side'] ?? null, ['BUY', 'SELL'], true), $message);
            $amount = self::decimal($row['amount'] ?? null, $message);
            $cost = self::decimal($row['cost'] ?? null, $message);
            self::check(bccomp($amount, '0', 24) > 0 && bccomp($cost, '0', 24) > 0, $message);
            $trades[$id] = [
                'id' => $id, 'order' => self::id($row['order'] ?? null, $message),
                'symbol' => $symbol, 'side' => $row['side'], 'base' => $base, 'quote' => $quote,
                'timestamp' => self::timestamp($row['timestamp'] ?? null, $message),
                'amount' => $amount, 'cost' => $cost, 'fees' => self::fees($row['fees'] ?? null, $message),
            ];
        }
        return $trades;
    }

    /** Wrappers retain native aggregates; inferred CCXT values are not evidence. */
    public static function verifyOrders(array $orders, array $trades): void
    {
        $message = self::ORDER_ERROR;
        $fills = self::trades($trades, $message);
        $byOrder = [];
        foreach ($fills as $fill) { $byOrder[$fill['order']][] = $fill; }
        $seen = [];
        foreach ($orders as $key => $wrapper) {
            self::check(is_array($wrapper) && is_array($wrapper['order'] ?? null), $message);
            $order = $wrapper['order'];
            $id = self::id($order['id'] ?? null, $message);
            self::check((string)$key === $id && !isset($seen[$id]), $message);
            $seen[$id] = true;
            try { $symbol = Normalize::symbol($order['symbol'] ?? null); }
            catch (Throwable) { throw new RuntimeException($message); }
            self::check(in_array($order['side'] ?? null, ['BUY', 'SELL'], true), $message);
            $status = $order['status'] ?? null;
            self::check(in_array($status, ['open', 'partially_filled', 'filled', 'cancelled', 'expired', 'rejected'], true), $message);
            $amount = self::decimal($order['amount'] ?? null, $message);
            $filled = self::decimal($order['filled'] ?? null, $message);
            $cost = self::decimal($order['cost'] ?? null, $message);
            self::check(bccomp($amount, '0', 24) > 0 && bccomp($filled, $amount, 24) <= 0, $message);
            self::check($status !== 'filled' || bccomp($filled, $amount, 24) === 0, $message);
            self::check(!in_array($status, ['open', 'rejected'], true) || bccomp($filled, '0', 24) === 0, $message);
            self::check($status !== 'partially_filled'
                || (bccomp($filled, '0', 24) > 0 && bccomp($filled, $amount, 24) < 0), $message);
            $created = self::timestamp($order['timestamp'] ?? null, $message);
            $updated = self::timestamp($wrapper['updated_ms'] ?? null, $message);
            $feeCurrency = self::currency($wrapper['fee_currency'] ?? null, $message);
            $feeAmount = Fees::decimal($wrapper['fee_amount'] ?? null);
            $actualFilled = $actualCost = $actualFee = '0';
            foreach ($byOrder[$id] ?? [] as $fill) {
                self::check($fill['symbol'] === $symbol && $fill['side'] === $order['side']
                    && $fill['timestamp'] >= $created && $fill['timestamp'] <= $updated, $message);
                $actualFilled = bcadd($actualFilled, $fill['amount'], 24);
                $actualCost = bcadd($actualCost, $fill['cost'], 24);
                foreach ($fill['fees'] as $currency => $fee) {
                    self::check($currency === $feeCurrency || bccomp($fee, '0', 24) === 0, $message);
                    if ($currency === $feeCurrency) { $actualFee = bcadd($actualFee, $fee, 24); }
                }
            }
            self::check(bccomp($actualFilled, $filled, 24) === 0
                && bccomp($actualCost, $cost, 24) === 0 && bccomp(ltrim($actualFee,'-'), ltrim($feeAmount,'-'), 24) === 0, $message);
            unset($byOrder[$id]);
        }
        self::check($byOrder === [], $message);
    }

    private static function add(array &$totals, string $key, string $amount): void
    {
        $totals[$key] = bcadd($totals[$key] ?? '0', $amount, 24);
    }

    private static function sameTotals(array $actual, array $expected, string $message): void
    {
        foreach (array_keys($actual + $expected) as $key) {
            self::check(bccomp($actual[$key] ?? '0', $expected[$key] ?? '0', 24) === 0, $message);
        }
    }

    /**
     * Entries carry one explicit asset and the native journal identity. The
     * raw adapter rejects product-valued instruments instead of guessing two
     * currency postings from transaction_cost or a market symbol.
     *
     * Native funding history owns the operation IDs. Here only its expected
     * per-category wallet effects are checked against independent journals.
     */
    public static function audit(array $entries, array $trades, array $operations): array
    {
        $fills = self::trades($trades, self::TRADE_ERROR);
        $gross = $fees = $funding = $seen = [];
        $tradeRows = $feeRows = $fundingRows = 0;
        foreach ($entries as $row) {
            self::check(is_array($row), self::LEDGER_ERROR);
            $id = self::id($row['id'] ?? null, self::LEDGER_ERROR);
            self::check(!isset($seen[$id]), self::LEDGER_ERROR);
            $seen[$id] = true;
            $type = $row['type'] ?? null;
            self::check(in_array($type, ['TRADING', 'TRADE_FEE', 'DEPOSIT', 'ONCHAIN_DEPOSIT',
                'WITHDRAW', 'ONCHAIN_WITHDRAWAL', 'WITHDRAW_FEE'], true), self::LEDGER_ERROR);
            $currency = self::currency($row['currency'] ?? null, self::LEDGER_ERROR);
            $amount = self::decimal($row['amount'] ?? null, self::LEDGER_ERROR);
            self::timestamp($row['timestamp'] ?? null, self::LEDGER_ERROR);
            $direction = $row['direction'] ?? null;
            self::check(in_array($direction, ['in', 'out'], true), self::LEDGER_ERROR);
            $nonzero = bccomp($amount, '0', 24) > 0;
            if ($type === 'TRADING' || $type === 'TRADE_FEE') {
                $tradeId = self::id($row['trade_id'] ?? null, self::TRADE_ERROR);
                $orderId = self::id($row['order_id'] ?? null, self::TRADE_ERROR);
                $trade = $fills[$tradeId] ?? null;
                self::check($trade !== null && $trade['order'] === $orderId, self::TRADE_ERROR);
                if ($type === 'TRADING') {
                    self::check($currency === $trade['base'] || $currency === $trade['quote'], self::TRADE_ERROR);
                    $expectedDirection = ($currency === $trade['base']) === ($trade['side'] === 'BUY') ? 'in' : 'out';
                    self::check($direction === $expectedDirection && $nonzero, self::TRADE_ERROR);
                    $gross[$tradeId] ??= [];
                    self::add($gross[$tradeId], $currency, $amount);
                    ++$tradeRows;
                } else {
                    self::check(in_array($direction,['in','out'],true), self::TRADE_ERROR);
                    $fees[$tradeId] ??= [];
                    self::add($fees[$tradeId], $currency, $direction==='in'?'-'.$amount:$amount);
                    ++$feeRows;
                }
                continue;
            }
            self::check(($row['trade_id'] ?? null) === null && ($row['order_id'] ?? null) === null,
                self::FUNDING_ERROR);
            $kind = in_array($type, ['DEPOSIT', 'ONCHAIN_DEPOSIT'], true) ? 'deposit' : 'withdrawal';
            self::check(!$nonzero || $direction === ($kind === 'deposit' ? 'in' : 'out'), self::FUNDING_ERROR);
            self::add($funding, $kind.'|'.$currency, $direction === 'out' ? '-'.$amount : $amount);
            ++$fundingRows;
        }
        foreach ($fills as $id => $trade) {
            self::sameTotals($gross[$id] ?? [], [$trade['base'] => $trade['amount'], $trade['quote'] => $trade['cost']],
                self::TRADE_ERROR);
            self::sameTotals($fees[$id] ?? [], $trade['fees'], self::TRADE_ERROR);
        }
        $expectedFunding = $operationIds = [];
        foreach ($operations as $operation) {
            self::check(is_array($operation), self::FUNDING_ERROR);
            $id = self::id($operation['id'] ?? null, self::FUNDING_ERROR);
            $kind = $operation['kind'] ?? null;
            self::check(in_array($kind, ['deposit', 'withdrawal'], true) && str_starts_with($id, $kind.':')
                && !isset($operationIds[$id]) && !isset($operation['income']) && !isset($operation['exchange_event']),
                self::FUNDING_ERROR);
            $operationIds[$id] = true;
            $currency = self::currency($operation['currency'] ?? null, self::FUNDING_ERROR);
            $amount = self::decimal($operation['amount'] ?? null, self::FUNDING_ERROR);
            self::check(bccomp($amount, '0', 24) > 0, self::FUNDING_ERROR);
            self::timestamp($operation['timestamp'] ?? null, self::FUNDING_ERROR);
            self::add($expectedFunding, $kind.'|'.$currency, $kind === 'withdrawal' ? '-'.$amount : $amount);
            foreach (self::fees($operation['fees'] ?? null, self::FUNDING_ERROR) as $feeCurrency => $fee) {
                self::add($expectedFunding, $kind.'|'.$feeCurrency, '-'.$fee);
            }
        }
        self::sameTotals($funding, $expectedFunding, self::FUNDING_ERROR);
        $hasFunding = $operations !== [] || $fundingRows !== 0;
        return [
            'cryptocom_trade_ledger_verified' => true,
            'cryptocom_ledger_entry_count' => count($entries),
            'cryptocom_trade_ledger_entry_count' => $tradeRows,
            'cryptocom_trade_fee_entry_count' => $feeRows,
            'cryptocom_funding_ledger_entry_count' => $fundingRows,
            'cryptocom_funding_operation_count' => count($operations),
            'cryptocom_funding_effects_verified' => true,
            'cryptocom_funding_verification' => $hasFunding ? 'category_totals_only' : 'empty',
            'cryptocom_funding_identity_verified' => !$hasFunding,
        ];
    }
}

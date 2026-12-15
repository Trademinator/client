<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use function React\Async\async;
use function React\Async\await;

/**
 * Unfiltered Crypto.com private pages over CCXT's generated read methods.
 * The collector owns interval subdivision, budgets and completeness. This
 * boundary retains native identities/counts and exact nanosecond timestamps;
 * it never turns a locally filtered unified result into a complete page.
 */
class CryptocomReadClient extends \ccxt\async\cryptocom
{
    public const TRADE_LIMIT = 100;
    public const LEDGER_LIMIT = 100;
    public const FUNDING_LIMIT = 200;

    private ?string $captureAccountId = null;

    public function cryptocom_begin_capture(): void
    {
        $this->captureAccountId = null;
    }

    public function cryptocom_history_page(string $kind, string $startNs, string $endNs, int $limit, int $page = 0): PromiseInterface
    {
        return async(function () use ($kind, $startNs, $endNs, $limit, $page): array {
            $funding = in_array($kind, ['deposits', 'withdrawals'], true);
            $maximum = match ($kind) {
                'trades' => self::TRADE_LIMIT, 'ledger' => self::LEDGER_LIMIT,
                'deposits', 'withdrawals' => self::FUNDING_LIMIT,
                default => throw new RuntimeException('Crypto.com history request scope is invalid.'),
            };
            $start = self::integer($startNs);
            $end = self::integer($endNs);
            if ($start >= $end || $limit < 1 || $limit > $maximum || $page < 0 || (!$funding && $page !== 0)) {
                throw new RuntimeException('Crypto.com history request scope is invalid.');
            }
            await($this->load_markets());
            // PHP is 64-bit in M3. Validated casts preserve API Long values;
            // no float or CCXT millisecond pagination is involved.
            $request = $funding
                ? ['start_ts' => intdiv($start, 1000000), 'end_ts' => intdiv($end, 1000000), 'page_size' => $limit, 'page' => $page]
                : ['start_time' => $start, 'end_time' => $end, 'limit' => $limit];
            [$call, $method, $field] = match ($kind) {
                'trades' => ['v1PrivatePostPrivateGetTrades', 'private/get-trades', 'data'],
                'ledger' => ['v1PrivatePostPrivateGetTransactions', 'private/get-transactions', 'data'],
                'deposits' => ['v1PrivatePostPrivateGetDepositHistory', 'private/get-deposit-history', 'deposit_list'],
                'withdrawals' => ['v1PrivatePostPrivateGetWithdrawalHistory', 'private/get-withdrawal-history', 'withdrawal_list'],
            };
            $result = $this->response(await($this->{$call}($request)), $method);
            $raw = $result[$field] ?? null;
            if (!is_array($raw) || !array_is_list($raw) || count($raw) > $limit) {
                throw new RuntimeException('Crypto.com history page is invalid.');
            }
            $count = count($raw);
            $rows = [];
            $seen = [];
            foreach ($raw as $row) {
                if (!is_array($row) || array_is_list($row)) {
                    throw new RuntimeException('Crypto.com history page is invalid.');
                }
                $entry = match ($kind) {
                    'trades' => $this->tradeEvidence($row),
                    'ledger' => $this->ledgerEvidence($row),
                    default => $this->fundingEvidence($row, $kind === 'deposits' ? 'deposit' : 'withdrawal'),
                };
                if (isset($seen[$entry['id']])) {
                    throw new RuntimeException('Crypto.com history page repeats an identity.');
                }
                $seen[$entry['id']] = true;
                $rows[] = $entry;
            }
            return ['rows' => $rows, 'count' => $count];
        })();
    }

    /** The endpoint returns the current account-wide list, with no local cap. */
    public function cryptocom_open_orders(): PromiseInterface
    {
        return async(function (): array {
            await($this->load_markets());
            $result = $this->response(await($this->v1PrivatePostPrivateGetOpenOrders([])), 'private/get-open-orders');
            $raw = $result['data'] ?? null;
            if (!is_array($raw) || !array_is_list($raw)) {
                throw new RuntimeException('Crypto.com open-order evidence is incomplete.');
            }
            $orders = [];
            $seen = [];
            foreach ($raw as $row) {
                if (!is_array($row) || array_is_list($row)) {
                    throw new RuntimeException('Crypto.com open-order evidence is incomplete.');
                }
                $entry = $this->orderEvidence($row);
                $order = $entry['order'];
                if (isset($seen[$order['id']]) || !in_array($order['status'], ['open', 'partially_filled'], true)) {
                    throw new RuntimeException('Crypto.com open-order evidence is incomplete.');
                }
                $seen[$order['id']] = true;
                $orders[] = $entry;
            }
            return $orders;
        })();
    }

    public function cryptocom_order(string $id): PromiseInterface
    {
        return async(function () use ($id): array {
            $id = self::identity($id);
            await($this->load_markets());
            // This endpoint's result is the order itself, not result.data.
            $result = $this->response(await($this->v1PrivatePostPrivateGetOrderDetail(['order_id' => $id])), 'private/get-order-detail');
            $entry = $this->orderEvidence($result);
            if ($entry['order']['id'] !== $id) {
                throw new RuntimeException('Crypto.com order identity does not match the request.');
            }
            return $entry;
        })();
    }

    private function response(mixed $response, string $method): array
    {
        if (!is_array($response) || !in_array($response['code'] ?? null, [0, '0'], true)
            || ($response['method'] ?? null) !== $method || !is_array($response['result'] ?? null)) {
            throw new RuntimeException('Crypto.com history response is incomplete.');
        }
        $this->bindAccount($response, false);
        $this->bindAccount($response['result'], false);
        return $response['result'];
    }

    private function bindAccount(array $row, bool $required = true): void
    {
        if (!array_key_exists('account_id', $row)) {
            if (!$required) { return; }
            throw new RuntimeException('Crypto.com account scope is inconsistent.');
        }
        $id = self::identity($row['account_id']);
        if ($this->captureAccountId !== null && $this->captureAccountId !== $id) {
            throw new RuntimeException('Crypto.com account scope is inconsistent.');
        }
        $this->captureAccountId = $id;
    }

    private function tradeEvidence(array $row): array
    {
        $this->bindAccount($row);
        self::spotEvidence($row);
        if (($row['journal_type'] ?? null) !== 'TRADING' || !in_array($row['side'] ?? null, ['BUY', 'SELL'], true)) {
            throw new RuntimeException('Crypto.com trade evidence is invalid.');
        }
        $id = self::identity($row['trade_id'] ?? null);
        $order = self::identity($row['order_id'] ?? null);
        $market = $this->spotMarket($row['instrument_name'] ?? null);
        [$ns, $ms] = self::timestamp($row, 'create_time_ns', 'create_time');
        $price = self::exactDecimal($row['traded_price'] ?? null);
        $amount = self::exactDecimal($row['traded_quantity'] ?? null);
        // Compute at the complete possible input scale, then apply M1's
        // exact-decimal boundary. Significant excess precision is rejected.
        $cost = self::exactDecimal(bcmul($price, $amount, 48));
        [, $fee, $sign] = self::signed($row['fees'] ?? null);
        if ($sign > 0) { throw new RuntimeException('Crypto.com rebates require explicit review.'); }
        $feeCurrency = $this->currencyCode($row['fee_instrument_name'] ?? null);
        // Only canonical private-trade fields reach CCXT's dual public/private
        // parser, so short public aliases cannot override private evidence.
        $native = ['trade_id' => $id, 'order_id' => $order, 'create_time' => $ms,
            'instrument_name' => $market['id'], 'side' => $row['side'],
            'traded_price' => $price, 'traded_quantity' => $amount,
            'fees' => $fee === '0' ? '0' : '-'.$fee, 'fee_instrument_name' => $row['fee_instrument_name']];
        try {
            $parsed = $this->parse_trade($native, $market);
            $parsed['id'] = $id;
            $parsed['order'] = $order;
            $parsed['timestamp'] = $ms;
            $parsed['symbol'] = $market['symbol'];
            $parsed['price'] = $price;
            $parsed['amount'] = $amount;
            $parsed['cost'] = $cost;
            $parsed['fee'] = ['currency' => $feeCurrency, 'cost' => $fee];
            $parsed['fees'] = [$parsed['fee']];
            $data = Normalize::trade($parsed);
        } catch (Throwable) {
            throw new RuntimeException('Crypto.com trade evidence is invalid.');
        }
        return ['id' => $id, 'timestamp_ns' => $ns, 'timestamp' => $ms, 'data' => $data];
    }

    private function ledgerEvidence(array $row): array
    {
        $this->bindAccount($row);
        self::spotEvidence($row);
        $id = self::identity($row['journal_id'] ?? null);
        [$ns, $ms] = self::timestamp($row, 'event_timestamp_ns', 'event_timestamp_ms');
        $type = $row['journal_type'] ?? null;
        if (!is_string($type) || !preg_match('/^[A-Z][A-Z0-9_]{0,47}$/D', $type)) {
            throw new RuntimeException('Crypto.com journal evidence is invalid.');
        }
        $currency = $this->currencyCode($row['instrument_name'] ?? null);
        [, $amount, $sign] = self::signed($row['transaction_qty'] ?? null);
        $trade = self::optionalIdentity($row['trade_id'] ?? null);
        $order = self::optionalIdentity($row['order_id'] ?? null);
        if (in_array($type, ['TRADING', 'TRADE_FEE'], true) && ($trade === null || $order === null)) {
            throw new RuntimeException('Crypto.com journal evidence is invalid.');
        }
        $data = ['id' => $id, 'type' => $type, 'currency' => $currency, 'amount' => $amount,
            'direction' => $sign < 0 ? 'out' : 'in', 'timestamp' => $ms, 'trade_id' => $trade, 'order_id' => $order];
        if (array_key_exists('transaction_cost', $row)) {
            $data['transaction_cost'] = self::signed($row['transaction_cost'])[0];
        }
        if (array_key_exists('realized_pnl', $row)) {
            $data['realized_pnl'] = self::signed($row['realized_pnl'])[0];
        }
        return ['id' => $id, 'timestamp_ns' => $ns, 'timestamp' => $ms, 'data' => $data];
    }

    private function orderEvidence(array $row): array
    {
        $this->bindAccount($row);
        self::spotEvidence($row);
        $id = self::identity($row['order_id'] ?? null);
        $market = $this->spotMarket($row['instrument_name'] ?? null);
        [, $ms] = self::timestamp($row, 'create_time_ns', 'create_time');
        $updated = self::integer($row['update_time'] ?? null);
        $type = $row['order_type'] ?? null;
        if ($updated < $ms || !in_array($type, ['LIMIT', 'MARKET'], true)
            || !in_array($row['side'] ?? null, ['BUY', 'SELL'], true)
            || (array_key_exists('code', $row) && !in_array($row['code'], [0, '0'], true))) {
            throw new RuntimeException('Crypto.com order evidence is invalid.');
        }
        $status = match ($row['status'] ?? null) {
            'NEW', 'PENDING', 'ACTIVE' => 'open', 'FILLED' => 'closed',
            'CANCELED' => 'canceled', 'REJECTED' => 'rejected', 'EXPIRED' => 'expired',
            default => throw new RuntimeException('Crypto.com order evidence is invalid.'),
        };
        $amount = self::exactDecimal($row['quantity'] ?? null);
        $filled = self::exactDecimal($row['cumulative_quantity'] ?? null);
        $cost = self::exactDecimal($row['cumulative_value'] ?? null);
        // Order totals have a separate sign convention from trade fees. The
        // collector must match this magnitude to every captured actual fee.
        [, $fee] = self::signed($row['cumulative_fee'] ?? null);
        $feeCurrency = $this->currencyCode($row['fee_instrument_name'] ?? null);
        $price = array_key_exists('limit_price', $row) ? self::exactDecimal($row['limit_price']) : null;
        if (($type === 'LIMIT' && ($price === null || bccomp($price, '0', 24) <= 0))
            || (bccomp($filled, '0', 24) === 0 && (bccomp($cost, '0', 24) !== 0 || bccomp($fee, '0', 24) !== 0))
            || (bccomp($filled, '0', 24) > 0 && bccomp($cost, '0', 24) <= 0)) {
            throw new RuntimeException('Crypto.com order evidence is invalid.');
        }
        try {
            $parsed = $this->parse_order($row, $market);
            // safe_order can infer missing totals. Use only the explicit,
            // independently validated exchange cumulative fields above.
            $parsed['id'] = $id;
            $parsed['symbol'] = $market['symbol'];
            $parsed['timestamp'] = $ms;
            $parsed['status'] = $status;
            $parsed['type'] = strtolower($type);
            $parsed['side'] = strtolower($row['side']);
            $parsed['amount'] = $amount;
            $parsed['filled'] = $filled;
            $parsed['cost'] = $cost;
            $parsed['price'] = $price;
            $parsed['clientOrderId'] = self::optionalIdentity($row['client_oid'] ?? null);
            $data = Normalize::order($parsed);
        } catch (Throwable) {
            throw new RuntimeException('Crypto.com order evidence is invalid.');
        }
        return ['order' => $data, 'fee_currency' => $feeCurrency, 'fee_amount' => $fee, 'updated_ms' => $updated];
    }

    private function fundingEvidence(array $row, string $kind): array
    {
        // Funding rows have no documented account_id. If one is supplied it
        // must still agree with every account-bound order, fill and journal.
        $this->bindAccount($row, false);
        self::spotEvidence($row);
        $id = self::identity($row['id'] ?? null);
        $currency = $this->currencyCode($row['currency'] ?? null);
        $ms = self::integer($row['create_time'] ?? null);
        $ns = bcmul((string)$ms, '1000000', 0);
        if (array_key_exists('create_time_ns', $row)) {
            [$ns] = self::timestamp($row, 'create_time_ns', 'create_time');
        }
        $updated = array_key_exists('update_time', $row) ? self::integer($row['update_time']) : null;
        if ($updated !== null && $updated < $ms) { throw new RuntimeException('Crypto.com funding evidence is invalid.'); }
        $statuses = $kind === 'deposit'
            ? ['0' => 'pending', '1' => 'ok', '2' => 'failed', '3' => 'pending']
            : ['0' => 'pending', '1' => 'pending', '2' => 'failed', '3' => 'pending', '4' => 'failed', '5' => 'ok', '6' => 'canceled'];
        $rawStatus = $row['status'] ?? null;
        if ((!is_string($rawStatus) && !is_int($rawStatus)) || !array_key_exists((string)$rawStatus, $statuses)) {
            throw new RuntimeException('Crypto.com funding status is unsupported.');
        }
        $status = $statuses[(string)$rawStatus];
        $amount = self::exactDecimal($row['amount'] ?? null);
        if ($status === 'ok' && bccomp($amount, '0', 24) <= 0) {
            throw new RuntimeException('Crypto.com funding evidence is invalid.');
        }
        if ($status === 'ok' && !array_key_exists('fee', $row)) {
            throw new RuntimeException('Crypto.com funding fee evidence is missing.');
        }
        $fee = array_key_exists('fee', $row) ? self::exactDecimal($row['fee']) : null;
        foreach (['fee_instrument_name', 'fee_currency'] as $field) {
            if (array_key_exists($field, $row) && $this->currencyCode($row[$field]) !== $currency) {
                throw new RuntimeException('Crypto.com funding fee evidence is missing.');
            }
        }
        $address = self::metadata($row['address'] ?? null);
        $txid = self::metadata($row['txid'] ?? null);
        // CCXT splits an address query at the first '='. Reject forms that
        // it would truncate, rather than silently changing a memo or tag.
        if ($address !== null && str_contains($address, '?')
            && !preg_match('/^[^?]+\?[A-Za-z0-9_]+=[^?=&]+$/D', $address)) {
            throw new RuntimeException('Crypto.com funding metadata is invalid.');
        }
        $native = ['id' => $id, 'currency' => $row['currency'], 'amount' => $amount,
            'fee' => $fee, 'status' => (string)$rawStatus, 'create_time' => $ms,
            'address' => $address ?? '', 'txid' => $txid];
        // The endpoint, not the presence of an optional client_wid, defines
        // the funding kind and its distinct status enumeration.
        if ($kind === 'withdrawal') { $native['client_wid'] = ''; }
        try {
            $parsed = $this->parse_transaction($native);
            $address = self::metadata($parsed['address'] ?? null);
            $tag = self::metadata($parsed['tag'] ?? null);
        } catch (Throwable) {
            throw new RuntimeException('Crypto.com funding metadata is invalid.');
        }
        $network = null;
        if (array_key_exists('network_id', $row) && $row['network_id'] !== null && $row['network_id'] !== '') {
            $nativeNetwork = self::metadata($row['network_id']);
            try { $network = self::metadata($this->network_id_to_code($nativeNetwork, $currency)); }
            catch (Throwable) { throw new RuntimeException('Crypto.com funding metadata is invalid.'); }
        }
        $data = ['id' => $id, 'type' => $kind, 'currency' => $currency, 'amount' => $amount,
            'timestamp' => $ms, 'status' => $status, 'updated' => $updated,
            'fee' => $fee === null ? null : ['currency' => $currency, 'cost' => $fee],
            'txid' => $txid, 'address' => $address, 'tag' => $tag, 'network' => $network];
        return ['id' => $id, 'timestamp_ns' => $ns, 'timestamp' => $ms, 'data' => $data];
    }

    private function spotMarket(mixed $instrument): array
    {
        $instrument = self::identity($instrument);
        $markets = $this->markets_by_id[$instrument] ?? null;
        if (!is_array($markets) || !array_is_list($markets) || count($markets) !== 1) {
            throw new RuntimeException('Crypto.com spot metadata is missing or ambiguous.');
        }
        $market = $markets[0];
        if (!is_array($market) || ($market['id'] ?? null) !== $instrument
            || ($market['spot'] ?? null) !== true || ($market['type'] ?? null) !== 'spot'
            || ($market['settle'] ?? null) !== null) {
            throw new RuntimeException('Crypto.com spot metadata is missing or ambiguous.');
        }
        foreach (['contract', 'swap', 'future', 'option'] as $flag) {
            if (array_key_exists($flag, $market) && !in_array($market[$flag], [false, null], true)) {
                throw new RuntimeException('Crypto.com spot metadata is missing or ambiguous.');
            }
        }
        try {
            $base = Normalize::currency($market['base'] ?? null);
            $quote = Normalize::currency($market['quote'] ?? null);
            if ($base === $quote || Normalize::symbol($market['symbol'] ?? null) !== $base.'/'.$quote) {
                throw new RuntimeException('Crypto.com spot metadata is missing or ambiguous.');
            }
        } catch (Throwable) { throw new RuntimeException('Crypto.com spot metadata is missing or ambiguous.'); }
        return $market;
    }

    /** A pair/contract instrument must never masquerade as a wallet currency. */
    private function currencyCode(mixed $native): string
    {
        if (!is_string($native) || !preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}$/D', $native)
            || isset($this->markets_by_id[$native]) || str_contains($native, '_')
            || (!preg_match('/^[A-Z0-9]+$/D', $native) && !isset($this->currencies_by_id[$native]))) {
            throw new RuntimeException('Crypto.com journal currency is ambiguous.');
        }
        try { return Normalize::currency($this->safe_currency_code($native)); }
        catch (Throwable) { throw new RuntimeException('Crypto.com journal currency is ambiguous.'); }
    }

    private static function spotEvidence(array $row): void
    {
        if (array_key_exists('fee_credits', $row) && self::signed($row['fee_credits'])[2] !== 0) {
            throw new RuntimeException('Crypto.com fee credits require explicit review.');
        }
        if (array_key_exists('realized_pnl', $row) && self::signed($row['realized_pnl'])[2] !== 0) {
            throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
        }
        foreach (['isolation_id', 'position_id'] as $field) {
            if (array_key_exists($field, $row) && !in_array($row[$field], [null, '', 0, '0'], true)) {
                throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
            }
        }
        foreach (['isolation_type', 'margin_mode'] as $field) {
            if (array_key_exists($field, $row) && !in_array($row[$field], [null, ''], true)) {
                throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
            }
        }
        foreach (['margin', 'is_margin', 'is_isolated'] as $field) {
            if (array_key_exists($field, $row) && !in_array($row[$field], [null, false, 0, '0'], true)) {
                throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
            }
        }
        if ((array_key_exists('spot_margin', $row) && $row['spot_margin'] !== 'SPOT')
            || (array_key_exists('leverage', $row) && !in_array(self::exactDecimal($row['leverage']), ['0', '1'], true))) {
            throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
        }
        foreach (['instrument_type', 'inst_type'] as $field) {
            if (array_key_exists($field, $row) && !in_array($row[$field], ['SPOT', 'CCY_PAIR'], true)) {
                throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
            }
        }
        if (array_key_exists('exec_inst', $row)) {
            if (!is_array($row['exec_inst']) || !array_is_list($row['exec_inst'])) {
                throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
            }
            foreach ($row['exec_inst'] as $instruction) {
                if ($instruction !== 'POST_ONLY') {
                    throw new RuntimeException('Crypto.com history contains unsupported margin or derivative evidence.');
                }
            }
        }
    }

    private static function timestamp(array $row, string $nanoField, string $milliField): array
    {
        $ns = self::integer($row[$nanoField] ?? null);
        $ms = self::integer($row[$milliField] ?? null);
        if (intdiv($ns, 1000000) !== $ms) {
            throw new RuntimeException('Crypto.com timestamp is missing or inconsistent.');
        }
        return [(string)$ns, $ms];
    }

    private static function integer(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/^(?:0|[1-9][0-9]{0,18})$/D', (string)$value)
            || bccomp((string)$value, (string)PHP_INT_MAX, 0) > 0) {
            throw new RuntimeException('Crypto.com timestamp is missing or inconsistent.');
        }
        return (int)$value;
    }

    private static function exactDecimal(mixed $value): string
    {
        if (!is_int($value) && !is_string($value)) {
            throw new RuntimeException('Crypto.com financial decimal is invalid.');
        }
        try { return Numbers::decimal($value); }
        catch (Throwable) { throw new RuntimeException('Crypto.com financial decimal is invalid.'); }
    }

    /** Canonical signed value, magnitude and sign. Negative zero is zero. */
    private static function signed(mixed $value): array
    {
        if (!is_string($value) && !is_int($value)) {
            throw new RuntimeException('Crypto.com financial decimal is invalid.');
        }
        $raw = (string)$value;
        $negative = str_starts_with($raw, '-');
        $amount = self::exactDecimal($negative ? substr($raw, 1) : $raw);
        $sign = bccomp($amount, '0', 24) === 0 ? 0 : ($negative ? -1 : 1);
        return [$sign < 0 ? '-'.$amount : $amount, $amount, $sign];
    }

    private static function identity(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || (string)$value === '' || strlen((string)$value) > 200
            || preg_match('/[\x00-\x20\x7f]/', (string)$value) || preg_match('/^0+$/D', (string)$value)
            || preg_match('/^-\d+$/D', (string)$value)) {
            throw new RuntimeException('Crypto.com exchange identity is missing or invalid.');
        }
        return (string)$value;
    }

    private static function optionalIdentity(mixed $value): ?string
    {
        return $value === null || $value === '' || $value === 0 || $value === '0' ? null : self::identity($value);
    }

    private static function metadata(mixed $value): ?string
    {
        if ($value === null || $value === '') { return null; }
        if ((!is_string($value) && !is_int($value)) || strlen((string)$value) > 512
            || preg_match('/[\x00-\x1f\x7f]/', (string)$value)) {
            throw new RuntimeException('Crypto.com funding metadata is invalid.');
        }
        return (string)$value;
    }
}

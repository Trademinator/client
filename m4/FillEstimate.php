<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M4\Decimal as D;

/** Observation timing only. An estimate is never evidence of a fill. */
final class FillEstimate
{
    /** Inputs are a pre-submission CCXT book, recent public trades and closed OHLCV rows. */
    public static function at(int $nowMs, string $side, string $limit, string $remaining,
        array $book, array $trades, array $candles = []): ?int
    {
        if ($nowMs < 0 || !in_array($side, ['buy','sell'], true)) { return null; }
        try {
            $limit = D::value($limit, true);
            $needed = D::value($remaining, true);
            $buy = $side === 'buy';
            $own = $book[$buy ? 'bids' : 'asks'] ?? [];
            $opposite = $book[$buy ? 'asks' : 'bids'] ?? [];
            if (!is_array($own) || !is_array($opposite) || !$own || !$opposite) { return null; }
            $best = Numbers::decimal($own[0][0] ?? null);
            $other = Numbers::decimal($opposite[0][0] ?? null);
            $direction = $buy ? 1 : -1;
            if (D::cmp(D::min($best, $other), '0') <= 0 || $direction * D::cmp($best, $other) >= 0) { return null; }

            // Use immediately executable depth first. Rest behind same-side size at better or equal prices.
            foreach ($opposite as $level) {
                if ($direction * D::cmp(Numbers::decimal($level[0] ?? null), $limit) > 0) { break; }
                $needed = D::sub($needed, Numbers::decimal($level[1] ?? null));
                if (D::cmp($needed, '0') <= 0) { return $nowMs; }
            }
            foreach ($own as $level) {
                if ($direction * D::cmp(Numbers::decimal($level[0] ?? null), $limit) < 0) { break; }
                $needed = D::add($needed, Numbers::decimal($level[1] ?? null));
            }
            $distance = $buy ? D::sub($best, $limit) : D::sub($limit, $best);
            $sample = self::recent($nowMs, $buy ? 'sell' : 'buy', $trades);
            if ($sample === null || (D::cmp($distance, '0') > 0 && D::cmp($sample[2], '0') <= 0)) {
                $sample = self::bars($nowMs, $candles);
            }
            if ($sample === null) { return null; }
            [$span, $volume, $range] = $sample;
            // Queue depletion and movement toward the limit can occur in parallel.
            $delay = D::div(D::mul($needed, $span), $volume);
            if (D::cmp($distance, '0') > 0) {
                if (D::cmp($range, '0') <= 0) { return null; }
                $delay = D::max($delay, D::div(D::mul($distance, $span), $range));
            }
            $delay = D::max('1', D::step($delay, '1', true));
            return D::cmp($delay, (string)(PHP_INT_MAX - $nowMs)) <= 0 ? $nowMs + (int)$delay : null;
        } catch (\InvalidArgumentException|\RuntimeException) {
            // Incomplete optional market evidence must not interrupt order processing.
            return null;
        }
    }

    /** @return array{string,string,string}|null Milliseconds, aggressor volume, price range. */
    private static function recent(int $now, string $aggressor, array $trades): ?array
    {
        $seen = [];
        $first = $now; $last = 0; $low = null; $high = '0'; $volume = '0';
        foreach (array_slice($trades, -1000) as $trade) {
            $time = $trade['timestamp'] ?? null;
            if (!is_int($time) || $time < max(0, $now - 3600000) || $time > $now
                || ($trade['side'] ?? null) !== $aggressor) { continue; }
            $id = $trade['id'] ?? null;
            if (is_int($id) || (is_string($id) && $id !== '')) {
                if (isset($seen[$id])) { continue; }
                $seen[$id] = true;
            }
            $amount = Numbers::decimal($trade['amount'] ?? null);
            $price = Numbers::decimal($trade['price'] ?? null);
            if (D::cmp($amount, '0') <= 0 || D::cmp($price, '0') <= 0) { continue; }
            $first = min($time, $first); $last = max($time, $last);
            $low = D::min($low ?? $price, $price); $high = D::max($high, $price);
            $volume = D::add($volume, $amount);
        }
        return $last > $first ? [(string)($now - $first), $volume, D::sub($high, $low)] : null;
    }

    /** Sparse tape fallback. Closed bars lack side, so assign half the volume to each direction. */
    private static function bars(int $now, array $candles): ?array
    {
        $rows = array_slice($candles, -3);
        $first = $rows[0][0] ?? null; $second = $rows[1][0] ?? null;
        if (!is_int($first) || !is_int($second) || $first < 0 || $second <= $first || $second >= $now) { return null; }
        $period = $second - $first;
        $volume = $range = '0';
        foreach ($rows as $i => $row) {
            if (($row[0] ?? null) !== $first + $i * $period || $row[0] > $now - $period) { return null; }
            $spread = D::sub(Numbers::decimal($row[2] ?? null), Numbers::decimal($row[3] ?? null));
            if (D::cmp($spread, '0') < 0) { return null; }
            $range = D::add($range, $spread);
            $volume = D::add($volume, Numbers::decimal($row[5] ?? null));
        }
        $opposing = D::div($volume, '2');
        if ($now - $row[0] >= 2 * $period || D::cmp($opposing, '0') <= 0) { return null; }
        return [(string)($period * count($rows)), $opposing, $range];
    }
}

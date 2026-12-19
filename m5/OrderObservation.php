<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Throwable;
use Trademinator\Client\M4\Decimal as D;

/** Read-only monitoring metadata for one supervised job. Never an accounting or execution input. */
final class OrderObservation
{
    private array $accepted = [];
    private bool $walletReviewed = false;
    private bool $partialSeen = false;
    private array $visible=[];
    public function visible():array { return $this->visible; }

    public function closed(string $id):void
    {
        unset($this->accepted[$id]);
        $this->visible=array_values(array_filter($this->visible,static fn($row)=>$row['id']!==$id));
    }

    public function sawPartial(): bool { return $this->partialSeen; }
    public function markWalletReviewed(): void { $this->walletReviewed = true; }
    public function walletReviewed(): bool { return $this->walletReviewed; }

    /** Capture each acknowledgement independently, including a terminal Main before an open Backup. */
    public function submitted(array $row, array $order, callable $strategy, int $atMs): void
    {
        if ($row['status'] === 'partially_filled') { $this->partialSeen = true; }
        $eta = null;
        if ($strategy instanceof StrategyProvider && in_array($row['status'], ['open', 'partially_filled'], true)) {
            try {
                $remaining = D::sub($order['quantity'], D::value($row['filled'] ?? null));
                $eta = $strategy->estimateFill($atMs, $order['side'], $order['price'], $remaining);
            } catch (Throwable) {
                // Optional timing evidence must never invalidate a confirmed order or gate the Backup.
            }
        }
        if (isset($order['role']) && in_array($row['status'],['open','partially_filled'],true)) {
            $this->visible[]=['id'=>$row['id'],'role'=>$order['role'],'price'=>$order['price'],'side'=>$order['side'],
                'remaining'=>D::sub($order['quantity'],$row['filled']??'0'),'eta'=>$eta];
        }
        $this->accepted[$row['id']] = ['status' => $row['status'], 'eta' => $eta];
    }

    /** Indices use the same lexical order as Journal::mark, without publishing private IDs. */
    public function afterEvaluation(): array
    {
        ksort($this->accepted, SORT_STRING);
        $statuses = array_column($this->accepted, 'status');
        $estimates = [];
        foreach (array_values($this->accepted) as $i => $row) {
            if ($row['eta'] !== null) { $estimates[$i] = $row['eta']; }
        }
        return self::summary($statuses, count($statuses)) + ['fill_estimates_ms' => $estimates];
    }

    /** Query the scoped market once. Resolve missing journal orders and incomplete rows explicitly. */
    public function read(ExchangePort $venue, array $market, array $known, Closure $guard): array
    {
        $guard($market);
        $listed = $venue instanceof CcxtExchange
            ? $venue->openOrderStates($market)
            : array_fill_keys($venue->openOrders($market), null);
        // Even if an unrelated detail read fails, positive partial evidence is useful.
        // Only a complete result may clear the previous observation.
        $this->partialSeen = in_array('partially_filled', $listed, true);
        $ids = array_unique([...$known, ...array_map('strval', array_keys($listed))], SORT_STRING);
        $statuses = [];
        foreach ($ids as $id) {
            $status = $listed[$id] ?? null;
            if ($status === null) {
                $guard($market);
                $row = $venue->order($market, $id);
                if (($row['id'] ?? null) !== $id || ($row['symbol'] ?? null) !== $market['symbol']
                    || !in_array($row['status'] ?? null, ['open', 'partially_filled', 'filled', 'cancelled', 'expired', 'rejected'], true)) {
                    throw new RuntimeException('Unverified order observation.');
                }
                $status = $row['status'];
                if ($status === 'partially_filled') { $this->partialSeen = true; }
            }
            $statuses[] = $status;
        }
        $guard($market);
        return self::summary($statuses, count($known));
    }

    private static function summary(array $statuses, int $knownCount): array
    {
        $open = false;
        $indices = [];
        foreach ($statuses as $i => $status) {
            if (in_array($status, ['open', 'partially_filled'], true)) {
                $open = true;
                if ($i < $knownCount) { $indices[] = $i; }
            }
        }
        return ['open' => $open, 'partial' => in_array('partially_filled', $statuses, true), 'open_indices' => $indices];
    }
}

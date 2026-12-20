<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** Translate the simulator's order state into observation deadlines without changing the ledger. */
final class PaperChecks
{
    public readonly MarketChecks $schedule;
    public ?int $preCheckedAt = null;
    public ?int $observedAt = null;
    private array $estimates = [];
    private array $trades = [];
    private array $queueOrigins = [];
    private readonly int $startedMs;

    public function takeQueueOrigins(): array
    {
        $rows = $this->queueOrigins;
        $this->queueOrigins = [];
        return $rows;
    }

    public function __construct(private readonly string $symbol, int $periodMs, int $nowMs)
    {
        $this->startedMs = $nowMs;
        $this->schedule = new MarketChecks($periodMs, $nowMs);
        $this->schedule->plan($nowMs);
    }

    public function captured(int $nowMs, int $observedAt, array $trades, array $reasons): void
    {
        $this->observedAt = $observedAt;
        if (in_array('pre_evaluation', $reasons, true)) { $this->preCheckedAt = $nowMs; }
        $this->trades = array_slice($trades, -1000);
    }

    public function evaluated(int $nowMs, int $nextMs): void
    {
        $this->preCheckedAt = null;
        $this->schedule->evaluated($nowMs);
        $this->schedule->plan($nextMs);
    }

    public function estimate(string $id):?int { return $this->estimates[$id]??null; }

    public function update(array $state, int $nowMs): array
    {
        $open = [];
        $partial = false;
        foreach ($state['orders'] as $id => $order) {
            if ($order['symbol'] !== $this->symbol || !Engine::open($order)) { continue; }
            if (Decimal::cmp($order['filled'], '0') > 0) { $partial = true; }
            // A null estimate is also remembered. Never move a target on each refresh.
            $open[$id] = array_key_exists($id, $this->estimates) ? $this->estimates[$id]
                : FillEstimate::at(max($nowMs, $order['accept_at_ms']), $order['side'], $order['price'],
                    $order['remaining'], $state['books'][$this->symbol] ?? [], $this->trades,
                    $state['candles'][$this->symbol] ?? []);
            // Preserve the first estimate separately. A restart must never manufacture a placement estimate.
            if (!array_key_exists($id, $this->estimates) && ($order['created_at_ms'] ?? -1) >= $this->startedMs) {
                try {
                    $book = $state['books'][$this->symbol] ?? [];
                    $side = $order['side'] === 'buy' ? 'bids' : 'asks';
                    $order['queue'] = '0';
                    foreach ($book[$side] ?? [] as [$price, $size]) {
                        if (Decimal::cmp($price, $order['price']) === 0) {
                            $order['queue'] = Decimal::add($order['queue'], $size);
                        }
                    }
                    $position = \Trademinator\Client\M6\OrderHistory::queue($order, $book, [], true);
                    $this->queueOrigins[$id] = ['original_eta'=>$open[$id], 'original_ahead'=>$position['ahead'] ?? null];
                } catch (\Throwable) { /* Optional visual evidence cannot change observation deadlines. */ }
            }
        }
        $this->estimates = $open;
        $this->schedule->orders($partial, $nowMs, $open);
        return ['partial'=>$partial, 'fill_estimates_ms'=>array_values(array_filter($open, 'is_int'))];
    }
}

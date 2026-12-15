<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;
use Trademinator\Client\M3\Accounting;
use Trademinator\Client\M3\CryptocomHistory;
use Trademinator\Client\M3\Reconciler;

/**
 * Bridge to the existing M3 financial authority. The injected snapshot provider
 * must supply the complete, freshly priced M3 account snapshot, not a cached
 * status, an open-orders list, or an independently maintained ledger.
 */
final class Comptability implements AccountingPort
{
    private readonly Reconciler $reconciler;
    private readonly Accounting $accounting;
    private readonly Ledger $ledger;
    private array $verifiedRevision=[];
    public function __construct(private readonly Database $db,private readonly array $settings,private readonly Closure $snapshot)
    {
        $this->reconciler=new Reconciler($db);$this->accounting=new Accounting($db);$this->ledger=new Ledger($db);
    }

    private function market(array $m): array
    {
        $row=$this->accounting->rows('SELECT m.* FROM markets m JOIN exchange_accounts a ON a.id=m.account_id
            WHERE m.account_id=? AND a.exchange=? AND m.symbol=?',[$m['account_id'],$m['exchange'],$m['symbol']])[0]??null;
        if ($row===null || $row['state']!=='ACTIVE') { throw new RuntimeException('Live evaluation requires an active registered market.'); }
        return $row;
    }

    public function reconcile(array $market,array $exchangeIds,int $afterMs): array
    {
        $m=$this->market($market);$account=$m['account_id'];
        if (($this->settings['account_id']??null)!==$account) { throw new RuntimeException('M3 accounting scope mismatch.'); }
        $this->reconciler->invalidate($account);
        $context=$this->reconciler->context($account,$this->settings);
        // Never use an overlap-only cursor for uncertain submission recovery.
        $context['transfer_since_ms']=$context['since_ms'];
        foreach ($exchangeIds as $id) {
            if (isset($context['known_orders'][$id]) && $context['known_orders'][$id]!==$m['symbol']) {
                throw new RuntimeException('Exchange order identity conflicts with M3 account scope.');
            }
            $context['known_orders'][$id]=$m['symbol'];
        }
        $batch=($this->snapshot)($account,$context);
        if (($batch['complete']??null)!==true || !is_int($batch['started_at_ms']??null)
            || $batch['started_at_ms']<$afterMs || !is_int($batch['at_ms']??null) || $batch['at_ms']<$batch['started_at_ms']
            || !is_array($batch['orders']??null)) {
            throw new RuntimeException('Fresh complete M3 account snapshot required after cancellation.');
        }
        if ($market['exchange']==='kraken' && (($batch['kraken_trade_ledger_verified']??null)!==true
            || ($batch['kraken_transfer_history_verified']??null)!==true)) {
            throw new RuntimeException('Kraken requires verified trade ledger fees and transfer history for live reconciliation.');
        }
        if ($market['exchange']==='cryptocom') {
            CryptocomHistory::requireSnapshot($batch,$context);
        }
        $terminal=[];
        foreach ($batch['orders'] as $order) {
            if (($order['symbol']??null)!==$m['symbol']) { continue; }
            if (in_array($order['status']??null,['open','partially_filled'],true)) {
                throw new RuntimeException('M3 snapshot still contains an open market order.');
            }
            if (in_array($order['status']??null,['filled','cancelled','expired','rejected'],true)) { $terminal[(string)$order['id']]=true; }
        }
        foreach ($exchangeIds as $id) {
            if (!isset($terminal[$id])) { throw new RuntimeException('M3 snapshot lacks terminal evidence for an observed exchange order.'); }
        }
        $this->reconciler->validateInventory($account,$batch,$this->settings);
        $result=$this->reconciler->apply($account,$batch,$this->settings);
        $state=$this->ledger->marketState($m['id']);
        if (($result['reconciled']??null)!==true || !$this->ledger->accountState($account)['reconciled']
            || $state['open_orders']!==0 || !$state['acquisition_cost_known'] || bccomp($state['unmatched_sell_quantity'],'0',24)!==0) {
            throw new RuntimeException('M3 accounting is not ready for a market signal.');
        }
        $this->verifiedRevision[$account]=$this->db->revision($account);
        return ['reconciled'=>true,'balances'=>$result['balances'],'at_ms'=>$batch['at_ms']];
    }

    public function invalidate(array $market): void
    {
        $this->reconciler->invalidate($this->market($market)['account_id']);
    }

    public function assertCurrent(array $market): void
    {
        $account=$this->market($market)['account_id'];
        if (($this->verifiedRevision[$account]??null)!==$this->db->revision($account)) {
            throw new RuntimeException('Comptability changed during the live evaluation.');
        }
    }

    public function sellCapacity(array $market,string $price,array $rules,string $minimumProfit,string $reservedBase): string
    {
        $this->assertCurrent($market);
        $m=$this->market($market);
        return $this->accounting->profitableSellCapacity($m['account_id'],$m['id'],$price,Rules::sizingFee($rules),
            $rules['fee_asset']==='either'?'either':Rules::feeAsset($rules,'sell'),$minimumProfit,$reservedBase);
    }
}

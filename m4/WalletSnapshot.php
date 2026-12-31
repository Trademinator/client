<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M2\CommercialState;
use Trademinator\Client\M4\Decimal as D;

/** Reads a completed reconciliation; never changes a real wallet or order. */
final class WalletSnapshot
{
    public static function read(string $directory,array $config,string $account,int $after,int $now):?array
    {
        $database=new Database($directory.'/client.sqlite',readOnly:true);$db=$database->pdo();
        $db->beginTransaction();
        try {
            $q=$db->prepare('SELECT * FROM exchange_accounts WHERE id=? AND exchange=?');
            $q->execute([$account,$config['execution_exchange']]);$row=$q->fetch();
            if (!$row) { throw new RuntimeException('Select a connected account on this exchange.'); }
            $wallet=CommercialState::read(CommercialState::directory($directory).'/wallet-'.hash('sha256',$account).'.json');
            if (($wallet['account_id']??null)!==$account || ($wallet['at_ms']??0)<$after
                || $now-($wallet['at_ms']??0)>60000 || ($wallet['at_ms']??PHP_INT_MAX)>$now
                || ($wallet['revision']??null)!==(int)$row['revision']
                || $row['reconciled_revision']===null || $row['reconciled_revision']!==$row['revision']) { return null; }
            $balances=$reserves=[];
            foreach ($wallet['balances'] as $currency=>$balance) {
                $balances[$currency]=D::value($balance['total']);$reserves[$currency]=D::value($balance['used']);
                if (D::cmp(D::add($balance['free'],$balance['used']),$balance['total'])!==0) {
                    throw new RuntimeException('Exchange wallet is inconsistent; paper account was not reset.');
                }
            }
            $ledger=new Ledger($database);$lots=[];$totals=[];
            $q=$db->prepare('SELECT id,symbol,base_currency FROM markets WHERE account_id=?');$q->execute([$account]);
            foreach ($q->fetchAll() as $market) {
                $currency=$market['base_currency'];
                foreach ($ledger->marketLots($market['id']) as $lot) {
                    $quantity=D::value($lot['quantity']);
                    if (D::cmp($quantity,'0')<=0) { continue; }
                    $lots[]=['id'=>'exchange-lot-'.count($lots),'symbol'=>$market['symbol'],'currency'=>$currency,
                        'remaining'=>$quantity,'unit_cost'=>$lot['unit_cost'],
                        'rates'=>$lot['unit_cost']===null?[]:[$market['symbol']=>['price'=>$lot['unit_cost']]],
                        'acquired_at_ms'=>(int)(strtotime($lot['acquired_at'])*1000)];
                    $totals[$currency]=D::add($totals[$currency]??'0',$quantity);
                }
            }
            // Unknown acquisition costs stay unknown. They cannot authorize an automatic sale.
            foreach ($balances as $currency=>$quantity) {
                $left=D::sub($quantity,$totals[$currency]??'0');
                if (D::cmp($left,'0')<0) { throw new RuntimeException('Exchange inventory exceeds the reconciled wallet.'); }
                if (D::cmp($left,'0')>0) {
                    $lots[]=['id'=>'exchange-lot-'.count($lots),'symbol'=>$currency.'/'.$config['reporting_currency'],
                        'currency'=>$currency,'remaining'=>$left,'unit_cost'=>null,'rates'=>[],'acquired_at_ms'=>$wallet['at_ms']];
                }
            }
            usort($lots,static fn($a,$b)=>[$a['acquired_at_ms'],$a['id']]<=>[$b['acquired_at_ms'],$b['id']]);
            $q=$db->prepare("SELECT o.*,m.symbol FROM orders o JOIN markets m ON m.id=o.market_id WHERE o.account_id=? AND o.status IN ('open','partially_filled') ORDER BY o.occurred_at,o.id");
            $q->execute([$account]);$orders=[];$allocated=[];
            foreach ($q->fetchAll() as $order) {
                $symbol=$order['symbol'];
                if (!isset($config['markets'][$symbol])) {
                    throw new RuntimeException('Active exchange order in '.$symbol.' has no paper market. Add this market before resetting.');
                }
                $price=D::value($order['price'],true);$remaining=D::value($order['remaining_quantity'],true);
                [$base,$quote]=explode('/',$symbol);$side=strtolower($order['side']);
                $currency=$side==='buy'?$quote:$base;$unit=$side==='buy'?$price:'1';
                $held=D::mul($remaining,$unit);
                if (D::cmp($held,$reserves[$currency]??'0')>0) {
                    throw new RuntimeException('Open order reservations differ from the wallet; retry after synchronization.');
                }
                $reserves[$currency]=D::sub($reserves[$currency],$held);$allocations=[];
                if ($side==='sell') {
                    $needed=$remaining;
                    foreach (array_reverse($lots,true) as $i=>$lot) {
                        if ($lot['currency']!==$base) { continue; }
                        $take=D::min($needed,D::sub($lot['remaining'],$allocated[$i]??'0'));
                        if (D::cmp($take,'0')<=0) { continue; }
                        $allocations[$i]=$take;$allocated[$i]=D::add($allocated[$i]??'0',$take);$needed=D::sub($needed,$take);
                        if (D::cmp($needed,'0')===0) { break; }
                    }
                    if (D::cmp($needed,'0')!==0) { throw new RuntimeException('Open sell order exceeds available inventory.'); }
                }
                $id='exchange-'.hash('sha256',$symbol.'|'.$order['exchange_order_id']);
                $orders[$id]=['id'=>$id,'exchange_order_id'=>$order['exchange_order_id'],'symbol'=>$symbol,'side'=>$side,
                    'role'=>'main','parent'=>null,'price'=>$price,'quantity'=>$order['quantity'],'remaining'=>$remaining,
                    'filled'=>$order['filled_quantity'],'status'=>'open','created_at_ms'=>(int)(strtotime($order['occurred_at'])*1000),
                    'accept_at_ms'=>$wallet['at_ms'],'evaluation_at_ms'=>$now+$config['markets'][$symbol]['evaluation_ms'],
                    'cancel_at_ms'=>null,'closed_at_ms'=>null,'reserve_currency'=>$currency,'reserve_unit'=>$unit,
                    'allocations'=>$allocations,'queue'=>null,'rested'=>false,'snapshot_order'=>true];
            }
            return ['account'=>$account,'at_ms'=>$wallet['at_ms'],'balances'=>$balances,'reserves'=>$reserves,'lots'=>$lots,'orders'=>$orders];
        } finally { $db->rollBack(); }
    }
}

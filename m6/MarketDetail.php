<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use Trademinator\Client\M4\{Decimal as D,Engine};

final class MarketDetail
{
    private static function percent(string $value,string $basis):?string
    {
        if (D::cmp($basis,'0')<=0) { return null; }
        return D::mul(D::div($value,$basis),'100');
    }

    /** Aggregate confirmed matches only. A fill's net proceeds are shared in proportion to base consumed. */
    public static function sales(array $fills,array $lots,string $symbol):array
    {
        $sales=[];$basis='0';$profit='0';
        $remaining=array_column($lots,'remaining','id');
        foreach ($fills as $f) {
            if ($f['symbol']!==$symbol || $f['side']!=='sell' || !isset($f['realized_profit']) || !$f['allocations']) { continue; }
            $id=$f['order_id'];
            $sales[$id]??=['id'=>$id,'quantity'=>'0','cost'=>'0','profit'=>'0','matches'=>[]];
            $sale=&$sales[$id];
            $sale['quantity']=D::add($sale['quantity'],$f['quantity']);
            $cost=$units='0';
            foreach ($f['allocations'] as $a) {
                $cost=D::add($cost,$a['cost']);$units=D::add($units,$a['quantity']);
            }
            $net=D::add($cost,$f['realized_profit']);
            $left=$net;
            foreach ($f['allocations'] as $i=>$a) {
                $proceeds=$i===array_key_last($f['allocations'])?$left:D::div(D::mul($net,$a['quantity']),$units);
                $left=D::sub($left,$proceeds);
                $gain=D::sub($proceeds,$a['cost']);
                $sale['matches'][]=$a+['remaining'=>$remaining[$a['lot_id']]??null,'profit'=>$gain,
                    'percent'=>self::percent($gain,$a['cost']),'price'=>$f['price']];
            }
            $basis=D::add($basis,$cost);$profit=D::add($profit,$f['realized_profit']);
            $sale['cost']=D::add($sale['cost'],$cost);
            $sale['profit']=D::add($sale['profit'],$f['realized_profit']);
            $sale['percent']=self::percent($sale['profit'],$sale['cost']);
            unset($sale);
        }
        return ['sales'=>array_values($sales),'profit'=>$profit,'cost'=>$basis,'percent'=>self::percent($profit,$basis)];
    }

    /** Read confirmed lot receipts only. Unknown-cost sales never enter the return denominator. */
    public static function live(\Trademinator\Client\M1\Database $db,array $market,array $orders,string $current,int $next):array
    {
        $query=$db->pdo()->prepare("SELECT id,exchange_order_id,metadata_json FROM orders WHERE market_id=? AND account_id=? AND side='SELL' ORDER BY occurred_at,id");
        $query->execute([$market['id'],$market['account_id']]);
        $fills=[];$lots=[];
        foreach ($query as $row) {
            $meta=json_decode($row['metadata_json'],true,512,JSON_THROW_ON_ERROR)['m3']??[];
            foreach ($meta['fills']??[] as $fill) {
                $receipt=$meta['profit_accounting']['sell:'.$row['id'].':'.$fill['id']]??null;
                if($receipt!==null){$receipt=\Trademinator\Client\M3\ReceiptStore::read($db->pdo(),$receipt);}
                if (!isset($receipt['realized_profit'],$receipt['total_basis']) || !$receipt['matches']) { continue; }
                $fills[]=['symbol'=>$market['symbol'],'order_id'=>$row['exchange_order_id'],'side'=>'sell',
                    'quantity'=>$fill['amount'],'price'=>$fill['price'],'allocations'=>$receipt['matches'],
                    'realized_profit'=>$receipt['realized_profit']];
            }
        }
        foreach ((new \Trademinator\Client\M1\Ledger($db))->marketLots($market['id']) as $lot) {
            $lots[]=['id'=>$lot['source_key'],'remaining'=>$lot['quantity']];
        }
        $report=self::sales($fills,$lots,$market['symbol']);
        $report['sales']=array_slice($report['sales'],-5);
        foreach ($orders as &$order) {
            $order['distance']=D::sub($order['price'],$current);
            $order['percent']=self::percent($order['distance'],$current);
        }
        unset($order);
        return compact('current','orders','next')+$report;
    }

    public static function paper(array $state,string $symbol,int $next):array
    {
        $book=$state['books'][$symbol]??null;
        if (!$book) { return []; }
        $current=D::div(D::add($book['asks'][0][0],$book['bids'][0][0]),'2');
        $orders=[];
        foreach ($state['orders'] as $order) {
            if ($order['symbol']!==$symbol || !Engine::open($order)) { continue; }
            $gap=D::sub($order['price'],$current);
            $orders[]=array_intersect_key($order,array_flip(['id','role','side','remaining','price','parent','status']))
                +['distance'=>$gap,'percent'=>self::percent($gap,$current)];
        }
        $report=self::sales($state['fills'],$state['lots'],$symbol);
        $report['sales']=array_slice($report['sales'],-5);
        return compact('current','orders','next')+$report;
    }
}

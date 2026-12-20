<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use PDO;
use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Numbers,Profit};
use Trademinator\Client\M4\{Decimal as D,Engine};

/** Read-only, quantity-specific SELL previews. Never create an order or change its allocation. */
final class ChartProfit
{
    private static function requireEvidence(bool $valid):void
    {
        if (!$valid) { throw new RuntimeException('profit_unavailable'); }
    }

    public static function estimate(PDO $db,string $dir,array $args):array
    {
        try {
            $qty=D::value($args['quantity']??null,true);
            self::requireEvidence(isset($args['mode'],$args['account'],$args['symbol'])
                && is_string($args['account']) && is_string($args['symbol'])
                && preg_match('/^[A-Z0-9._-]+\/[A-Z0-9._-]+$/D',$args['symbol'])===1);
            [$inventory,$rules]=match($args['mode']) {
                'paper'=>self::paper($dir,$args,$qty),
                'live'=>self::live($db,$dir,$args,$qty),
                default=>throw new RuntimeException('profit_unavailable')
            };
            return self::quote($inventory,$rules,$qty);
        } catch (\Throwable) { return ['unavailable'=>true]; }
    }

    private static function paper(string $dir,array $a,string $qty):array
    {
        $file=$dir.'/paper/paper.sqlite';
        self::requireEvidence(!is_link(dirname($file)) && is_file($file)
            && !str_starts_with($a['account'],'damaged-') && !empty($a['simulation']));
        foreach (['','-journal','-wal','-shm'] as $suffix) { self::requireEvidence(!is_link($file.$suffix)); }
        $reader=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY]);
        $reader->exec('PRAGMA busy_timeout=0; PRAGMA query_only=ON; PRAGMA trusted_schema=OFF');
        $q=$reader->prepare('SELECT config,state FROM runs WHERE id=? AND simulation_uuid=?');
        $q->execute([$a['account'],$a['simulation']]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        self::requireEvidence((bool)$row);
        $config=Numbers::decode($row['config']);
        $state=Numbers::decode($row['state']);
        $symbol=$a['symbol'];
        self::requireEvidence(isset($config['markets'][$symbol],$state['orders'],$state['lots']));
        $reserved=[];
        $selected=null;
        foreach ($state['orders'] as $o) {
            if ($o['symbol']!==$symbol || $o['side']!=='sell' || !Engine::open($o)) { continue; }
            if (($a['order']??'')===$o['id']) {
                self::requireEvidence(D::cmp($qty,$o['remaining'])===0);
                $selected=$o['allocations'];
            } else {
                foreach ($o['allocations'] as $i=>$amount) { $reserved[$i]=D::add($reserved[$i]??'0',$amount); }
            }
        }
        self::requireEvidence(($a['order']??'')==='' || $selected!==null);
        [$base,$quote]=explode('/',$symbol);
        $scope=$config['account']??$a['account'];
        $lots=[];
        foreach (array_reverse($state['lots'],true) as $i=>$lot) {
            if ($lot['symbol']!==$symbol) { continue; }
            $free=D::sub($lot['remaining'],$reserved[$i]??'0');
            $used=$selected===null?$free:($selected[$i]??'0');
            self::requireEvidence(D::cmp($used,$free)<=0 && D::cmp($used,'0')>=0);
            if (D::cmp($used,'0')===0) { continue; }
            self::requireEvidence(isset($lot['unit_cost']));
            $cost=D::mul($used,$lot['unit_cost']);
            $lots[]=['lot_id'=>$lot['id'],'scope_id'=>$scope,'base_currency'=>$base,'quote_currency'=>$quote,
                'acquired_at'=>Numbers::iso($i+1),'lifo_key'=>sprintf('%020d',$i),'basis_id'=>$lot['id'],
                'acquisition_quantity'=>$used,'acquisition_cost'=>$cost,'remaining_quantity'=>$used,'remaining_cost'=>$cost];
        }
        return [['scope_id'=>$scope,'base_currency'=>$base,'quote_currency'=>$quote,'lots'=>$lots],
            $config['markets'][$symbol]];
    }

    private static function live(PDO $db,string $dir,array $a,string $qty):array
    {
        self::requireEvidence(empty($a['simulation']));
        $q=$db->prepare('SELECT m.id,m.base_currency,m.quote_currency,e.exchange,e.revision
            FROM markets m JOIN exchange_accounts e ON e.id=m.account_id
            WHERE m.account_id=? AND m.symbol=? AND e.reconciled_revision=e.revision');
        $q->execute([$a['account'],$a['symbol']]);
        $m=$q->fetch(PDO::FETCH_ASSOC);
        self::requireEvidence((bool)$m);
        $key=hash('sha256',json_encode([$a['account'],$m['exchange'],$a['symbol']],JSON_THROW_ON_ERROR));
        $path=$dir.'/live/depth-'.$key.'.json';
        self::requireEvidence(is_file($path) && !is_link($path) && !is_link(dirname($path)) && filesize($path)<=16384);
        $book=Numbers::decode(file_get_contents($path));
        $now=(int)(microtime(true)*1000);
        self::requireEvidence(isset($book['time_ms'],$book['until'],$book['rule'],$book['bids'][0])
            && $book['time_ms']<=$now && $book['until']>$now);
        $ledgerDb=new Database($dir.'/client.sqlite',true);
        $reader=$ledgerDb->pdo();
        $reader->beginTransaction();
        self::requireEvidence($ledgerDb->revision($a['account'])===(int)$m['revision']);
        $orders=$reader->prepare("SELECT o.market_id,o.exchange_order_id,o.remaining_quantity,o.side
            FROM orders o JOIN markets m ON m.id=o.market_id AND m.account_id=o.account_id
            WHERE o.account_id=? AND o.status IN ('open','partially_filled') AND
            ((o.side='SELL' AND m.base_currency=?) OR (o.side='BUY' AND m.quote_currency=?))");
        $base=$m['base_currency'];
        $orders->execute([$a['account'],$base,$base]);
        $held=$orders->fetchAll();
        // A simultaneous spend leaves the actual next LIFO prefix uncertain.
        if (($a['order']??'')!=='') {
            self::requireEvidence(count($held)===1 && $held[0]['market_id']===$m['id'] && $held[0]['side']==='SELL'
                && $held[0]['exchange_order_id']===$a['order'] && D::cmp($held[0]['remaining_quantity'],$qty)===0);
        } else { self::requireEvidence(!$held); }
        $markets=$reader->prepare('SELECT id,quote_currency FROM markets WHERE account_id=? AND base_currency=?');
        $markets->execute([$a['account'],$base]);
        $ledger=new Ledger($ledgerDb);
        $lots=[];
        foreach ($markets as $market) {
            foreach ($ledger->marketLots($market['id']) as $lot) {
                $origin=$lot['origin']??[];
                while (isset($origin['acquisition'])) { $origin=$origin['acquisition']; }
                if (!empty($origin['estimated']) && ($origin['basis']['source']??null)!=='user') {
                    $lot['cost_amount']=$lot['acquisition_cost']=null;
                }
                $lots[]=$lot+['quote_currency'=>$market['quote_currency']];
            }
        }
        $reader->rollBack();
        return [Profit::inventory($lots,$a['account'],$base,$m['quote_currency']),$book['rule']];
    }

    private static function quote(array $inventory,array $rules,string $qty):array
    {
        foreach (['fee_asset','taker_fee','amount_step','tick_size','minimum_profit'] as $key) {
            self::requireEvidence(isset($rules[$key]));
        }
        $step=D::value($rules['tick_size'],true);
        self::requireEvidence(D::cmp(D::step($qty,D::value($rules['amount_step'],true)),$qty)===0);
        $calc=Profit::calculator();
        $mode=$calc->feeMode(['side'=>'sell','fee_mode'=>$rules['fee_asset']])['fee_mode'];
        self::requireEvidence(in_array($mode,['base','quote'],true));
        $rate=D::value($rules['taker_fee']);
        $min=D::value($rules['minimum_profit']);
        $fee=['fee_rate'=>$rate,'fee_mode'=>$mode];
        $debit=$calc->reservation(['sold_base'=>$qty]+$fee)['base_debit'];
        $result=$calc->consume($inventory+['base_debit'=>$debit]);
        self::requireEvidence(isset($result['total_basis']) && $result['matches']!==[]);
        $total=$result['total_basis'];
        $basis=D::div($total,$debit);
        $u=$mode==='base'?D::add('1',$rate):'1';
        $v=$mode==='quote'?D::sub('1',$rate):'1';
        // Compare exact products before rounding to the exchange increment.
        $perTick=bcmul(bcmul($qty,$v,48),$step,72);
        $ticks=bcdiv($total,$perTick,0);
        if (bccomp(bcmul($ticks,$perTick,72),$total,72)<0) { $ticks=bcadd($ticks,'1',0); }
        $even=D::mul($ticks,$step);
        $required='1';
        $lots=array_column($inventory['lots'],null,'lot_id');
        foreach ($result['matches'] as $match) {
            $lot=$lots[$match['lot_id']];
            $numerator=bcmul(bcmul($lot['acquisition_cost'],$u,48),D::add('1',$min),72);
            $denominator=bcmul(bcmul($lot['acquisition_quantity'],$v,48),$step,72);
            $candidate=bcadd(bcdiv($numerator,$denominator,0),'1',0);
            if (bccomp($candidate,$required,0)>0) { $required=$candidate; }
        }
        $minimum=D::max($even,D::mul($required,$step));
        $inputs=$inventory+$fee+['minimum_profit'=>$min];
        for ($i=0;$i<3;$i++) {
            $capacity=$calc->capacity($inputs+['price'=>$minimum,'reserved_base'=>'0','competing_spend'=>false]);
            if (D::cmp($capacity['sell_quantity'],$qty)>=0 &&
                $calc->syntheticSale($inputs+['price'=>$minimum,'sold_base'=>$qty])['filled']) {
                return ['basis'=>D::value($basis),'even'=>D::value($even),'minimum'=>D::value($minimum)];
            }
            $minimum=D::add($minimum,$step);
        }
        return ['unavailable'=>true];
    }
}

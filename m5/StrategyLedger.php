<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Normalize,Numbers};

/** Read-only strategy inputs from the registered markets and actual M3 fills. */
final class StrategyLedger
{
    public function __construct(private readonly Database $db) {}

    public function assertScope(Database $database):void
    {
        if ($database!==$this->db) {
            throw new RuntimeException('Strategy and financial preparation must share the same database.');
        }
    }

    /**
     * The financial lease belongs to the caller. This short read transaction
     * makes market selection and fill history one consistent SQLite view.
     */
    public function snapshot(array $market):array
    {
        $m=Journal::market($market);
        $pdo=$this->db->pdo();
        $ownsRead=!$this->db->inTransaction() && !$pdo->inTransaction();
        if ($ownsRead) { $pdo->beginTransaction(); }
        try {
            $result=$this->read($m);
            if ($ownsRead) { $pdo->commit(); }
            return $result;
        } catch (Throwable $error) {
            if ($ownsRead && $pdo->inTransaction()) { $pdo->rollBack(); }
            throw $error;
        }
    }

    public function assertCurrent(array $market,array $snapshot):void
    {
        $current=$this->snapshot($market);
        if (!is_string($snapshot['fingerprint']??null)
            || !hash_equals($current['fingerprint'],$snapshot['fingerprint'])
            || ($snapshot['quote_markets']??null)!==$current['quote_markets']
            || !array_key_exists('subscription_id',$snapshot) || $snapshot['subscription_id']!==$current['subscription_id']
            || !array_key_exists('campaign',$snapshot) || $snapshot['campaign']!==$current['campaign']) {
            throw new RuntimeException('Strategy market selection or actual-fill campaign changed.');
        }
    }

    private function rows(string $sql,array $args):array
    {
        $statement=$this->db->pdo()->prepare($sql);$statement->execute($args);
        return $statement->fetchAll();
    }

    private function read(array $m):array
    {
        $target=$this->rows('SELECT m.id,m.symbol,m.base_currency,m.quote_currency,m.state,
            m.subscription_id,m.checks_per_candle,a.revision AS account_revision,a.hard_t0_json,a.baseline_completed_trades
            FROM markets m JOIN exchange_accounts a ON a.id=m.account_id
            WHERE m.account_id=? AND a.exchange=? AND m.symbol=?',
            [$m['account_id'],$m['exchange'],$m['symbol']])[0]??null;
        if ($target===null || $target['state']!=='ACTIVE'
            || $target['symbol']!==$target['base_currency'].'/'.$target['quote_currency']) {
            throw new RuntimeException('Strategy evidence requires an active registered account and exact market.');
        }
        // A compacted financial baseline is not evidence that the prior
        // same-side campaign was empty. This reader has no archive capability;
        // full, verified ancestry must be supplied by a future explicit path.
        if (($target['hard_t0_json']!==null && array_diff_key(self::decode($target['hard_t0_json']),array_flip(['financial_semantics','financial_corrections']))!==[])
            || (int)$target['baseline_completed_trades']!==0) {
            throw new RuntimeException('Strategy campaign history requires verified hard-point ancestry.');
        }
        $selection=$this->rows("SELECT m.id,m.symbol,m.state,m.subscription_id,m.checks_per_candle
            FROM markets m JOIN exchange_accounts a ON a.id=m.account_id
            WHERE m.account_id=? AND a.exchange=? AND m.quote_currency=?
                AND m.state IN ('ACTIVE','STOPPING') ORDER BY m.symbol,m.id",
            [$m['account_id'],$m['exchange'],$target['quote_currency']]);
        if ($selection===[] || !in_array($target['id'],array_column($selection,'id'),true)) {
            throw new RuntimeException('Strategy quote-market selection is incomplete.');
        }

        $fills=[];$seen=[];
        foreach ($this->rows('SELECT exchange_order_id,side,filled_quantity,cost_amount,metadata_json
            FROM orders WHERE account_id=? AND market_id=? ORDER BY exchange_order_id',
            [$m['account_id'],$target['id']]) as $order) {
            $filled=Ledger::decimal($order['filled_quantity']);
            $cost=Ledger::decimal($order['cost_amount']);
            $meta=self::decode($order['metadata_json']);
            $evidence=$meta['m3']['fills']??[];
            if (!is_array($evidence) || ($filled!=='0' && $evidence===[])) {
                throw new RuntimeException('Strategy campaign requires complete actual M3 fill evidence.');
            }
            $quantity='0';$value='0';
            foreach ($evidence as $id=>$row) {
                if (!is_array($row)) { throw new RuntimeException('Invalid strategy fill evidence.'); }
                // These are persisted M3 decimals, not raw CCXT boundary
                // values. A floating-point reconstruction is not evidence.
                foreach (['amount','price','cost'] as $field) { Ledger::decimal($row[$field]??null,true); }
                if (!is_array($row['fees']??null)) { throw new RuntimeException('Strategy fill fee evidence is missing.'); }
                foreach ($row['fees'] as $fee) {
                    if (!is_array($fee)) { throw new RuntimeException('Invalid strategy fill fee evidence.'); }
                    Ledger::decimal($fee['cost']??null);
                }
                $fill=Normalize::trade($row);
                if ((string)$id!==$fill['id'] || $fill['order']!==$order['exchange_order_id']
                    || $fill['symbol']!==$m['symbol'] || $fill['side']!==$order['side']
                    || isset($seen[$fill['id']])) {
                    throw new RuntimeException('Strategy fill identity is conflicting or duplicated.');
                }
                $seen[$fill['id']]=true;
                $quantity=Numbers::add($quantity,$fill['amount']);
                $value=Numbers::add($value,$fill['cost']);
                $fills[]=$fill;
            }
            if (bccomp($quantity,$filled,Ledger::SCALE)!==0 || bccomp($value,$cost,Ledger::SCALE)!==0) {
                throw new RuntimeException('Strategy actual fills do not match authoritative order totals.');
            }
        }
        usort($fills,static fn(array $a,array $b):int=>
            $a['timestamp']<=>$b['timestamp'] ?: strcmp($a['id'],$b['id']));
        $campaign=null;$previous=null;
        foreach ($fills as $fill) {
            if ($previous!==null && $previous['timestamp']===$fill['timestamp'] && $previous['side']!==$fill['side']) {
                throw new RuntimeException('Opposing strategy fills have ambiguous chronological order.');
            }
            $side=strtolower($fill['side']);
            if ($campaign===null || $campaign['side']!==$side) {
                $campaign=['side'=>$side,'quantity'=>'0','value'=>'0'];
            }
            // Actual gross fill value is the strategy's campaign price basis;
            // acquisition costs and actual fees remain M3's separate authority.
            $campaign['quantity']=Numbers::add($campaign['quantity'],$fill['amount']);
            $campaign['value']=Numbers::add($campaign['value'],$fill['cost']);
            // Trade IDs are not a time ordering. Improve on every possible
            // last execution when the exchange reports a timestamp tie.
            $price=$fill['price'];
            if ($previous!==null && $previous['timestamp']===$fill['timestamp']) {
                $cmp=bccomp($price,$campaign['last_price'],Ledger::SCALE);
                if ($side==='buy' ? $cmp>0 : $cmp<0) { $price=$campaign['last_price']; }
            }
            $campaign['last_price']=$price;
            $previous=$fill;
        }
        $allocation=AllocationLedger::rows($this->db,$m);
        $fingerprint=hash('sha256',Numbers::json(['market'=>$m,'target'=>$target,'selection'=>$selection,'fills'=>$fills,'allocation'=>$allocation]));
        return ['quote_markets'=>count($selection),'allocation_markets'=>$allocation,'campaign'=>$campaign,
            'subscription_id'=>$target['subscription_id'],'fingerprint'=>$fingerprint];
    }

    private static function decode(string $value):array
    {
        try { $decoded=json_decode($value,true,512,JSON_THROW_ON_ERROR); }
        catch (Throwable $error) { throw new RuntimeException('Strategy ledger evidence is invalid.',0,$error); }
        if (!is_array($decoded)) { throw new RuntimeException('Strategy ledger evidence is invalid.'); }
        return $decoded;
    }
}

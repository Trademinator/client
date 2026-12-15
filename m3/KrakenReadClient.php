<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use React\Promise\PromiseInterface;
use function React\Async\async;
use function React\Async\await;

/**
 * Kraken private spot history. CCXT owns all transport, signatures, rate
 * limits and exchange parsing. Keep the server cursor and unfiltered page
 * length, which the stock unified CCXT history methods discard.
 */
class KrakenReadClient extends \ccxt\async\kraken
{
    public const TRADE_LIMIT=100;
    public const LEDGER_LIMIT=50;

    public function kraken_history_page(string $kind,int $since,int $until,?string $cursor=null):PromiseInterface
    {
        return async(function()use($kind,$since,$until,$cursor):array {
            if (!in_array($kind,['trades','ledger'],true) || $since<0 || $until<$since) {
                throw new RuntimeException('Invalid Kraken history scope.');
            }
            await($this->load_markets());
            $limit=$kind==='trades'?self::TRADE_LIMIT:self::LEDGER_LIMIT;
            // Server start is exclusive in seconds; overlap and filter locally.
            $request=['with_cursor'=>true,'end'=>intdiv($until,1000)+1];
            if ($since>0) { $request['start']=max(0,intdiv($since,1000)-1); }
            if ($cursor!==null) {
                if ($cursor==='' || strlen($cursor)>8192) { throw new RuntimeException('Invalid Kraken history cursor.'); }
                $request['cursor']=$cursor;
            }
            $response=$kind==='trades'
                ?await($this->privatePostTradesHistory($request+['type'=>'all','consolidate_taker'=>false,'limit'=>$limit]))
                :await($this->privatePostLedgers($request+['type'=>'all']));
            $result=$response['result']??null;
            $rows=is_array($result)?($result[$kind]??null):null;
            if (!is_array($rows) || count($rows)>$limit) {
                throw new RuntimeException('Invalid Kraken history page.');
            }
            $pagination=$result['cursor']??null;
            if ($pagination!==null && !is_array($pagination)) { throw new RuntimeException('Invalid Kraken history cursor.'); }
            $next=$pagination['next']??null;
            if ($next!==null && (!is_string($next) || $next==='' || strlen($next)>8192)) {
                throw new RuntimeException('Invalid Kraken history cursor.');
            }
            // CCXT's quoteJsonNumbers/strval mode quotes JSON integers before
            // decoding. Normalize only exact, nonnegative integer counts.
            // Do not coerce fractional, signed, or overflowing values to zero.
            $count=$result['count']??null;
            if (is_string($count) && preg_match('/^(?:0|[1-9][0-9]{0,18})$/D',$count)
                && bccomp($count,(string)PHP_INT_MAX,0)<=0) {
                $count=(int)$count;
            }
            if ($count!==null && (!is_int($count) || $count<0)) {
                throw new RuntimeException('Invalid Kraken history count.');
            }
            // In cursor mode the documented count is 0 for trades and null
            // for ledgers. Keep the old-server truncation guard; a positive
            // count beyond the rows received is not evidence of completeness.
            if ($next===null && $count!==null && $count>count($rows)) {
                throw new RuntimeException('Kraken history pagination is incomplete.');
            }
            if ($next===null && count($rows)===$limit && !array_key_exists('cursor',$result)
                && (!array_key_exists('count',$result) || ($kind==='trades'?$count!==0:$count!==null))) {
                throw new RuntimeException('Kraken history pagination is incomplete.');
            }
            if ($next!==null && $rows===[]) { throw new RuntimeException('Kraken history pagination made no progress.'); }

            $parsed=[];
            foreach ($rows as $id=>$row) {
                if (!is_string($id) || !is_array($row) || isset($row['id']) && $row['id']!==$id) {
                    throw new RuntimeException('Invalid Kraken history identity.');
                }
                $row['id']=Normalize::id($id);
                if ($kind==='trades') {
                    // No margin, synthetic fee currency, or guessed spot fill.
                    if (!isset($row['margin'],$row['cost'],$row['price'],$row['vol'],$row['fee'])
                        || bccomp(Numbers::decimal($row['margin']),'0',24)!==0
                        || !in_array($row['type']??null,['buy','sell'],true)
                        || !in_array($row['ordertype']??null,['limit','market'],true)) {
                        throw new RuntimeException('Kraken history contains unsupported trade evidence.');
                    }
                    $trade=$this->parse_trade($row);
                    // The quote-equivalent fee in TradesHistory is not money
                    // deducted from the wallet. Replace it only from Ledgers.
                    $trade['fee']=null;$trade['fees']=[];
                    $trade['cost']=Numbers::decimal($row['cost']);
                    $entry=Normalize::trade($trade);
                    $entry['quoted_fee']=Numbers::decimal($row['fee']);
                } else {
                    $type=$row['type']??null;
                    $subtype=$row['subtype']??'';
                    $asset=Normalize::currency($row['asset']??null);
                    if (!is_string($type) || !preg_match('/^[a-z][a-z0-9_ -]{0,47}$/D',$type)
                        || !is_string($subtype) || !preg_match('/^[a-z0-9_ -]{0,48}$/D',$subtype)
                        || !isset($row['fee'],$row['amount']) || ($row['aclass']??null)!=='currency') {
                        throw new RuntimeException('Kraken wallet ledger evidence is incomplete.');
                    }
                    $ledger=$this->parse_ledger_entry($row);
                    $ref=$ledger['referenceId']??null;
                    $entry=['id'=>Normalize::id($ledger['id']??null),
                        'referenceId'=>$ref===null||$ref===''?null:Normalize::id($ref),
                        'currency'=>Normalize::currency($ledger['currency']??null),
                        'direction'=>$ledger['direction']??null,'timestamp'=>Normalize::timestamp($ledger),
                        'amount'=>Numbers::decimal($ledger['amount']??null),
                        'fee'=>Numbers::decimal($row['fee']),'type'=>$type,'subtype'=>$subtype,'asset'=>$asset];
                    // Keep only numeric cross-checks within this capture. No raw
                    // response, balances or amounts enter the qualification report.
                    $after=$row['balance']??null;
                    if (is_string($after) && preg_match('/^\d{1,40}(?:\.\d{1,24})?$/D',$after)) {
                        $entry['balance_after']=$after;
                    }
                    if (is_string($row['amount']) && preg_match('/^\d+\.(\d{1,24})$/D',$row['amount'],$digits)) {
                        $entry['amount_scale']=strlen($digits[1]);
                    }
                    if (!in_array($entry['direction'],['in','out'],true)
                        || ($type==='trade' && ($entry['referenceId']===null || str_contains($asset,'.')
                            || !in_array($subtype,['','tradespot'],true)))) {
                        throw new RuntimeException('Kraken wallet ledger evidence is incomplete.');
                    }
                }
                if ($entry['id']!==$id) { throw new RuntimeException('Invalid Kraken history identity.'); }
                if ($entry['timestamp']>intdiv($until,1000)*1000+1000) {
                    throw new RuntimeException('Kraken history changed during capture.');
                }
                $parsed[]=$entry;
            }
            return ['rows'=>$parsed,'next'=>$next];
        })();
    }

    /** Require the gross base and quote movements for every unmerged fill. */
    public static function actualFees(array $trades,array $ledger):array
    {
        $byTrade=[];$seen=[];
        foreach ($ledger as $row) {
            $id=$row['id'];
            if (isset($seen[$id])) { throw new RuntimeException('Duplicate Kraken ledger identity.'); }
            $seen[$id]=true;
            $byTrade[$row['referenceId']][]=$row;
        }
        $out=[];$ids=[];
        foreach ($trades as $trade) {
            $id=$trade['id'];
            if (isset($ids[$id])) { throw new RuntimeException('Duplicate Kraken trade identity.'); }
            $ids[$id]=true;
            [$base,$quote]=explode('/',$trade['symbol']);
            $entries=$byTrade[$id]??[];
            if (count($entries)!==2 || $base===$quote) {
                throw new RuntimeException('Kraken trade requires matching base and quote ledger evidence.');
            }
            $expected=[
                $base=>[$trade['amount'],$trade['side']==='BUY'?'in':'out'],
                $quote=>[$trade['cost'],$trade['side']==='BUY'?'out':'in'],
            ];
            $fees=[];
            foreach ($entries as $entry) {
                $currency=$entry['currency'];
                if (!isset($expected[$currency]) || $entry['direction']!==$expected[$currency][1]
                    || bccomp($entry['amount'],$expected[$currency][0],24)!==0) {
                    throw new RuntimeException('Kraken ledger movement differs from trade evidence.');
                }
                unset($expected[$currency]);
                if (bccomp($entry['fee'],'0',24)>0) {
                    $fees[]=['currency'=>$currency,'cost'=>$entry['fee']];
                }
            }
            if ($expected!==[]) { throw new RuntimeException('Kraken trade requires matching base and quote ledger evidence.'); }
            usort($fees,static fn($a,$b)=>strcmp($a['currency'],$b['currency']));
            if ($fees===[] && isset($trade['quoted_fee']) && bccomp($trade['quoted_fee'],'0',24)>0) {
                throw new RuntimeException('Kraken fee credit or missing fee evidence requires review.');
            }
            unset($trade['quoted_fee']);
            $trade['fees']=$fees;
            $out[]=$trade;
            unset($byTrade[$id]);
        }
        if ($byTrade!==[]) { throw new RuntimeException('Kraken ledger contains unmatched trade evidence.'); }
        return $out;
    }

    /** Confirm complete order fills by authoritative IDs and cumulative volume. */
    public static function verifyOrder(array $raw,array $order,array $trades):void
    {
        $actual=[];$total='0';
        foreach ($trades as $trade) {
            if ($trade['order']!==$order['id'] || $trade['symbol']!==$order['symbol'] || $trade['side']!==$order['side']) {
                throw new RuntimeException('Trade/order identity mismatch.');
            }
            $actual[]=$trade['id'];
            $total=Numbers::add($total,$trade['amount']);
        }
        $ids=$raw['info']['trades']??null;
        if ($ids===null && bccomp($order['filled'],'0',24)===0 && $actual===[]) { return; }
        if (!is_array($ids) || !array_is_list($ids)) { throw new RuntimeException('Kraken order lacks complete trade identities.'); }
        $ids=array_map(Normalize::id(...),$ids);
        sort($ids,SORT_STRING);sort($actual,SORT_STRING);
        if ($ids!==$actual || count(array_unique($ids))!==count($ids) || bccomp($total,$order['filled'],24)!==0) {
            throw new RuntimeException('Kraken order fills are incomplete; reconciliation required.');
        }
    }
}

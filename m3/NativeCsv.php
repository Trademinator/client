<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Ledger;

/** Read only completed two-asset spot events. No inference from balances or fiat valuations. */
final class NativeCsv
{
    private static function time(string $time):string
    {
        if (preg_match('/^\d{10}(?:\d{3})?$/D',$time)) { return $time; }
        if (!preg_match('/^(\d{4}-\d\d-\d\d)[ T](\d\d:\d\d:\d\d)(?:\.(\d{1,9}))?(?:Z| UTC|\+00:00)?$/D',$time,$m)) {
            throw new RuntimeException('csv_invalid');
        }
        $utc=$m[1].' '.$m[2];
        $d=new \DateTimeImmutable($utc,new \DateTimeZone('UTC'));
        if ($d->format('Y-m-d H:i:s')!==$utc) { throw new RuntimeException('csv_invalid'); }
        return $d->format('U').(isset($m[3])?substr($m[3].'000',0,3):'');
    }

    private static function asset(string $asset):string
    {
        $asset=strtoupper(trim($asset));
        return Normalize::currency($asset==='XBT'?'BTC':$asset);
    }

    private static function token(string $field):array
    {
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*([A-Z][A-Z0-9._-]*)$/D',$field,$m)) {
            throw new RuntimeException('csv_invalid');
        }
        return [$m[1],$m[2]];
    }

    private static function trade(string $when,string $pair,string $side,string $qty,string $cost,
        string $fee,string $unit,string $ref=''):array
    {
        $pair=preg_split('~\s*[/_-]\s*~',$pair);
        $side=strtoupper($side);
        if (count($pair)!==2 || !in_array($side,['BUY','SELL'],true)) { throw new RuntimeException('csv_invalid'); }
        [$base,$quote]=array_map(self::asset(...),$pair);
        $sell=$side==='SELL';
        $from=$sell?$base:$quote;
        $to=$sell?$quote:$base;
        $out=Ledger::decimal($sell?$qty:$cost,true);
        $in=Ledger::decimal($sell?$cost:$qty,true);
        $fee=Ledger::decimal($fee);
        $asset=match($unit) { '@received'=>$to,'@quote'=>$quote,default=>$fee==='0'?$to:self::asset($unit) };
        if ($asset===$from) { $out=Numbers::add($out,$fee); }
        elseif ($asset===$to) { $in=Numbers::sub($in,$fee); }
        else { throw new RuntimeException('csv_invalid'); }
        return ['timestamp'=>self::time($when),'from_currency'=>$from,'to_currency'=>$to,
            'from_amount'=>$out,'to_amount'=>$in,'conversion_id'=>$ref,
            'execution'=>['side'=>$side,'symbol'=>$base.'/'.$quote,'amount'=>Ledger::decimal($qty,true),
                'cost'=>Ledger::decimal($cost,true),'fees'=>$fee==='0'?[]:[['currency'=>$asset,'cost'=>$fee]]]];
    }

    /** Each ledger group must explicitly contain one debit asset and one credit asset. */
    private static function ledger(array $rows,string $exchange):array
    {
        $groups=$ids=[];
        foreach ($rows as $r) {
            if ($exchange==='kraken') {
                if (!in_array($r['type'],['trade','conversion','spend','receive'],true)) { throw new RuntimeException('csv_invalid'); }
                $id=$r['txid']; $group=$r['refid']; $time=self::time($r['time']);
                $asset=self::asset($r['asset']); $amount=$r['amount']; $fee=Ledger::decimal($r['fee']);
                if ($fee!=='0' && !empty($r['feecurrency']) && self::asset($r['feecurrency'])!==$asset) { throw new RuntimeException('csv_invalid'); }
            } else {
                if (!in_array($r['TYPE'],['TRADE','TRADE / FEE'],true)) { throw new RuntimeException('csv_invalid'); }
                $id=$r['TX_ID']; $time=self::time($r['DATE']); $group=substr($time,0,10);
                $asset=self::asset($r['ASSET']); $amount=$r['AMOUNT']; $fee='0';
            }
            if (!$id || !$group || isset($ids[$id]) || !preg_match('/^-?\d{1,40}(?:\.\d{1,24})?$/D',$amount)) {
                throw new RuntimeException('csv_invalid');
            }
            $ids[$id]=true;
            if ($exchange==='ndax' && isset($groups[$group])) {
                $time=min($time,$groups[$group]['time']);
                if ($r['TYPE']==='TRADE' && isset($groups[$group]['principal'][$asset])) {
                    throw new RuntimeException('csv_conflict');
                }
            }
            if ($exchange==='ndax' && $r['TYPE']==='TRADE') { $groups[$group]['principal'][$asset]=true; }
            if (($groups[$group]['time']??$time)!==$time && $exchange!=='ndax') { throw new RuntimeException('csv_conflict'); }
            $groups[$group]['time']=(string)$time;
            $prev=$groups[$group]['assets'][$asset]??'0';
            $groups[$group]['assets'][$asset]=bcadd($prev,bcsub($amount,$fee,24),24);
        }
        $out=[];
        foreach ($groups as $ref=>$entry) {
            $legs=$entry['assets'];
            if (count($legs)!==2) { throw new RuntimeException('csv_invalid'); }
            uasort($legs,static fn($x,$y)=>bccomp($x,$y,24));
            [$from,$to]=array_keys($legs);
            $out[]=['from_currency'=>$from,'to_currency'=>$to,'from_amount'=>bcsub('0',$legs[$from],24),
                'to_amount'=>$legs[$to],'timestamp'=>$entry['time'],'conversion_id'=>$exchange==='kraken'?(string)$ref:''];
        }
        return $out;
    }

    public static function normalize(array $head,array $rows,string $exchange):array
    {
        $has=static fn(string $keys):bool=>!array_diff(explode(',',$keys),$head);
        if (($exchange==='kraken' && $has('txid,refid,time,type,asset,amount,fee,balance'))
            || ($exchange==='ndax' && $has('ASSET,AMOUNT,TYPE,TX_ID,DATE,BALANCE'))) {
            $rows=self::ledger($rows,$exchange);
        } else {
            $seen=[];
            foreach ($rows as $i=>$r) {
                if ($exchange==='bitso' && $has('type,major,minor,amount,value,fee,total,timestamp')) {
                    $x=self::trade($r['timestamp'],$r['major'].'/'.$r['minor'],$r['type'],$r['amount'],$r['value'],$r['fee'],'@received');
                    if (Ledger::decimal($r['total'],true)!==$x['to_amount']) { throw new RuntimeException('csv_conflict'); }
                } elseif ($exchange==='bitso' && $has('swap_id,created,status,source_currency,source_amount,target_currency,target_amount')) {
                    if (!in_array(strtolower($r['status']),['complete','completed'],true)) { throw new RuntimeException('csv_invalid'); }
                    $x=['from_currency'=>$r['source_currency'],'from_amount'=>$r['source_amount'],
                        'to_currency'=>$r['target_currency'],'to_amount'=>$r['target_amount'],
                        'timestamp'=>self::time($r['created']),'conversion_id'=>$r['swap_id']];
                } elseif ($exchange==='kraken' && $has('txid,ordertxid,time,pair,type,vol,cost,fee,margin')) {
                    if (Ledger::decimal($r['margin'])!=='0') { throw new RuntimeException('csv_invalid'); }
                    $x=self::trade($r['time'],$r['pair'],$r['type'],$r['vol'],$r['cost'],$r['fee'],'@quote',$r['txid']);
                } elseif ($exchange==='ndax' && $has('PAIR,SIDE,AMOUNT,PRICE,VALUE,FEE,TX_ID,ORDER_ID,DATE')) {
                    // VALUE is rounded for display. The ledger uses size multiplied by fill price.
                    $cost=Ledger::decimal(bcmul(Ledger::decimal($r['PRICE'],true),Ledger::decimal($r['AMOUNT'],true),24),true);
                    if (bccomp($cost,bcmul($r['PRICE'],$r['AMOUNT'],48),48)!==0) { throw new RuntimeException('csv_invalid'); }
                    $x=self::trade($r['DATE'],$r['PAIR'],$r['SIDE'],$r['AMOUNT'],$cost,$r['FEE'],'@received',$r['TX_ID']);
                } elseif ($exchange==='cryptocom' && $has('Timestamp (UTC),Currency,Amount,To Currency,To Amount,Transaction Kind')) {
                    if (!in_array($r['Transaction Kind'],['crypto_exchange','crypto_purchase','crypto_sale','crypto_viban_exchange'],true)
                        || !str_starts_with($r['Amount'],'-')) { throw new RuntimeException('csv_invalid'); }
                    $x=['timestamp'=>self::time($r['Timestamp (UTC)']),'from_currency'=>$r['Currency'],
                        'from_amount'=>substr($r['Amount'],1),'to_currency'=>$r['To Currency'],'to_amount'=>$r['To Amount']];
                } elseif ($exchange==='cryptocom' && $has('Side,Price,Fee,Fee Currency,Trade ID')
                    && ($has('Instrument,Quantity,Create Time (UTC)') || $has('Market,Volume,Time (UTC)'))) {
                    $v=$r['Quantity']??$r['Volume'];
                    $cost=$r['Value']??bcmul(Ledger::decimal($v,true),Ledger::decimal($r['Price'],true),24);
                    $x=self::trade($r['Create Time (UTC)']??$r['Time (UTC)'],$r['Instrument']??$r['Market'],$r['Side'],$v,
                        $cost,$r['Fee'],$r['Fee Currency'],$r['Trade ID']);
                } elseif ($exchange==='binance' && $has('Date(UTC),Pair,Side,Price,Executed,Amount,Fee')) {
                    [$qty,$base]=self::token($r['Executed']); [$cost,$quote]=self::token($r['Amount']);
                    [$fee,$unit]=self::token($r['Fee']);
                    if (str_replace('/','',$r['Pair'])!==$base.$quote) { throw new RuntimeException('csv_invalid'); }
                    $x=self::trade($r['Date(UTC)'],$base.'/'.$quote,$r['Side'],$qty,$cost,$fee,$unit);
                } elseif ($exchange==='coinbase' && $has('trade id,product,side,created at,size,price,fee,price/fee/total unit')) {
                    $x=self::trade($r['created at'],$r['product'],$r['side'],$r['size'],
                        bcmul(Ledger::decimal($r['size'],true),Ledger::decimal($r['price'],true),24),
                        $r['fee'],$r['price/fee/total unit'],$r['trade id']);
                } elseif ($exchange==='poloniex' && $has('Date,Market,Side,Amount,Total,Fee Currency,Fee Total')) {
                    $x=self::trade($r['Date'],$r['Market'],$r['Side'],$r['Amount'],$r['Total'],$r['Fee Total'],$r['Fee Currency']);
                } else { throw new RuntimeException('csv_invalid'); }
                $ref=$x['conversion_id']??'';
                if ($ref!=='' && isset($seen[$ref])) { throw new RuntimeException('csv_conflict'); }
                $seen[$ref]=true;
                $rows[$i]=$x;
            }
        }
        // Different exports can describe the same second as a series of fills or one net conversion.
        $groups=[];
        foreach ($rows as $x) {
            $key=Numbers::json([substr($x['timestamp'],0,10),$x['from_currency'],$x['to_currency']]);
            if (!isset($groups[$key])) { $groups[$key]=$x; continue; }
            $g=&$groups[$key];
            if (empty($x['conversion_id']) && $g===$x) { throw new RuntimeException('csv_conflict'); }
            foreach (['from_amount','to_amount'] as $field) {
                $g[$field]=Numbers::add(Ledger::decimal($g[$field],true),Ledger::decimal($x[$field],true));
            }
            $g['timestamp']=substr($x['timestamp'],0,10);
            if (isset($x['execution'],$g['execution']) && $x['execution']['symbol']===$g['execution']['symbol']
                && ($x['execution']['fees'][0]['currency']??null)===($g['execution']['fees'][0]['currency']??null)) {
                foreach (['amount','cost'] as $k) {
                    $g['execution'][$k]=Numbers::add($g['execution'][$k],$x['execution'][$k]);
                }
                if ($g['execution']['fees']) {
                    $g['execution']['fees'][0]['cost']=Numbers::add($g['execution']['fees'][0]['cost'],$x['execution']['fees'][0]['cost']);
                }
            } else { unset($g['execution']); }
            unset($g['conversion_id'],$g);
        }
        return array_values($groups);
    }
}

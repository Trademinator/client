<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

/** Acquisition fragments retain original time, unit BUY cost and provenance. */
final class Lots
{
    public static function originalKey(array $lot): string
    {
        $origin=$lot['origin']??[];$key=$lot['source_key'];
        while (in_array($origin['kind']??null,['hard_point','transfer'],true)) {
            $key=$origin['source_key']??$key;$origin=$origin['acquisition']??[];
        }
        return $key;
    }

    public static function fees(array $row): array
    {
        $meta = Numbers::decode($row['metadata_json'] ?? '{}');
        return $meta['m3']['fees'] ?? ($row['fee_currency'] === null ? [] : [['currency' => $row['fee_currency'],'cost' => $row['fee_amount']]]);
    }
    public static function fee(array $row, string $currency): string
    {
        $n = '0';
        foreach (self::fees($row) as $fee) {
            if ($fee['currency'] === $currency) {
                $n = Fees::add($n, $fee['cost']);
            }
        } return $n;
    }
    public static function acquisition(array $row, array $market): ?array
    {
        $m = Numbers::decode($row['metadata_json'])['m3'] ?? null;
        if ($m === null) {
            return null;
        }
        $isOrder = isset($row['exchange_order_id']);
        if ($isOrder && !array_key_exists('fills', $m)) { return null; }
        $type = $isOrder ? 'order' : 'operation';
        $prefix = $type.':'.$row['id'];
        $lots = [];
        $parts = $isOrder ? ($m['fills'] ?? []) : ($m['acquisition_lots'] ?? null);
        if ($parts === null) {
            $parts = [['id' => 'deposit','quantity' => Numbers::sub($row['amount'], self::fee($row, $market['base_currency'])),
                'unit_cost' => $row['price_basis'],'acquired_at' => $row['occurred_at'],
                'origin' => ['kind' => $m['evidence']['income']['kind'] ?? $m['evidence']['exchange_event']['kind'] ?? 'deposit','operation_id' => $row['id'],
                    'estimated' => isset($m['evidence']['exchange_event']) ? ($m['basis']['estimated']??true) : true,
                    'basis' => $m['basis'] ?? null]
                    + (isset($m['evidence']['exchange_event']) ? ['exchange_event'=>$m['evidence']['exchange_event']] : [])
                    + (isset($m['evidence']['income']) ? ['income'=>$m['evidence']['income']] : [])]];
        }
        if((in_array('exchange_conversion',[$m['basis']['source']??null,$m['basis']['reviewed_source']??null],true) || !empty($m['basis']['confirmed'])) && isset($m['basis']['cost_amount']) && empty($m['basis']['requires_confirmation'])){$parts[0]['cost_amount']=$m['basis']['cost_amount'];}
        if (isset($m['evidence']['ndax_dust'])) {
            $parts[0]['origin']['kind']='ndax_dust';
            $parts[0]['origin']['conversion_id']=$m['evidence']['ndax_dust']['id'];
            $parts[0]['cost_amount']=$m['basis']['cost_amount']??null;
        }
        foreach ($parts as $part) {
            if ($isOrder) {
                $baseFee = '0';
                $quoteFee = '0';
                $otherFee = '0';
                foreach ($part['fees'] as $fee) {
                    if ($fee['currency'] === $market['base_currency']) {
                        $baseFee = Fees::add($baseFee, $fee['cost']);
                    }
                    if ($fee['currency'] === $market['quote_currency']) {
                        $quoteFee = Fees::add($quoteFee, $fee['cost']);
                    }
                    if (!in_array($fee['currency'],[$market['base_currency'],$market['quote_currency']],true) && bccomp($fee['cost'],'0',24)>0) { $otherFee=null; }
                }
                $normalized=Profit::calculator()->acquisition(Fees::acquisition($part['amount'],$part['cost'],$baseFee,$quoteFee,$otherFee));
                $quantity = $normalized['acquisition_quantity'];
                // Display the evidenced fill price; unknown third-asset fees still
                // leave the authoritative acquisition basis null in the receipt.
                $cost = Numbers::add($part['cost'], $quoteFee);
                if (bccomp($quantity, '0', 24) === 0) {
                    continue;
                }
                $part = ['id' => $part['id'],'quantity' => $quantity,'unit_cost' => Numbers::decimal(bcdiv($cost, $quantity, 24)),
                    'cost_amount' => $normalized['acquisition_cost'],'acquired_at' => Numbers::iso($part['timestamp']),
                    'profit_acquisition'=>$normalized,
                    'origin' => ['kind' => 'fill','order_id' => $row['id'],'trade_id' => $part['id'],'buy_price' => $part['price'],'quote_currency' => $market['quote_currency']]];
            }
            if (bccomp($part['quantity'], '0', 24) === 0) {
                continue;
            }
            if (!array_key_exists('cost_amount',$part)) {
                $part['cost_amount']=$part['unit_cost']===null?null:Numbers::decimal(bcmul($part['quantity'],$part['unit_cost'],24));
            }
            // Rounded legacy transfer prices cannot establish the original ratio. Refresh
            // the traced link from fills/archives before making this inventory available.
            if (($part['origin']['kind']??null)==='transfer' && !isset($part['profit_transfer'])) {
                $part['cost_amount']=$part['acquisition_cost']=$part['unit_cost']=null;
            }
            $part['source_key'] = $prefix.':'.$part['id'];
            $part['source_type'] = $type;
            $part['source_id'] = $row['id'];
            $part['available_at'] = $isOrder ? $part['acquired_at'] : $row['occurred_at'];
            $part['acquisition_quantity'] ??= $part['quantity'];
            if (!array_key_exists('acquisition_cost',$part)) { $part['acquisition_cost']=$part['cost_amount']; }
            $part['lifo_key'] ??= $part['source_key'];
            $part['basis_id'] ??= $part['source_key'];
            $lots[] = $part;
        }
        return $lots;
    }

    public static function rebateAcquisitions(array $order,array $market):array
    {
        $m=Numbers::decode($order['metadata_json'])['m3']??[];$out=[];
        if(($m['rebate_inventory'][$market['base_currency']]??null)!==$market['id']){return [];}
        foreach($m['fills']??[] as $fill){
            $credit=Fees::credit(Fees::cost($fill['fees'],$market['base_currency']));if($credit==='0'){continue;}
            $basis=$m['rebate_basis'][$fill['id']][$market['base_currency']]??null;
            $key='order:'.$order['id'].':rebate:'.$fill['id'].':'.$market['base_currency'];
            $cost=$basis===null?null:Numbers::decimal(bcmul($credit,$basis['price'],24));
            $out[]=['id'=>$key,'source_key'=>$key,'source_type'=>'order','source_id'=>$order['id'],
                'quantity'=>$credit,'cost_amount'=>$cost,'acquisition_quantity'=>$credit,'acquisition_cost'=>$cost,
                'unit_cost'=>$basis['price']??null,'acquired_at'=>Numbers::iso($fill['timestamp']),
                'origin'=>['kind'=>'maker_rebate','order_id'=>$order['id'],'trade_id'=>$fill['id'],'basis'=>$basis,'review_reason'=>$basis===null?'rebate_basis_required':null]];
        }
        return $out;
    }

    /** The acquired quote leg of a real SELL; never a fabricated BUY or deposit. */
    public static function quoteAcquisitions(array $order, array $sourceMarket, array $inventoryMarket): array
    {
        if ($order['side'] !== 'SELL' || $sourceMarket['quote_currency'] !== $inventoryMarket['base_currency']) { return []; }
        $meta = Numbers::decode($order['metadata_json']);
        $fills = $meta['m3']['fills'] ?? [['id' => 'legacy:'.$order['exchange_order_id'], 'timestamp' => Numbers::ms($order['occurred_at']),
            'amount' => $order['filled_quantity'], 'cost' => $order['cost_amount'], 'fees' => self::fees($order)]];
        $lots = [];
        foreach ($fills as $fill) {
            $spent = $fill['amount'];
            $baseFee='0';$quoteFee='0';$otherFee='0';
            foreach ($fill['fees'] as $fee) {
                if ($fee['currency'] === $sourceMarket['quote_currency']) { $baseFee=Fees::add($baseFee,$fee['cost']); }
                if ($fee['currency'] === $sourceMarket['base_currency']) { $spent = Numbers::add($spent, $fee['cost']);$quoteFee=Fees::add($quoteFee,$fee['cost']); }
                if (!in_array($fee['currency'],[$sourceMarket['base_currency'],$sourceMarket['quote_currency']],true) && bccomp($fee['cost'],'0',24)>0) { $otherFee=null; }
            }
            // The fill directly prices the quote in the sold base only. Never
            // reuse that price as a cost in an unrelated valuation currency.
            $normalized=Profit::calculator()->acquisition(Fees::acquisition($fill['cost'],$fill['amount'],$baseFee,$quoteFee,$otherFee));
            if (!$normalized['creates_lot']) { continue; }
            $quantity = $normalized['acquisition_quantity'];
            $cost = $inventoryMarket['quote_currency'] === $sourceMarket['base_currency'] ? $normalized['acquisition_cost'] : null;
            $id = 'quote:'.$fill['id'];
            $at = Numbers::iso($fill['timestamp']);
            $lots[] = ['id' => $id, 'source_key' => 'order:'.$order['id'].':'.$id,
                'source_type' => 'order', 'source_id' => $order['id'], 'quantity' => $quantity,
                'unit_cost' => $cost === null ? null : Numbers::decimal(bcdiv($cost, $quantity, 24)),
                'profit_acquisition'=>$normalized,
                'cost_amount' => $cost, 'acquisition_quantity' => $quantity, 'acquisition_cost' => $cost,
                'acquired_at' => $at, 'available_at' => $at,
                'origin' => ['kind' => 'quote_fill', 'order_id' => $order['id'], 'trade_id' => $fill['id'],
                    'symbol' => $sourceMarket['symbol'], 'side' => 'SELL',
                    'received_currency' => $sourceMarket['quote_currency'], 'spent_currency' => $sourceMarket['base_currency'],
                    'gross_received' => $fill['cost'], 'net_received' => $quantity, 'spent_amount' => $spent,
                    'fees' => $fill['fees'], 'quote_currency' => $inventoryMarket['quote_currency'],
                    'basis_source' => $cost === null ? 'unknown_conversion' : 'trade_quote_leg']];
        }
        return $lots;
    }
}

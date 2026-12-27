<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;

/** Rebuilt from the actual LIFO matches each time. Never use a ticker to price dust. */
final class NdaxDustBasis
{
    private array $pending=[];

    public function register(array $row, array $event, array $markets): void
    {
        $id=$event['id'];
        if (isset($this->pending[$id]) || !isset($markets[$row['market_id']])) {
            throw new RuntimeException('Invalid NDAX dust credit market.');
        }
        $this->pending[$id]=['row'=>$row,'event'=>$event,'cost'=>'0',
            'quote'=>$markets[$row['market_id']]['quote_currency'],
            'remaining'=>array_column($event['sources'],null,'ref')];
    }

    public function consume(Accounting $db, array &$pool, array $row, array $event, array $matches): void
    {
        $id=$event['id'];
        $ref=substr($row['exchange_operation_id'],strlen('withdrawal:ndax-dust:'));
        $source=$this->pending[$id]['remaining'][$ref]??null;
        if (!$source || $this->pending[$id]['event']!==$event || !$matches
            || $source['currency']!==$row['currency'] || $source['amount']!==$row['amount']) {
            throw new RuntimeException('Inconsistent NDAX dust source.');
        }
        $group=&$this->pending[$id];
        foreach ($matches as $match) {
            $lot=$pool[$match['lot_id']];
            if ($match['cost']===null || $lot['quote_currency']!==$group['quote']) {
                $group['cost']=null;
            } elseif ($group['cost']!==null) {
                $group['cost']=Numbers::add($group['cost'],$match['cost']);
            }
        }
        unset($group['remaining'][$ref]);
        if ($group['remaining']) { return; }
        $credit=$group['row'];
        $key='operation:'.$credit['id'].':deposit';
        $net=Numbers::sub($event['credit']['amount'],$event['fee']['amount']);
        if (($pool[$key]['quantity']??null)!==$net || bccomp($net,'0',24)<=0) {
            throw new RuntimeException('Inconsistent NDAX dust proceeds.');
        }
        $cost=$group['cost'];
        $price=$cost===null?null:Numbers::decimal(bcdiv($cost,$net,24));
        $pool[$key]['cost_amount']=$pool[$key]['acquisition_cost']=$cost;
        $pool[$key]['unit_cost']=$price;
        $meta=Numbers::decode($credit['metadata_json']);
        $basis=['source'=>'ndax_dust','quote'=>$group['quote'],'cost_amount'=>$cost,'net_quantity'=>$net,'price'=>$price];
        // Retain a reviewed version only while full replay reproduces the
        // exact source cost, net credit and price. Never certify a changed lot.
        $reviews=$meta['m3']['financial_reviews']??[];
        $review=$reviews?end($reviews):null;
        if (($review['semantics']??null)===FinancialSemantics::VERSION
            && ($review['decision']['action']??null)==='retain'
            && array_diff_key($review['before']['basis']??[],['semantics'=>1])===$basis
            && $cost!==null && $price===($review['before']['price_basis']??null)) {
            $basis['semantics']=FinancialSemantics::VERSION;
        }
        if (($meta['m3']['basis']??null)!==$basis) {
            $meta['m3']['basis']=$basis;
            $db->execute('UPDATE operations SET price_basis=?,metadata_json=? WHERE id=?',
                [$price,Numbers::json($meta),$credit['id']]);
            $db->touch($credit['account_id'],$credit['market_id']);
        }
        unset($this->pending[$id]);
    }

    public function finish(): void
    {
        if ($this->pending) { throw new RuntimeException('Incomplete NDAX dust acquisition basis.'); }
    }
}

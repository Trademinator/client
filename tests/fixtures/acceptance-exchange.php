<?php
declare(strict_types=1);
use Trademinator\Client\M4\Decimal as D;
use Trademinator\Client\M5\{Authorization,Qualification,ExchangePort,AccountingPort};

function market(string $symbol='XRP/USD'):array { return ['account_id'=>'fixture-account','exchange'=>'bitso','symbol'=>$symbol]; }
function rules(bool $gtd=false):array {
    return ['tick_size'=>'0.01','amount_step'=>'0.1','minimum_amount'=>'0.1','minimum_cost'=>'10',
        'highest_fee'=>'0.02','fee_asset'=>'quote','buy_gtd'=>$gtd];
}
function wallet(string $usd='100',string $xrp='10'):array {
    return ['USD'=>['free'=>$usd,'used'=>'0','total'=>$usd],'XRP'=>['free'=>$xrp,'used'=>'0','total'=>$xrp]];
}
final class FakeExchange implements ExchangePort
{
    public array $log=[],$orders=[],$submitted=[],$wallet,$rulesOverride=[];
    public ?string $failId=null;
    public bool $formatWallet=false;
    public bool $loseSubmit=false,$loseCancel=false,$gtd=false,$unverifiable=false;
    public int $sequence=0;
    public function __construct() { $this->wallet=wallet(); }
    public function rules(array $market):array { $this->log[]='rules';return array_replace(rules($this->gtd),$this->rulesOverride); }
    public function openOrders(array $market):array {
        $this->log[]='open';
        return array_values(array_map(fn($o)=>$o['id'],array_filter($this->orders,
            fn($o)=>$o['symbol']===$market['symbol']&&in_array($o['status'],['open','partially_filled'],true))));
    }
    public function order(array $market,string $id):array {
        $this->log[]='order:'.$id;
        if ($this->unverifiable) { throw new RuntimeException('order lookup lost'); }
        return $this->orders[$id]??throw new RuntimeException('unknown order');
    }
    public function cancel(array $market,string $id):void {
        $this->log[]='cancel:'.$id;
        if ($this->loseCancel || $this->failId===$id) { throw new RuntimeException('cancel lost'); }
        $this->orders[$id]['status']='cancelled';
    }
    public function submit(array $market,array $order,?Closure $beforeWrite=null):array {
        if ($beforeWrite===null) { throw new RuntimeException('Missing offline financial handoff guard.'); }
        $beforeWrite();
        $this->log[]='submit:'.$order['role'];
        $id='exchange-'.(++$this->sequence);
        $this->submitted[]=$order;
        $this->orders[$id]=['id'=>$id,'symbol'=>$market['symbol'],'side'=>strtoupper($order['side']),
            'type'=>'LIMIT','status'=>'open','amount'=>$order['quantity'],'filled'=>'0','price'=>$order['price']];
        if ($this->loseSubmit) { $this->loseSubmit=false;throw new RuntimeException('ack lost after accepting order'); }
        return ['id'=>$id];
    }
    public function balances(array $market):array {
        $this->log[]='wallet';if(!$this->formatWallet){return $this->wallet;}
        $out=array_reverse($this->wallet,true);foreach($out as &$row){$row=array_reverse($row,true);foreach($row as &$value){$value=bcadd($value,'0',24);}unset($value);}unset($row);return $out;
    }
    public function manual(string $id,string $symbol='XRP/USD'):void {
        $this->orders[$id]=['id'=>$id,'symbol'=>$symbol,'side'=>'BUY','type'=>'LIMIT','status'=>'partially_filled',
            'amount'=>'10','filled'=>'2','price'=>'2'];
    }
}
final class FakeAccounting implements AccountingPort
{
    public bool $complete=true,$changed=false;
    public array $observed=[];
    public function __construct(private FakeExchange $exchange,private Closure $clock) {}
    public function withOwnership(array $market,callable $work):mixed { return $work(); }
    public function reconcile(array $m,array $ids,int $afterMs):array {
        $this->exchange->log[]='comptability';$this->observed=$ids;
        return ['reconciled'=>$this->complete,'balances'=>$this->exchange->wallet,'at_ms'=>($this->clock)()];
    }
    public function invalidate(array $market):void { $this->exchange->log[]='invalidate'; }
    public function assertCurrent(array $market):void { if ($this->changed) { throw new RuntimeException('revision changed'); } }
    public function sellCapacity(array $m,string $price,array $r,string $profit,string $reserved):string {
        return D::max('0',D::sub('6',$reserved));
    }
}
function approved(array $markets):array {
    return [new Authorization(['enabled'=>true,'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS','scopes'=>$markets]),
        new Qualification(array_map(fn($m)=>$m+['offline'=>true,'read_only'=>true,'controlled_live'=>true],$markets))];
}

<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;
/** Exact price index for absolute-volume books; no unary float arithmetic or truthy decimal zero. */
final class DecimalBookSide extends \ccxt\pro\OrderBookSide
{
    public function __construct($deltas=[],$depth=null,public bool $descending=false){parent::__construct($deltas,$depth);}
    public function storeArray($delta)
    {
        $price=\Trademinator\Client\M3\Numbers::decimal($delta[0]??null);
        $size=\Trademinator\Client\M3\Numbers::decimal($delta[1]??null);
        if(bccomp($price,'0',24)<=0){throw new \RuntimeException('Invalid book price.');}
        $key=$this->descending?bcsub('0',$price,24):$price;
        // Preserve native integer fixtures; real string prices remain strings throughout.
        $stored=is_int($delta[0])?($this->descending?-$delta[0]:$delta[0]):$key;
        $low=0;$high=count($this->index);
        while($low<$high){$mid=intdiv($low+$high,2);if(bccomp((string)$this->index[$mid],$key,24)<0){$low=$mid+1;}else{$high=$mid;}}
        $exists=$low<count($this->index) && bccomp((string)$this->index[$low],$key,24)===0;
        if(bccomp($size,'0',24)===0){
            if($exists){array_splice($this->index,$low,1);$rows=$this->getArrayCopy();array_splice($rows,$low,1);$this->exchangeArray($rows);}
        }elseif($exists){$row=$this[$low];$row[1]=$delta[1];$this[$low]=$row;}
        else{array_splice($this->index,$low,0,[$stored]);$rows=$this->getArrayCopy();array_splice($rows,$low,0,[$delta]);$this->exchangeArray($rows);}
        $this->assertIndexAligned();
    }
    public function copy(){return new self($this->getArrayCopy(),$this->depth,$this->descending);}
}

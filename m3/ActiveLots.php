<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use SplPriorityQueue;
/** Active LIFO indexes; immutable history stays in the caller's pool for evidence and dust provenance. */
final class ActiveLots
{
    private array $pending=[],$waiting=[],$heaps=[],$totals=[],$ranks=[];
    private int $next=0;
    public int $visited=0;
    public function __construct(private array &$pool)
    {
        foreach(array_keys($pool) as $rank=>$key){$this->ranks[$key]=$rank;$this->pending[]=$key;}
        usort($this->pending,fn($a,$b)=>strcmp($this->when($a),$this->when($b))?:($this->ranks[$a]<=>$this->ranks[$b]));
    }
    private function when(string $key):string{return $this->pool[$key]['available_at']??$this->pool[$key]['acquired_at'];}
    private function add(string $key):void
    {
        $lot=$this->pool[$key];if(bccomp($lot['quantity'],'0',24)<=0){return;}
        $currency=$lot['currency'];$this->heaps[$currency]??=new SplPriorityQueue();
        $this->heaps[$currency]->insert($key,-$this->ranks[$key]);
        $this->totals[$currency]=Numbers::add($this->totals[$currency]??'0',$lot['quantity']);
    }
    public function advance(string $at,array $completed):void
    {
        while(isset($this->pending[$this->next]) && $this->when($this->pending[$this->next])<=$at){
            $key=$this->pending[$this->next++];$execution=$this->pool[$key]['execution']??null;
            if($execution!==null && !isset($completed[$execution])){$this->waiting[$execution][]=$key;}else{$this->add($key);}
        }
    }
    public function complete(string $execution):void
    {
        foreach($this->waiting[$execution]??[] as $key){$this->add($key);}unset($this->waiting[$execution]);
    }
    public function shortfalls(array $required):array
    {
        foreach($required as $currency=>$amount){$left=Numbers::sub($amount,Numbers::min($amount,$this->totals[$currency]??'0'));
            if(bccomp($left,'0',24)===0){unset($required[$currency]);}else{$required[$currency]=$left;}}
        return $required;
    }
    public function prefix(string $currency,string $quantity):array
    {
        $heap=$this->heaps[$currency]??null;$keys=[];$result=[];$left=$quantity;
        try{
            while($heap!==null && !$heap->isEmpty() && bccomp($left,'0',24)>0){
                $key=$heap->extract();++$this->visited;$lot=$this->pool[$key];
                if(bccomp($lot['quantity'],'0',24)===0){continue;}
                $keys[]=$key;$result[]=$lot;$left=Numbers::sub($left,Numbers::min($left,$lot['quantity']));
            }
        }finally{foreach($keys as $key){$heap->insert($key,-$this->ranks[$key]);}}
        if(bccomp($left,'0',24)>0){throw new \RuntimeException('Active inventory index disagrees with funding proof.');}
        return $result;
    }
    public function consumed(string $key,string $amount):void
    {
        $currency=$this->pool[$key]['currency'];$this->totals[$currency]=Numbers::sub($this->totals[$currency],$amount);
    }
}

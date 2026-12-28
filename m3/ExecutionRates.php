<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use Trademinator\Client\M1\Database;

/** Only actual, account-scoped fills. Never consume a valuation as another fill. */
final class ExecutionRates
{
    private array $fresh=[];
    private array $memo=[];
    public function __construct(private Database $db,private string $id,array $fills)
    {
        foreach ($fills as $f) {
            $this->fresh[$f['symbol']][intdiv($f['timestamp'],60000)][]=$f;
        }
    }

    public function rate(string $base,string $quote,int $at):?array
    {
        $key=$base.'/'.$quote.':'.$at;
        if (array_key_exists($key,$this->memo)) { return $this->memo[$key]; }
        if (count($this->memo)>=4096) { array_shift($this->memo); }
        $best=null;
        foreach ([[$base.'/'.$quote,false],[$quote.'/'.$base,true]] as [$pair,$inverse]) {
            $lo=max(0,$at-60000);
            $fills=[];
            $q=$this->db->pdo()->prepare("SELECT DISTINCT o.metadata_json FROM order_history_fills f
                JOIN orders o ON o.id=f.order_id AND o.account_id=f.account_id
                JOIN markets m ON m.id=o.market_id AND m.account_id=f.account_id
                WHERE f.account_id=? AND f.at_ms BETWEEN ? AND ? AND m.symbol=?");
            $q->execute([$this->id,$lo,$at,$pair]);
            while (($json=$q->fetchColumn())!==false) {
                foreach (Numbers::decode($json)['m3']['fills']??[] as $f) {
                    if (($f['symbol']??null)===$pair && $f['timestamp']>=$lo && $f['timestamp']<=$at) { $fills[$f['id']]=$f; }
                }
            }
            for ($m=intdiv($lo,60000);$m<=intdiv($at,60000);++$m) {
                foreach ($this->fresh[$pair][$m]??[] as $f) {
                    if ($f['timestamp']<$lo || $f['timestamp']>$at) { continue; }
                    if (isset($fills[$f['id']]) && $fills[$f['id']]!==$f) { throw new \RuntimeException('Conflicting execution evidence.'); }
                    $fills[$f['id']]=$f;
                }
            }
            if (!$fills) { continue; }
            $t=max(array_column($fills,'timestamp'));
            if ($best && $best['price_time_ms']>=$t) { continue; }
            ksort($fills,SORT_STRING);
            $qty=$cost='0'; $refs=[];
            foreach ($fills as $f) {
                if ($f['timestamp']!==$t) { continue; }
                $qty=Numbers::add($qty,$f['amount']);
                $cost=Numbers::add($cost,$f['cost']);
                $refs[]=hash('sha256',Numbers::json($f));
            }
            if (bccomp($qty,'0',24)<=0 || bccomp($cost,'0',24)<=0) { continue; }
            $price=Numbers::decimal($inverse?bcdiv($qty,$cost,24):bcdiv($cost,$qty,24));
            if (bccomp($price,'0',24)<=0) { continue; }
            $best=['price'=>$price,'price_time_ms'=>$t,'symbol'=>$pair,'inverse'=>$inverse,
                'method'=>'execution_vwap','quantity'=>$qty,'gross_cost'=>$cost,
                'fill_count'=>count($refs),'evidence'=>hash('sha256',implode('',$refs)),
                'requires_confirmation'=>true];
        }
        return $this->memo[$key]=$best;
    }
}

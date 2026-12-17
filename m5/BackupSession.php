<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M4\Decimal as D;

/** A captured inference sequence is replayed in order, never as a price lookup table. */
final class BackupSession
{
    public array $trace=[];
    public function __construct(private readonly ?\Closure $request=null,private readonly ?\Closure $clock=null,private readonly ?\Closure $measure=null) {}

    public function choose(array $input,string $side,string $main,string $tick,array $levels,int $now,int $next,
        callable $eligible):?string
    {
        $this->trace=['reason'=>'missing_partial_inference'];
        $context=$input['backup_context']??[];
        $baseline=$input['confidence']??null;
        if (($context['supported']??false)!==true || (!is_int($baseline) && !is_float($baseline))
            || !is_string($input['model_id']??null) || empty($context['context_id'])) { return null; }
        try {
            $period=$context['period_ms']??0;
            $rows=$context['candles']??[];
            $horizon=intdiv($next-$now,2);
            $expiry=min($input['expires_at_ms']??$next,$context['expires_at_ms']??PHP_INT_MAX);
            if (!is_int($period) || $period<1 || !$rows || $horizon<1 || $expiry<=$now) { return null; }
            $end=null;
            foreach ($rows as $row) {
                if (count($row)!==6 || !is_int($row[0]) || ($end!==null && $end!==$row[0])) { return null; }
                $end=$row[0]+$period;
                foreach ([1,2,3,4,5] as $i) { D::value($row[$i],$i!==5); }
            }
            if ($end>$now || $now-$end>=$period) { return null; }
            $forecast=BackupPricing::forecast($side,$main,$rows,$period,$horizon,
                D::value($context['local_atr'],true),D::value($context['server_atr'],true),$tick,$levels,$context['direction']??[],$context['winner']??null);
            if ($now+$horizon>=$expiry || !$forecast) { $this->trace=['reason'=>'no_valid_projection'];return null; }
            if ($this->measure) { ($this->measure)($input,$forecast); }
            $this->trace=['reason'=>'confidence_unavailable','forecast'=>$forecast,'requests'=>[]];
            if (!isset($context['observed'],$context['elapsed_ms'])) {
                $this->trace['reason']='missing_observed_volume';
                return null;
            }
            $observed=$context['observed'];
            $at=$now+$horizon;
            $elapsed=$context['elapsed_ms'];
            if (!is_int($elapsed) || $elapsed<=0 || $observed[0]+$elapsed>$now) { return null; }
            $infer=function(string $price)use($observed,$elapsed,$input,$context,$at,$expiry) {
                $body=['model_id'=>$input['model_id'],'context_id'=>$context['context_id'],'projected_at_ms'=>$at,
                    'observed'=>$observed,'elapsed_ms'=>$elapsed,'candle'=>BackupPricing::partial($observed,$price,$elapsed,$at-$observed[0])];
                $record=$input['backup_answers'][count($this->trace['requests'])]??[];
                $answer=$this->request?($this->request)($body,$expiry):$record;
                foreach (['model_id','context_id','projected_at_ms'] as $key) {
                    if (($answer[$key]??null)!==$body[$key]) { return null; }
                }
                if (D::cmp(D::value($answer['price']??null,true),$price)!==0) { return null; }
                $this->trace['requests'][]=array_intersect_key($answer,array_flip(
                    ['model_id','context_id','projected_at_ms','price','comparable','action','confidence']));
                return $answer;
            };
            $result=BackupPricing::select($side,$main,$tick,$forecast,$baseline,$eligible,$infer,
                fn()=>($this->clock?($this->clock)():$now)<$expiry);
            $this->trace['reason']=$result===null?'no_qualified_price':'accepted';
            return $result;
        } catch (\Throwable $error) {
            $this->trace['reason']='backup_unavailable';
            $this->trace['error']=$error::class;
            return null;
        }
    }
}

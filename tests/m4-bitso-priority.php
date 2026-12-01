<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M4\BitsoPollPlan;

$checks=0;
function verifyPriority(bool $check,string $message):void {
    global $checks;
    if (!$check) { throw new RuntimeException($message); }
    $checks++;echo 'PASS '.$message.PHP_EOL;
}
$previous = getenv('TRADEMINATOR_M4_BITSO_PRIORITY');
$config = ['source_exchange'=>'bitso','stale_ms'=>30000,
    'markets'=>[
        'SOL/USD'=>['evaluation_ms'=>28800000],
        'XRP/MXN'=>['evaluation_ms'=>4800000],
        'XRP/USD'=>['evaluation_ms'=>300000],
    ]];
$now=100000;
$books = ['SOL/USD'=>['time_ms'=>$now-9000],
    'XRP/MXN'=>['time_ms'=>$now-5000],
    'XRP/USD'=>['time_ms'=>$now-1000]];
$state=['books'=>$books,'orders'=>[],'paused'=>[]];
$all=array_keys($config['markets']);
try {
    putenv('TRADEMINATOR_M4_BITSO_PRIORITY');
    verifyPriority(BitsoPollPlan::select($config,$state,[],$now)===$all,
        'Disabled optimization preserves the original complete polling cycle');
    putenv('TRADEMINATOR_M4_BITSO_PRIORITY=1');
    verifyPriority(BitsoPollPlan::select($config,$state,[],$now)===['XRP/USD','SOL/USD'],
        'Fast 15m pair and oldest slow pair share the first optimized cycle');
    $updated=$state;$updated['books']['SOL/USD']['time_ms']=$now;
    verifyPriority(BitsoPollPlan::select($config,$updated,[],$now)===['XRP/USD','XRP/MXN'],
        'Slow pairs alternate by actual persisted book age');
    $missing=$state;unset($missing['books']['SOL/USD']);
    verifyPriority(BitsoPollPlan::select($config,$missing,[],$now)===$all,
        'Uninitialized book forces full polling');
    $stale=$state;$stale['books']['SOL/USD']['time_ms']=$now-15000;
    verifyPriority(BitsoPollPlan::select($config,$stale,[],$now)===$all,
        'Approaching the stale threshold forces full polling');
    $paused=$state;$paused['paused']['SOL/USD']=true;
    verifyPriority(BitsoPollPlan::select($config,$paused,[],$now)===$all,
        'Paused market never gets deprioritized during recovery');
    $open=$state;$open['orders']=[['symbol'=>'SOL/USD','status'=>'open']];
    verifyPriority(BitsoPollPlan::select($config,$open,[],$now)===$all,
        'An open order on any pair restores full polling for trade safety');
    $due=['SOL/USD'=>$now-1];
    verifyPriority(BitsoPollPlan::select($config,$state,$due,$now)===$all,
        'An evaluation due on a slower market restores full polling');
    $wrong=$config;$wrong['source_exchange']='ndax';
    verifyPriority(BitsoPollPlan::select($wrong,$state,[],$now)===$all,
        'Other exchanges are completely unaffected');
    $short=$config;unset($short['markets']['XRP/MXN']);
    verifyPriority(BitsoPollPlan::select($short,$state,[],$now)===array_keys($short['markets']),
        'Runs with fewer than three pairs retain the original polling');
    $tie=$config;$tie['markets']['SOL/USD']['evaluation_ms']=300000;
    verifyPriority(BitsoPollPlan::select($tie,$state,[],$now)===$all,
        'Ambiguous fastest-market priorities preserve original polling');
    $long=$config;$long['markets']['XRP/USD']['evaluation_ms']=300001;
    verifyPriority(BitsoPollPlan::select($long,$state,[],$now)===$all,
        'No short evaluation interval means no automatic prioritization');
    verifyPriority($state['books']===$books,
        'Selection never mutates the stored observation history');
    // Virtual time models CCXT's two-second per-request throttle and the
    // Client's 500ms loop delay, without calling any exchange endpoint.
    $simulate=static function(bool $optimized)use($config):array {
        putenv('TRADEMINATOR_M4_BITSO_PRIORITY='.($optimized?'1':'0'));
        $now=100000;$end=$now+180000;
        $state=['books'=>[],'orders'=>[],'paused'=>[]];$last=[];$worst=[];
        $books=[];$requests=[];
        while($now<$end) {
            $selection=BitsoPollPlan::select($config,$state,[],$now);
            foreach($config['markets'] as $symbol=>$market) {
                if(!in_array($symbol,$selection,true)) {continue;}
                $now+=2000;$requests[]=$now;
                if(isset($last[$symbol])) {
                    $worst[$symbol]=max($worst[$symbol]??0,$now-$last[$symbol]);
                }
                $last[$symbol]=$now;
                $state['books'][$symbol]=['time_ms'=>$now];
                $books[$symbol]=($books[$symbol]??0)+1;
                $now+=2000;$requests[]=$now;
            }
            $now+=500;
        }
        return ['books'=>$books,'worst_ms'=>$worst,'requests'=>$requests];
    };
    $base=$simulate(false);$optimized=$simulate(true);
    verifyPriority(($optimized['books']['XRP/USD']??0)>($base['books']['XRP/USD']??0),
        'Under the CCXT throttle, short-period market receives more observations');
    verifyPriority(max($optimized['worst_ms'])<30000,
        'Slow-period polling never crosses the configured 30s stale limit in healthy simulated traffic');
    $maxRolling=0;
    foreach($optimized['requests'] as $t) {
        $maxRolling=max($maxRolling,count(array_filter($optimized['requests'],
            static fn($at)=>$at>$t-60000 && $at<=$t)));
    }
    verifyPriority($maxRolling<=30,
        'Optimized scheduler remains within the existing 30 public requests/minute throttle');
    putenv('TRADEMINATOR_M4_BITSO_PRIORITY=1');
    echo json_encode(['suite'=>'m4-bitso-priority','checks'=>$checks,
        'status'=>'passed','network_requests'=>0,'exchange_orders_submitted'=>0],JSON_PRETTY_PRINT).PHP_EOL;
} finally {
    if($previous===false) {putenv('TRADEMINATOR_M4_BITSO_PRIORITY');}
    else {putenv('TRADEMINATOR_M4_BITSO_PRIORITY='.$previous);}
}

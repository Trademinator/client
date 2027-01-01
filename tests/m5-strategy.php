<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M4\{Decimal as D,Engine};
use Trademinator\Client\M5\Strategy;

$checks=0;
function strategyCheck(bool $ok,string $label):void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$label); }
    ++$checks;echo 'PASS '.$label.PHP_EOL;
}
function strategyRefuses(callable $run,string $label):void
{
    try { $run(); }
    catch (RuntimeException|InvalidArgumentException) { strategyCheck(true,$label);return; }
    strategyCheck(false,$label);
}
function strategyEvidence():array
{
    return ['book'=>['bids'=>[['99.993','10'],['99','20']],'asks'=>[['100.007','10'],['101','20']],
            'observed_at_ms'=>245000],
        'candles'=>[
            [60000,'103','104','102','103','100'],
            [120000,'102','103','101','102','200'],
            [180000,'99','100','98','99','300'],
        ],
        'risk'=>['risk_factor'=>'0.25','algorithm_version'=>'questionnaire-risk-v1','source'=>'default'],
        'quote_markets'=>2,'campaign'=>null,'period_ms'=>60000,
        'volume_participation'=>'0.01','minimum_profit'=>'0','policy'=>'two_order'];
}

$market=['account_id'=>'strategy-fixture','exchange'=>'cryptocom','symbol'=>'ETH/USD'];
$signal=['action'=>'buy','eligible'=>true,'expires_at_ms'=>255000];
$rules=['tick_size'=>'0.01'];
$context=['now_ms'=>245000,'slot_ms'=>240000,'next_evaluation_ms'=>265000,'expires_at_ms'=>255000,'stale_ms'=>30000];
$run=static fn(array $evidence,?array $s=null,?array $c=null,?array $r=null):array=>
    Strategy::candidates($market,$s??$signal,$r??$rules,$evidence,$c??$context);

$evidence=strategyEvidence();$before=serialize([$market,$signal,$rules,$evidence,$context]);
$buy=$run($evidence);
strategyCheck(Strategy::VERSION==='m5-strategy-v2' && Engine::VERSION==='m4-paper-v1',
    'new decision contract is distinct from the frozen M4 simulator version');
strategyCheck(D::cmp($buy['main']['price'],'100')===0,'BUY Main uses best ask and approved downward tick rounding');
strategyCheck(D::cmp($buy['backup']['price'],'99')===0,
    'BUY Backup projects signed close speed through the next evaluation, not signal expiry');
strategyCheck(D::cmp($buy['main']['liquidity_cap'],'6')===0 && $buy['main']['quote_markets']===2
    && $buy['main']['risk_factor']==='0.25','BUY uses three closed volumes, participation and verified risk/count evidence');
strategyCheck($buy['backup']['liquidity_cap']===$buy['main']['liquidity_cap']
    && !array_key_exists('quantity',$buy['main']) && !array_key_exists('authorization',$buy['main']),
    'candidate layer leaves order sizing and execution permission to existing gates');
strategyCheck($run($evidence)===$buy && serialize([$market,$signal,$rules,$evidence,$context])===$before,
    'candidate calculation is deterministic and does not mutate its evidence');

$single=$evidence;$single['policy']='main_only';
strategyCheck(array_keys($run($single))===['main'],'main-only policy suppresses Backup');
$flat=$evidence;$flat['candles'][2]=[180000,'102','103','101','102','300'];
strategyCheck(array_keys($run($flat))===['main'],'zero price speed cannot create an equal-price Backup');
$rising=$evidence;$rising['candles'][2]=[180000,'105','106','104','105','300'];
strategyCheck(array_keys($run($rising))===['main'],'BUY ignores a projected price above Main');
$negative=$evidence;$negative['candles'][1]=[120000,'1000','1001','999','1000','200'];
strategyCheck(array_keys($run($negative))===['main'],'nonpositive projected price cannot create Backup');
$sellSignal=array_replace($signal,['action'=>'sell']);$sell=$run($rising,$sellSignal);
strategyCheck(D::cmp($sell['main']['price'],'100')===0 && D::cmp($sell['backup']['price'],'101')===0,
    'SELL Main uses best bid and upward ticks; Backup strictly improves the price');
strategyCheck($sell['main']['minimum_profit']==='0' && !array_key_exists('quantity',$sell['main'])
    && !array_key_exists('liquidity_cap',$sell['main']),
    'SELL passes profit policy while leaving quantity to authoritative Comptability');
strategyCheck(array_keys($run($evidence,$sellSignal))===['main'],'SELL ignores a projected price below Main');

$sameBuy=$evidence;$sameBuy['campaign']=['side'=>'buy','quantity'=>'3','value'=>'300','last_price'=>'101'];
strategyCheck($run($sameBuy)===[],'same-side BUY must strictly improve the actual fill campaign average');
$sameBuy['campaign']['value']='303';
strategyCheck(isset($run($sameBuy)['main']),'lower BUY price may continue the existing campaign');
$sameBuy['campaign']['value']='300.000000000000000000000001';
strategyCheck(isset($run($sameBuy)['main']),'campaign comparison preserves improvement smaller than a truncated average unit');
$sameSell=$rising;$sameSell['campaign']=['side'=>'sell','quantity'=>'3','value'=>'300','last_price'=>'99'];
strategyCheck($run($sameSell,$sellSignal)===[],'same-side SELL must strictly improve the actual fill campaign average');
$sameSell['campaign']['value']='297';
strategyCheck(isset($run($sameSell,$sellSignal)['main']),'higher SELL price may continue the existing campaign');
foreach (['99','100'] as $last) {
    $sameBuy['campaign']['last_price']=$last;
    strategyCheck($run($sameBuy)===[],'BUY fails last-fill test despite improving average at '.$last);
}
foreach (['100','101'] as $last) {
    $sameSell['campaign']['last_price']=$last;
    strategyCheck($run($sameSell,$sellSignal)===[],'SELL fails last-fill test despite improving average at '.$last);
}
$opposite=$evidence;$opposite['campaign']=['side'=>'sell','quantity'=>'3','value'=>'300','last_price'=>'99'];
strategyCheck(isset($run($opposite)['main']),'opposite-side decision starts a new campaign');

$noVolume=$evidence;foreach ($noVolume['candles'] as &$row) { $row[5]='0'; }unset($row);
strategyCheck(D::cmp($run($noVolume)['main']['liquidity_cap'],'0')===0,'zero observed volume cannot become invented BUY liquidity');
$injected=$evidence;$injected['q3bar']='999999';
strategyCheck($run($injected)===$buy,'live candidate forecast never trusts the frozen replay-only q3bar override');
$boundary=$evidence;$boundary['book']['observed_at_ms']=215000;
strategyCheck(isset($run($boundary)['main']),'book at the configured freshness boundary is valid');

$tiny=$evidence;
$tiny['book']=['bids'=>[['0.000000039','10']],'asks'=>[['0.000000043','10']],'observed_at_ms'=>245000];
$tiny['candles']=[[60000,'0.00000009','0.00000009','0.00000009','0.00000009','0.1'],
    [120000,'0.00000006','0.00000006','0.00000006','0.00000006','0.1'],
    [180000,'0.00000003','0.00000003','0.00000003','0.00000003','0.1']];
$tinyResult=$run($tiny,r:['tick_size'=>'0.00000001']);
strategyCheck(D::cmp($tinyResult['main']['price'],'0.00000004')===0
    && D::cmp($tinyResult['backup']['price'],'0.00000003')===0
    && D::cmp($tinyResult['main']['liquidity_cap'],'0.003')===0,
    'tiny prices and volumes retain decimal-string precision through projection');
strategyCheck(Strategy::candidates($market,['action'=>'hold'],[],[],[])===[]
    && Strategy::candidates($market,['action'=>'hodl'],[],[],[])===[],
    'HOLD produces no candidates or need for sizing evidence');

$badEvidence=[
    'stale book'=>static function(array &$e):void { $e['book']['observed_at_ms']=214999; },
    'future book'=>static function(array &$e):void { $e['book']['observed_at_ms']=245001; },
    'missing book observation'=>static function(array &$e):void { unset($e['book']['observed_at_ms']); },
    'empty order-book side'=>static function(array &$e):void { $e['book']['asks']=[]; },
    'crossed book'=>static function(array &$e):void { $e['book']['asks'][0][0]='99.99'; },
    'unordered book'=>static function(array &$e):void { $e['book']['asks']=array_reverse($e['book']['asks']); },
    'duplicated book price'=>static function(array &$e):void { $e['book']['bids'][1][0]=$e['book']['bids'][0][0]; },
    'floating-point book price'=>static function(array &$e):void { $e['book']['asks'][0][0]=100.007; },
    'zero visible depth'=>static function(array &$e):void { $e['book']['bids'][0][1]='0'; },
    'missing closed candle'=>static function(array &$e):void { array_shift($e['candles']); },
    'gap between candles'=>static function(array &$e):void { $e['candles'][1][0]=130000; },
    'duplicated candle'=>static function(array &$e):void { $e['candles'][2][0]=$e['candles'][1][0]; },
    'open candle'=>static function(array &$e):void { $e['candles'][2][0]=240000; },
    'stale latest closed candle'=>static function(array &$e):void { foreach ($e['candles'] as &$row) { $row[0]-=55000; }unset($row); },
    'invalid OHLC bounds'=>static function(array &$e):void { $e['candles'][1][2]='101'; },
    'floating-point candle volume'=>static function(array &$e):void { $e['candles'][1][5]=200.0; },
    'zero candle period'=>static function(array &$e):void { $e['period_ms']=0; },
    'unverified local risk source'=>static function(array &$e):void { $e['risk']['source']='local'; },
    'unknown risk algorithm'=>static function(array &$e):void { $e['risk']['algorithm_version']='unreviewed-v2'; },
    'changed default risk'=>static function(array &$e):void { $e['risk']['risk_factor']='0.5'; },
    'risk below agreed floor'=>static function(array &$e):void { $e['risk']['source']='questionnaire';$e['risk']['risk_factor']='0.009'; },
    'risk above full capital'=>static function(array &$e):void { $e['risk']['source']='questionnaire';$e['risk']['risk_factor']='1.01'; },
    'floating-point risk'=>static function(array &$e):void { $e['risk']['risk_factor']=0.25; },
    'zero quote-market count'=>static function(array &$e):void { $e['quote_markets']=0; },
    'untyped quote-market count'=>static function(array &$e):void { $e['quote_markets']='2'; },
    'invalid participation'=>static function(array &$e):void { $e['volume_participation']='1'; },
    'missing profit policy'=>static function(array &$e):void { unset($e['minimum_profit']); },
    'missing last execution'=>static function(array &$e):void { $e['campaign']=['side'=>'buy','quantity'=>'1','value'=>'101']; },
    'missing campaign evidence'=>static function(array &$e):void { unset($e['campaign']); },
    'zero campaign quantity'=>static function(array &$e):void { $e['campaign']=['side'=>'buy','quantity'=>'0','value'=>'300','last_price'=>'101']; },
    'floating-point campaign value'=>static function(array &$e):void { $e['campaign']=['side'=>'buy','quantity'=>'3','value'=>300.0]; },
    'unknown order policy'=>static function(array &$e):void { $e['policy']='unbounded'; },
];
foreach ($badEvidence as $label=>$mutate) {
    $bad=strategyEvidence();$mutate($bad);
    strategyRefuses(fn()=>$run($bad),$label.' blocks strategy candidates');
}

foreach ([
    'future scheduler slot'=>['slot_ms'=>245001],
    'elapsed evaluation'=>['next_evaluation_ms'=>245000],
    'expired submission deadline'=>['expires_at_ms'=>245000],
    'deadline beyond signal expiry'=>['expires_at_ms'=>255001],
    'deadline beyond next evaluation'=>['next_evaluation_ms'=>250000],
    'negative freshness tolerance'=>['stale_ms'=>-1],
    'floating-point time'=>['now_ms'=>245000.0],
] as $label=>$change) {
    strategyRefuses(fn()=>$run($evidence,c:array_replace($context,$change)),$label.' blocks strategy candidates');
}
strategyRefuses(fn()=>$run($evidence,s:array_replace($signal,['eligible'=>false])),
    'ineligible Server signal cannot provide a BUY candidate');
strategyRefuses(fn()=>$run($evidence,s:array_replace($signal,['action'=>'withdraw'])),
    'non-trading signal action is rejected');
strategyRefuses(fn()=>$run($evidence,r:['tick_size'=>0.01]),
    'floating-point tick size is rejected before rounding');

echo json_encode(['suite'=>'m5-strategy','status'=>'passed','checks'=>$checks,'network_requests'=>0,
    'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;

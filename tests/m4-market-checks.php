<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
require dirname(__DIR__).'/vendor/autoload.php';
use Trademinator\Client\M1\Config;
use Trademinator\Client\M4\{Live, MarketChecks, Server, Settings, Store};

$checks=0;
function verifyCheck(bool $ok, string $label): void {
    global $checks;
    if (!$ok) { throw new RuntimeException($label); }
    ++$checks;
    echo "PASS $label\n";
}
foreach ([1=>1,3=>1,5=>3,15=>5,30=>15,60=>30,240=>60,1440=>240] as $period=>$lower) {
    $s=new MarketChecks($period*60000, 0);
    verifyCheck(!$s->due($lower*60000-1) && $s->consume($lower*60000)===['lower_candle']
        && !$s->due($lower*60000), "The $period minute period uses $lower minute checkpoints");
}
$s=new MarketChecks(14400000,0);
$s->plan(4800000);
$s->request('wallet'); $s->request('refresh'); $s->request('wallet');
verifyCheck($s->nextObservation()===3600000, 'Wallet and manual hints do not move the displayed periodic deadline');
verifyCheck($s->consume(5000)===['wallet','refresh'] && !$s->due(5001), 'Concurrent manual and wallet requests share one check');
$s->orders(true,5000,['main'=>80000,'backup'=>115000]);
$s->orders(true,25000,['main'=>80000,'backup'=>115000]);
verifyCheck($s->nextObservation()===65000, 'Reading the earliest partial or fill check leaves the timer armed');
verifyCheck(!$s->due(64999) && $s->consume(65000)===['partial','before_fill'], 'Partial and ETA minus 15s coincide without drifting');
$s->orders(true,70000,['main'=>80000,'backup'=>115000]);
verifyCheck(!$s->due(94999) && $s->consume(95000)===['after_fill'], 'A later snapshot preserves the original ETA plus 15s');
$s->orders(false,96000,['backup'=>115000]);
verifyCheck($s->consume(100000)===['before_fill'] && !$s->due(125000), 'Only the still open Backup is tracked after the partial Main completes');
$s->orders(false,101000,[]);
verifyCheck(!$s->due(130000) && $s->consume(3600000)===['lower_candle'], 'Closing all orders clears ETA reminders without moving the lower candle');
verifyCheck($s->consume(4797000)===['pre_evaluation'], 'Pre-check occurs three seconds before a scheduled evaluation');
$s->plan(4800000);
verifyCheck(!$s->due(4800000), 'A repeated schedule cannot repeat a pre-check');
$s->evaluated(4800700); $s->plan(9600700);
verifyCheck(!$s->due(4803699) && $s->consume(4803700)===['post_evaluation'], 'Post-check follows actual evaluation completion');
$s->orders(true,4803000,[4807000]);
verifyCheck($s->consume(4803000)===['before_fill'], 'If a predicted fill is less than 15s away the first check is due now');
$s->unschedule();
verifyCheck($s->consume(4822000)===['after_fill'] && $s->consume(4864000)===['partial'], 'Stopping retains outstanding partial and ETA checks');
$s->orders(false,4864500,[]);
verifyCheck(!$s->due(9600700), 'Stopping has no residual pre, post or candle timer');
$s->reschedule(900000,9700000);
verifyCheck($s->consume(10000000)===['lower_candle'], 'Reactivation uses the new period');

$dir=sys_get_temp_dir().'/tm-market-checks-'.bin2hex(random_bytes(6));
putenv('TM_MARKET_CHECK_TEST=fixture');
$config=new Config(['data_dir'=>$dir,'server_url'=>'https://example.invalid','server_api_key_env'=>'TM_MARKET_CHECK_TEST']);
$store=new Store($dir.'/paper');
$settings=Settings::validate(['account'=>'fixture','source_exchange'=>'ndax','execution_exchange'=>'ndax','reporting_currency'=>'CAD',
    'balances'=>['CAD'=>'10000','SOL'=>'0'],'submission_delay_ms'=>0,'cancellation_delay_ms'=>0,'stale_ms'=>30000,
    'markets'=>['SOL/CAD'=>['tick_size'=>'0.01','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'0.5',
        'period_ms'=>14400000,'evaluation_ms'=>4800000,'intelligence'=>['subscription'=>'00000000-0000-4000-8000-000000000001',
            'period'=>'4h','model_id'=>'00000000-0000-4000-8000-000000000002','warmup'=>3]]]]);
final class CheckFeed
{
    public int $elapsed=0;
    public int $books=0;
    public int $trades=0;
    public int $candles=0;
    public int $inferences=0;
    public array $events=[];
    public function __construct(public string $scenario) {}
    public function clock():float { return 1800000000+$this->elapsed/1000; }
    public function sleep(int $us):void { $this->elapsed+=intdiv($us,1000); }
    public function close():void {}
    public function market(string $symbol):array { return ['spot'=>true]; }
    public function book(string $symbol):array {
        ++$this->books;
        if ($this->scenario==='error' && $this->books===2) { throw new RuntimeException('fixture unavailable'); }
        $amount=($this->scenario==='eta' || $this->elapsed<100000)?'0.25':'200';
        return ['timestamp'=>(int)floor($this->clock()*1000),'transport'=>'rest','bids'=>[['99','1']],'asks'=>[['100',$amount]]];
    }
    public function trades(string $symbol,?int $since):array { ++$this->trades;return []; }
    public function candles(string $symbol,string $period,int $limit):array {
        ++$this->candles;
        $rows=[];$step=14400000;$start=intdiv((int)floor($this->clock()*1000),$step)*$step;
        foreach ([3,2,1] as $i) { $rows[]=[$start-$step*$i,'100','101','98','100','100']; }
        return $rows;
    }
    public function record(array $record):void {
        $this->events[]=[$this->elapsed, $record['event'], $record['context']['reasons']??[], $record['context']['partial']??false];
    }
    public function requests():array {
        return $this->scenario==='quiet' ? match ($this->elapsed) {
            30000=>['refresh'], 50000=>['wallet'], 90000=>['wallet','refresh'], default=>[]
        } : [];
    }
}

foreach (['quiet'=>4810,'partial'=>200,'eta'=>820,'error'=>400] as $scenario=>$duration) {
    $feed=new CheckFeed($scenario);
    $server=new Server($config,static function () use ($feed) {
        ++$feed->inferences;
        return ['signal'=>['action'=>in_array($feed->scenario,['partial','eta'],true)?'buy':'hold']];
    });
    $store->create($scenario,$settings);
    $report=Live::run($store,$scenario,$server,$duration,$feed->record(...),static fn()=>$feed,
        requests:$feed->requests(...),clock:$feed->clock(...),sleep:$feed->sleep(...));
    $times=[];
    foreach ($feed->events as [$at,$event,$reasons,$partial]) {
        if ($event==='paper_market_event') { foreach ($reasons as $reason) { $times[$reason][]=$at; } }
        else { $times[$event][]=$at; }
    }
    echo $scenario.' '.json_encode($times).PHP_EOL;
    if ($scenario==='quiet') {
        verifyCheck($times['pre_evaluation']===[0,4797000] && $times['paper_evaluated']===[1000,4800000]
            && $times['post_evaluation']===[4000,4803000], '4h NDAX SOL/CAD has one pre and post check per 80-minute evaluation');
        verifyCheck($times['lower_candle']===[3600000] && $times['wallet']===[50000,90000] && $times['refresh']===[30000,90000],
            'Wallet and button checks leave the hourly baseline intact');
        verifyCheck($feed->books===8 && $feed->trades===8 && $feed->candles===2 && $feed->inferences===2,
            'No hidden public polling or extra Server calls between checkpoints');
        verifyCheck($report['gaps']===[] && isset($report['assumptions']['checkpoint_sampling']) && !$report['live_24h_observed'],
            'Planned sparse sampling does not pause the market or claim continuous coverage');
    } elseif ($scenario==='eta') {
        verifyCheck($times['before_fill']===[778000] && $times['after_fill']===[808000],
            'Three closed bars and the visible queue schedule both sides of the actual order estimate');
        verifyCheck($feed->inferences===1 && $report['fills']===1 && end($feed->events)[3],
            'An elapsed estimate cannot invent a fill or advance the evaluation');
    } elseif ($scenario==='partial') {
        verifyCheck($times['partial']===[61000,121000] && $report['fills']===2 && $feed->inferences===1,
            'A partial order is checked each minute and stops when filled without another decision');
        verifyCheck($feed->events[1][3] && !end($feed->events)[3], 'Paper events show the partial ending');
    } else {
        verifyCheck(count($report['gaps'])===1 && $feed->inferences===1 && count($times['paper_paused'])===1,
            'A real feed failure records a gap without starting an unscheduled decision');
    }
    verifyCheck($store->replay($scenario,$scenario.'-replay')['matched'], "Deterministic $scenario replay");
}
// The first market's post-check must not wait for every other symbol to start.
$many = $settings;
foreach (['BTC','ETH','LTC','XRP','DOGE','DOT','XLM'] as $asset) {
    $many['markets'][$asset.'/CAD']=$many['markets']['SOL/CAD'];
    $many['balances'][$asset]='0';
}
$feed=new CheckFeed('startup');
$store->create('startup',$many);
$events=[];
Live::run($store,'startup',new Server($config,static fn()=>['signal'=>['action'=>'hold']]),15,
    static function(array $event) use (&$events,$feed) {
        $events[$event['context']['symbol']][]=$feed->elapsed;
    },static fn()=>$feed,clock:$feed->clock(...),sleep:$feed->sleep(...));
echo "startup ".json_encode($events).PHP_EOL;
verifyCheck(count($events)===8 && count(array_filter($events,static fn(array $times)=>count($times)===3
    && $times[1]-$times[0]===1000 && $times[2]-$times[1]>=3000 && $times[2]-$times[1]<=3500))===8,
    'Eight simultaneous market starts still get both checks on time');
echo json_encode(['suite'=>'m4-market-checks','checks'=>$checks,'status'=>'passed','network_requests'=>0,'exchange_orders_submitted'=>0]).PHP_EOL;

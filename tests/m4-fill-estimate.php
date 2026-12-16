<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M4\FillEstimate;

$now = 10000000;
$book = ['bids'=>[[100,4],[99,1]], 'asks'=>[[101,3],[102,2]]];
$trades = [
    ['id'=>'a','timestamp'=>$now-60000,'side'=>'sell','price'=>101,'amount'=>1],
    ['id'=>'b','timestamp'=>$now-30000,'side'=>'sell','price'=>100,'amount'=>2],
    ['id'=>'c','timestamp'=>$now-60000,'side'=>'buy','price'=>100,'amount'=>1],
    ['id'=>'d','timestamp'=>$now-20000,'side'=>'buy','price'=>101,'amount'=>3],
];
$bars = [[$now-120000,99,101,99,100,4],[$now-60000,100,101,98,99,8]];
$count = 0;
$expect = static function (?int $actual, ?int $delay, string $reason) use ($now, &$count): void {
    if ($actual !== ($delay === null ? null : $now + $delay)) {
        throw new RuntimeException($reason.' got '.var_export($actual,true));
    }
    $count++;
};

$expect(FillEstimate::at($now,'buy','102','5',$book,[]),0,'Marketable against multiple levels');
$expect(FillEstimate::at($now,'sell','100','1',$book,[]),0,'Marketable SELL');
$expect(FillEstimate::at($now,'buy','101','5',$book,$trades),40000,'Only remaining depth needs flow');
$expect(FillEstimate::at($now,'buy','100','2',$book,$trades),120000,'Four ahead plus two, three sold per minute');
$expect(FillEstimate::at($now,'sell','101','1',$book,$trades),60000,'Three ahead plus one, four bought per minute');
$expect(FillEstimate::at($now,'buy','99','1',$book,$trades),120000,'Queue at same and better prices');
$expect(FillEstimate::at($now,'buy','95','1',$book,$trades),300000,'Distance dominates at one unit per minute');
$expect(FillEstimate::at($now,'sell','106','1',$book,$trades),300000,'SELL distance is symmetric');
$expect(FillEstimate::at($now,'buy','100','1',$book,[...array_reverse($trades),$trades[0],
    ['timestamp'=>$now+1,'side'=>'sell','price'=>100,'amount'=>999],
    ['timestamp'=>$now-3600001,'side'=>'sell','price'=>100,'amount'=>999]]),100000,'Ignore duplicate IDs and future or stale trades');
$expect(FillEstimate::at($now,'buy','100','2',$book,[$trades[1]],$bars),120000,'Sparse activity uses half of closed volume');
$expect(FillEstimate::at($now,'buy','100','2',$book,[],[...$bars,[$now,101,102,100,101,500]]),null,'Open candle excluded');
$expect(FillEstimate::at($now,'buy','100','2',$book,[]),null,'No activity');
$expect(FillEstimate::at($now,'buy','100','2',$book,[],[[$now-120000,99,99,99,99,0],[$now-60000,99,99,99,99,0]]),null,'No volume');
$expect(FillEstimate::at($now,'buy','98','1',$book,[],[[$now-120000,99,99,99,99,5],[$now-60000,99,99,99,99,6]]),null,'No movement toward distant level');
$expect(FillEstimate::at($now,'buy','100','0',$book,$trades),null,'Filled order');
$expect(FillEstimate::at($now,'buy','100','bad',$book,$trades),null,'Invalid input');
$expect(FillEstimate::at($now,'buy','100','9999999999999999999999',$book,$trades),null,'ETA cannot overflow');
echo "M4/M5 fill estimate PASS ($count checks)\n";

<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M6\{ChartProfit,Performance};

function profitCheck(bool $ok,string $what):void
{
    if (!$ok) { throw new RuntimeException($what); }
    echo 'PASS '.$what.PHP_EOL;
}

$dir=sys_get_temp_dir().'/gplus-profit-'.bin2hex(random_bytes(10));
mkdir($dir,0700);
mkdir($dir.'/paper',0700);
mkdir($dir.'/live',0700);
try {
    $database=new Database($dir.'/client.sqlite');
    $db=$database->pdo();
    $paper=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');
    $paper->exec('CREATE TABLE runs(id TEXT PRIMARY KEY,simulation_uuid TEXT,config TEXT,state TEXT)');
    $symbol='ETH/USD';
    $rule=['tick_size'=>'0.01','amount_step'=>'0.1','fee_asset'=>'quote','taker_fee'=>'0.01','minimum_profit'=>'0.1'];
    $config=['account'=>'paper','markets'=>[$symbol=>$rule]];
    $state=['orders'=>[],'lots'=>[
        ['id'=>'fill-1','remaining'=>'1','symbol'=>$symbol,'unit_cost'=>'80'],
        ['id'=>'fill-2','remaining'=>'1','symbol'=>$symbol,'unit_cost'=>'110']]];
    $save=static function()use($paper,&$state,&$config):void {
        $paper->prepare('REPLACE INTO runs VALUES(?,?,?,?)')->execute(['run','sim',json_encode($config),json_encode($state)]);
    };
    $args=['mode'=>'paper','account'=>'run','symbol'=>$symbol,'simulation'=>'sim'];
    $preview=static fn(string $qty,array $extra=[])=>ChartProfit::estimate($db,$dir,$extra+['quantity'=>$qty]+$args);
    $save();
    $r=$preview('1.5');
    profitCheck($r===['basis'=>'100','even'=>'101.02','minimum'=>'122.23'],'Weighted LIFO break-even and strict per-lot profitability include quote fee');
    profitCheck(!empty($preview('1.51')['unavailable']) && !empty($preview('3')['unavailable']),'Quantity must fit inventory and amount step');
    profitCheck(!empty($preview('1',['simulation'=>'other'])['unavailable']),'Profit preview bound to the simulation');
    $state['orders']['x']=['symbol'=>$symbol,'side'=>'sell','id'=>'x','status'=>'open','remaining'=>'1','allocations'=>[1=>'1']];
    $save();
    profitCheck($preview('1')['basis']==='80' && $preview('1',['order'=>'x'])['basis']==='110',
        'Separate hypothetical unreserved and selected remaining SELL allocations');
    profitCheck(!empty($preview('0.5',['order'=>'x'])['unavailable']),'Selected quantity must match outstanding order');
    $state['orders']=[];
    $config['markets'][$symbol]=['fee_asset'=>'base','minimum_profit'=>'0']+$rule;
    $save();
    profitCheck($preview('1')['minimum']==='111.11','Exact tick equality fails strict capacity for a base fee');
    $ledger=new Ledger($database);
    $account=$ledger->createAccount('kraken','Preview',null,['USD'=>'600']);
    $market=$ledger->registerMarket($account,$symbol,'ETH','USD');
    $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>'b','side'=>'BUY',
        'quantity'=>'1','price'=>'110','filled_quantity'=>'1']);
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));
    $live=['mode'=>'live','account'=>$account,'symbol'=>$symbol,'quantity'=>'1'];
    profitCheck(!empty(ChartProfit::estimate($db,$dir,$live)['unavailable']),'Live preview requires a fresh verified fee policy');
    $now=(int)(microtime(true)*1000);
    Performance::recordDepth($dir,['market'=>['account_id'=>$account,'symbol'=>$symbol,'exchange'=>'kraken'],
        'at'=>$now,'valid_until'=>$now+30000,'bids'=>[['111','10']],'rules'=>['highest_fee'=>'0.01']+$rule]);
    $before=$ledger->accountSnapshot($account);
    profitCheck((ChartProfit::estimate($db,$dir,$live)['minimum']??'')==='122.23','Live preview uses confirmed acquisition basis and current rules');
    profitCheck($before===$ledger->accountSnapshot($account),'Chart inspection never alters inventory or creates an order');
} finally {
    unset($ledger,$database,$db,$paper,$save,$preview);
    $tree=new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS);
    foreach (new RecursiveIteratorIterator($tree,RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        if ($file->isDir() && !$file->isLink()) { rmdir($file->getPathname()); } else { unlink($file->getPathname()); }
    }
    rmdir($dir);
}

<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M1\{Database,Ledger,Paths};
use Trademinator\Client\M2\CommercialState;
use Trademinator\Client\M4\{Store,Settings,WalletEvents,WalletSnapshot,WalletCommands,TwoOrderEngine,Decimal as D};
use Trademinator\Client\M6\{Registry,Operations,OrderHistory};
function verify(bool $ok,string $label):void {if(!$ok)throw new RuntimeException($label);echo 'PASS '.$label.PHP_EOL;}
function rejects(callable $fn,string $label):void {try{$fn();}catch(Throwable){verify(true,$label);return;}throw new RuntimeException($label);}
$dir=sys_get_temp_dir().'/paper-wallet-'.bin2hex(random_bytes(8));mkdir($dir,0700);
try {
    $spec=['tick_size'=>'0.01','amount_step'=>'0.0001','minimum_amount'=>'0.0001','minimum_cost'=>'0',
        'maker_fee'=>'0','taker_fee'=>'0','risk_factor'=>'0.30','period_ms'=>60000,'evaluation_ms'=>60000];
    $config=Settings::validate(['account'=>'paper-test','source_exchange'=>'kraken','execution_exchange'=>'kraken',
        'reporting_currency'=>'USD','balances'=>['USD'=>'1000','BTC'=>'0','ETH'=>'0'],
        'markets'=>['BTC/USD'=>$spec,'ETH/BTC'=>$spec],'policy'=>'main_only','submission_delay_ms'=>0]);
    $store=new Store($dir.'/paper');$store->create('one',$config);$store->create('other',$config);
    $sim=$store->run('one')['simulation_uuid'];$other=$store->run('other');
    $deposit=['type'=>'wallet_deposit','id'=>'deposit-btc','time_ms'=>1000,'deposited_at_ms'=>999,
        'currency'=>'BTC','amount'=>'1.000000000000000000000001','rates'=>[
            'BTC/USD'=>['price'=>'100','at_ms'=>999],'ETH/BTC'=>['price'=>'10','at_ms'=>999]]];
    $receipt=$store->wallet('one',$sim,'request1',$deposit);
    $state=$store->run('one')['state'];
    verify(D::cmp($state['balances']['BTC'],$deposit['amount'])===0,'Deposit retains exact 24-place quantity');
    verify(count($state['lots'])===1 && $state['lots'][0]['rates']['ETH/BTC']['price']==='10','One physical lot captures base and quote role rates');
    verify($state['lots'][0]['acquired_at_ms']===999,'Cost evidence retains the deposit timestamp');
    verify($store->wallet('one',$sim,'request1',$deposit)===$receipt && $store->run('one')['state']===$state,'Exact request retry never adds money twice');
    rejects(fn()=>$store->wallet('one',$sim,'request1',array_replace($deposit,['amount'=>'2'])),'Reusing a request for different money is rejected');
    rejects(fn()=>$store->wallet('one','wrong','request2',$deposit),'Stale simulation cannot receive a deposit');
    rejects(fn()=>$store->wallet('one',$sim,'request3',array_replace($deposit,['rates'=>[]])),'Missing deposit-time rate rolls back');
    verify($store->run('one')['state']===$state,'Rejected deposit preserves money and events');
    verify($store->replay('one','deposit-replay')['matched'],'Deposit replays from recorded rates without network');
    $engine=new TwoOrderEngine($config,$state);
    $engine->apply(['type'=>'book','symbol'=>'BTC/USD','time_ms'=>1100,'bids'=>[['110','10']],'asks'=>[['111','10']]]);
    $engine->apply(['type'=>'evaluate','symbol'=>'BTC/USD','time_ms'=>1100,'action'=>'sell','expires_at_ms'=>5000]);
    verify(count($engine->state['fills'])===1 && D::cmp($engine->state['fills'][0]['realized_profit'],'10')>=0,'Compatibility algorithm sells deposited base using its deposit-time basis');
    $copy=$state;$used=WalletEvents::debitQuote($copy,'BTC','0.25');
    verify(D::cmp($copy['lots'][0]['remaining'],'0.750000000000000000000001')===0 && $used[0]['rates']['ETH/BTC']['price']==='10','Spending a quote consumes the same physical lot and retains its equivalent buy rate');
    verify($store->run('other')===$other,'Other paper accounts are isolated');
    $reflection=new ReflectionClass(Trademinator\Client\M4\LiveFeed::class);
    $feed=$reflection->newInstanceWithoutConstructor();
    $reader=new class {
        public string $id='kraken';public array $markets=['ETH/BTC'=>['base'=>'ETH','quote'=>'BTC','spot'=>true,'active'=>true]];
        public array $currencies=['ZERO'=>['active'=>true]],$has=['fetchOHLCV'=>true],$timeframes=['1m'=>60];
        public bool $future=false;public array $calls=[];
        public function load_markets():array{return $this->markets;}
        public function fetch_ohlcv($symbol,$period,$since,$limit):array {
            $this->calls[]=[$symbol,$period,$since];
            return [[$since+($this->future?60000:0),'0.05','0.09','0.01','0.08','10']];
        }
    };
    $reflection->getProperty('rest')->setValue($feed,$reader);
    verify(in_array('ZERO',$feed->walletCurrencies(),true),'Available currencies include currencies with no wallet balance');
    $rate=$feed->depositRates('BTC',['ETH/BTC'=>$spec],1798711234567)['ETH/BTC'];
    verify(D::cmp($rate['price'],'20')===0 && $rate['at_ms']===1798711234567 && $rate['price_time_ms']===1798711200000
        && $rate['inverse']===true,'Quote currency basis inverts the historical candle at deposit time, not its later close');
    $reader->future=true;
    rejects(fn()=>$feed->depositRates('BTC',['ETH/BTC'=>$spec],1798711234567),'A future-only candle cannot supply deposit basis');
    unset($feed);
    $db=new Database($dir.'/client.sqlite');$ledger=new Ledger($db);
    $account=$ledger->createAccount('kraken','Exchange account',null,['USD'=>'1000','BTC'=>'2']);
    $market=$ledger->registerMarket($account,'BTC/USD','BTC','USD',null,['opening_lots'=>[
        ['id'=>'basis','quantity'=>'2','unit_cost'=>'90','acquired_at'=>'2020-01-01T00:00:00Z']]]);
    foreach ([['buy','BUY','1','100'],['sell','SELL','0.5','150']] as [$id,$side,$quantity,$price]) {
        $ledger->recordOrder(['account_id'=>$account,'market_id'=>$market,'exchange_order_id'=>$id,'side'=>$side,
            'quantity'=>$quantity,'filled_quantity'=>'0','price'=>$price,'status'=>'open','occurred_at'=>'2026-12-31T10:00:00Z']);
    }
    $ledger->reconcileAccount($account,$ledger->expectedBalances($account));
    $now=(int)floor(microtime(true)*1000);
    $wallet=['account_id'=>$account,'revision'=>$db->revision($account),'at_ms'=>$now,'balances'=>[
        'USD'=>['total'=>'1000','free'=>'900','used'=>'100'],'BTC'=>['total'=>'2','free'=>'1.5','used'=>'0.5']]];
    Paths::atomicJson(CommercialState::directory($dir).'/wallet-'.hash('sha256',$account).'.json',$wallet);
    verify(WalletSnapshot::read($dir,$config,$account,$now+1,$now)===null,'Reset waits for a snapshot newer than the request');
    $snapshot=WalletSnapshot::read($dir,$config,$account,$now-1,$now);
    verify(count($snapshot['orders'])===2 && D::cmp($snapshot['balances']['BTC'],'2')===0,'Reset copies current wallets and active buy/sell orders');
    $liveBefore=$ledger->accountSnapshot($account);
    $paper=new PDO('sqlite:'.$dir.'/paper/paper.sqlite');
    foreach (['one','other'] as $id) {
        $paper->prepare("INSERT INTO archived_state VALUES(?,'decisions',0,'0','test','J{}')")->execute([$id]);
        $paper->prepare("INSERT INTO paper_history_meta VALUES(?,'orders',0,'BTC/USD','old',1)")->execute([$id]);
    }
    $event=['id'=>'reset-one','type'=>'wallet_sync','time_ms'=>$now,'snapshot'=>$snapshot];
    $reset=$store->wallet('one',$sim,'reset-request',$event);
    verify($reset['simulation']!==$sim,'Reset creates a new simulation identity');
    $run=$store->run('one');$engine=new TwoOrderEngine($config,$run['state']);
    verify(D::cmp($engine->free('USD'),'900')===0 && D::cmp($engine->free('BTC'),'1.5')===0,'Reset preserves exchange free and reserved money exactly');
    verify(count(iterator_to_array($store->events('one')))===1 && $run['state']['fills']===[],'Old paper event and fill history is removed');
    verify((int)$paper->query("SELECT count(*) FROM archived_state WHERE run_id='one'")->fetchColumn()===0
        && (int)$paper->query("SELECT count(*) FROM paper_history_meta WHERE run_id='one'")->fetchColumn()===0,'Reset clears archived operations and history indexes');
    verify((int)$paper->query("SELECT count(*) FROM archived_state WHERE run_id='other'")->fetchColumn()===1,'Reset preserves other simulations and archives');
    verify($store->replay('one','reset-replay')['matched'],'Reset snapshot replays exactly without reading the exchange');
    rejects(fn()=>$store->wallet('one',$sim,'stale-deposit',$deposit),'Late browser requests cannot write into the replacement simulation');
    verify($store->wallet('one',$sim,'reset-request',$event)===$reset,'Retried reset is idempotent after its old simulation was replaced');
    verify($ledger->accountSnapshot($account)===$liveBefore,'Paper sync/reset leaves live ledger and orders untouched');
    $view=Operations::paper($run,'one',[]);
    verify(count($view['markets'][0]['orders'])===2,'Copied active orders appear in the WebUI read model');
    $engine->apply(['type'=>'book','time_ms'=>$now+1,'symbol'=>'BTC/USD','bids'=>[['155','10']],'asks'=>[['160','10']]]);
    verify(count($engine->state['fills'])===1 && $engine->state['fills'][0]['side']==='sell','Copied sell order executes against simulated market depth');
    $unknown=$snapshot;
    foreach($unknown['lots'] as &$lot){$lot['unit_cost']=null;$lot['rates']=[];}unset($lot);
    $unknownEngine=new TwoOrderEngine($config);
    $unknownEngine->apply(['id'=>'unknown-reset','type'=>'wallet_sync','time_ms'=>$now,'snapshot'=>$unknown]);
    $unknownEngine->apply(['type'=>'book','time_ms'=>$now+1,'symbol'=>'BTC/USD','bids'=>[['155','10']],'asks'=>[['160','10']]]);
    $report=Trademinator\Client\M4\Report::build(['state'=>$unknownEngine->state,'config'=>$config]);
    verify($report['valuation_coverage']['sales']===1 && $report['realized_net_profit']===null,'Copied unknown-cost sale does not fabricate aggregate profit');
    $feeConfig=$config;$feeConfig['markets']['BTC/USD']['fee_asset']='base';
    $feeConfig['markets']['BTC/USD']['taker_fee']='0.01';
    $feeEngine=new TwoOrderEngine($feeConfig);
    $feeEngine->apply(['id'=>'fee-reset','type'=>'wallet_sync','time_ms'=>$now,'snapshot'=>$snapshot]);
    $feeEngine->apply(['type'=>'book','time_ms'=>$now+1,'symbol'=>'BTC/USD','bids'=>[['155','10']],'asks'=>[['160','10']]]);
    verify(D::cmp($feeEngine->state['balances']['BTC'],'1.495')===0
        && D::cmp(array_reduce($feeEngine->state['lots'],fn($sum,$lot)=>($lot['currency']??'')==='BTC'?D::add($sum,$lot['remaining']):$sum,'0'),'1.495')===0,'Copied sell consumes its base fee from unreserved inventory');
    $broken=$snapshot;$broken['reserves']['USD']='2000';$beforeFailure=$store->run('one');
    rejects(fn()=>$store->wallet('one',$reset['simulation'],'broken-reset',['id'=>'broken','type'=>'wallet_sync','time_ms'=>$now+2,'snapshot'=>$broken]),'Inconsistent reset snapshot is rejected');
    verify($store->run('one')===$beforeFailure,'Failed reset preserves the complete original simulation');
    $flowAt=(int)(strtotime('2026-12-31T12:00:00Z')*1000);
    $store->wallet('one',$reset['simulation'],'usd-deposit',['id'=>'usd-deposit','type'=>'wallet_deposit','time_ms'=>max($now+3,$flowAt),
        'deposited_at_ms'=>$flowAt,'currency'=>'USD','amount'=>'25','rates'=>['BTC/USD'=>['price'=>'0.01','at_ms'=>$flowAt]]]);
    $report=Trademinator\Client\M6\Performance::report($db->pdo(),$dir,['mode'=>'paper','account'=>'one','simulation'=>$reset['simulation'],
        'from'=>'2026-12-31','to'=>'2026-12-31','timezone'=>'UTC'],false);
    verify(D::cmp($report['period']['summary']['contributions'],'25')===0 && D::cmp($report['period']['summary']['profit'],'0')===0,
        'Paper deposits are reported as external contributions, never trading profit');
    $args=['mode'=>'paper','account'=>'one','simulation'=>$sim,'request'=>str_repeat('a',32),'currency'=>'BTC','amount'=>'1','confirm'=>true];
    verify(Registry::validate('wallets.deposit',$args,'web')==='reauth','Deposits require administrator reauthentication');
    verify(Registry::validate('wallets.reset',array_diff_key($args,['currency'=>1,'amount'=>1])+['source'=>$account],'web')==='critical','Reset uses the confirmed critical-operation boundary');
    rejects(fn()=>WalletCommands::validate('wallets.deposit',array_replace($args,['mode'=>'live'])),'Live mode is rejected at the backend');
    rejects(fn()=>WalletCommands::validate('wallets.deposit',array_replace($args,['confirm'=>false])),'Unconfirmed mutation is rejected');
    rejects(fn()=>WalletCommands::validate('wallets.deposit',array_replace($args,['amount'=>'0'])),'Zero deposit is rejected');
    rejects(fn()=>WalletCommands::validate('wallets.deposit',array_replace($args,['amount'=>'1e3'])),'Exponent amount is rejected');
    mkdir($dir.'/worker');
    WalletCommands::enqueue($dir.'/worker','wallets.deposit',$args);
    verify(WalletCommands::enqueue($dir.'/worker','wallets.deposit',$args)['pending'],'Double click coalesces while queued');
    rejects(fn()=>WalletCommands::enqueue($dir.'/worker','wallets.deposit',array_replace($args,['request'=>str_repeat('b',32)])),'Concurrent wallet mutations are rejected');
    unlink($dir.'/worker/wallet-request.json');
    $clientConfig=new Trademinator\Client\M1\Config(['data_dir'=>$dir,'exchange'=>['accounts'=>[
        ['exchange'=>'kraken','api_key_env'=>'WALLET_UNUSED','secret_env'=>'WALLET_SECRET']]],
        'paper_trading'=>['enabled'=>false,'run_id'=>'one']+$config]);
    Trademinator\Client\M3\AccountSetup::resolve($db,$clientConfig->exchange,$dir);
    verify(array_column(WalletCommands::sources($clientConfig,'kraken'),'id')===[$account],'Automatic credential bindings resolve the connected reset source');
    $explicitConfig=new Trademinator\Client\M1\Config(['data_dir'=>$dir,'exchange'=>['accounts'=>[
        ['account_id'=>$account,'api_key_env'=>'WALLET_UNUSED','secret_env'=>'WALLET_SECRET','history_since_ms'=>0]]]]);
    verify(array_column(WalletCommands::sources($explicitConfig,'kraken'),'id')===[$account]
        && WalletCommands::sources($explicitConfig,'bitso')===[],'Explicit account IDs need no exchange field and cannot cross exchange scope');
    $workerFeed=new class {
        public function walletCurrencies():array{return ['USD'];}
        public function depositRates(string $currency,array $markets,int $at):array{return ['BTC/USD'=>['price'=>'0.01','at_ms'=>$at]];}
    };
    $queued=array_replace($args,['simulation'=>$reset['simulation'],'request'=>str_repeat('c',32),'currency'=>'USD','amount'=>'3']);
    $beforeDeposit=$store->run('one')['state']['balances']['USD'];
    WalletCommands::enqueue($dir.'/worker','wallets.deposit',$queued);
    WalletCommands::process($dir.'/worker',$clientConfig,$store,$workerFeed);
    $result=WalletCommands::enqueue($dir.'/worker','wallets.job',$queued);
    verify(!empty($result['complete']) && empty($result['error'])
        && D::cmp($store->run('one')['state']['balances']['USD'],D::add($beforeDeposit,'3'))===0,'Worker queue captures rates and commits the simulated deposit');
    $events=iterator_to_array($store->events('one'));$prepared=end($events);
    // Recover a committed request after a crash between commit and result publication.
    $at=(int)floor(microtime(true)*1000);
    Paths::atomicJson($dir.'/worker/wallet-request.json',['command'=>'wallets.deposit','args'=>$queued,'at_ms'=>$at,'expires_ms'=>$at+300000,'event'=>$prepared]);
    WalletCommands::process($dir.'/worker',$clientConfig,$store,$workerFeed);
    $recovered=WalletCommands::enqueue($dir.'/worker','wallets.job',$queued);
    verify(empty($recovered['error']) && D::cmp($store->run('one')['state']['balances']['USD'],D::add($beforeDeposit,'3'))===0,'Prepared request recovery cannot double-credit a committed deposit');
    echo "All paper wallet checks passed.\n";
} finally {
    unset($paper,$store,$db,$ledger,$database);
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach($it as $f){$f->isDir()?rmdir($f->getPathname()):unlink($f->getPathname());}rmdir($dir);
}

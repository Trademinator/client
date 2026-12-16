<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Database,Ledger};
use Trademinator\Client\M3\{FinancialPreparation,Settings};
use Trademinator\Client\M5\{Authorization,ExchangePort,FinancialQualification,Qualification,QualificationLedger};
use function React\Promise\resolve;

$checks=0;
function preparationCheck(bool $ok,string $message):void
{
    global $checks;
    if (!$ok) { throw new RuntimeException($message); }
    ++$checks;echo 'PASS '.$message.PHP_EOL;
}
final class PreparationVenue implements ExchangePort
{
    public array $wallet=[];
    public array $orders=[];
    public int $writes=0;
    public function rules(array $market):array { return ['buy_gtd'=>false,'highest_fee'=>'0.005','live_fee_policy_ready'=>true]; }
    public function openOrders(array $market):array { return array_column($this->orders,'id'); }
    public function order(array $market,string $id):array { return $this->orders[0]??throw new RuntimeException('Unexpected order read.'); }
    public function balances(array $market):array { return $this->wallet; }
    public function cancel(array $market,string $id):void { ++$this->writes;throw new RuntimeException('Unexpected cancel.'); }
    public function submit(array $market,array $order,?Closure $beforeWrite=null):array { ++$this->writes;throw new RuntimeException('Unexpected submit.'); }
}
final class PreparationPrices
{
    public string $id='cryptocom';
    public array $has=['fetchOHLCV'=>true],$timeframes=['1m'=>'1m'];
    public array $markets=['ETH/USD'=>['symbol'=>'ETH/USD','spot'=>true]];
    public int $reads=0;
    public bool $available=true;
    public ?Closure $onRead=null;
    public function load_markets():object { ++$this->reads;return resolve($this->markets); }
    public function fetch_ohlcv(string $symbol,string $period,int $since,int $limit):object
    {
        ++$this->reads;
        $this->onRead?->__invoke();
        return resolve($this->available?[[$since,'123.4567','123.4567','123.4567','123.4567','1']]:[]);
    }
}

$root=sys_get_temp_dir().'/tm-m5-preparation-report-'.bin2hex(random_bytes(8));
Backup::ensureDirectory($root);
$copy=$preparation=null;
try {
    $db=new Database($root.'/client.sqlite');$ledger=new Ledger($db);
    $account=$ledger->createAccount('cryptocom','Unused fixture');
    $marketId=$ledger->registerMarket($account,'ETH/USD','ETH','USD');
    $db->pdo()->prepare("UPDATE markets SET state='ACTIVE' WHERE id=?")->execute([$marketId]);
    $origin=(int)floor(microtime(true)*1000)-60000;
    $settings=Settings::validate(['accounts'=>[['account_id'=>$account,'exchange'=>'cryptocom','history_since_ms'=>$origin,
        'api_key_env'=>'M5213_FIXTURE_ONLY_KEY','secret_env'=>'M5213_FIXTURE_ONLY_SECRET']]]);
    $policy=$settings['accounts'][0];
    $market=['account_id'=>$account,'exchange'=>'cryptocom','symbol'=>'ETH/USD'];
    $source=$ledger->accountSnapshot($account,true);
    $venue=new PreparationVenue();$prices=new PreparationPrices();
    $operations=[];$seenContext=null;
    $snapshot=static function(string $id,array $context)use($venue,&$operations,&$seenContext):array {
        $seenContext=$context;$now=(int)floor(microtime(true)*1000);
        return ['complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,'orders'=>$venue->orders,'trades'=>[],
            'operations'=>$operations,'markets'=>[],'prices'=>[],'balances'=>$venue->wallet,
            'cryptocom_trade_ledger_verified'=>true,'cryptocom_funding_effects_verified'=>true,
            'cryptocom_funding_identity_verified'=>$operations===[],'cryptocom_ledger_entry_count'=>count($operations),
            'cryptocom_funding_verification'=>$operations===[]?'empty':'category_totals_only',
            'cryptocom_history_coverage'=>['complete'=>true,'requested_since_ms'=>$context['transfer_since_ms'],
                'captured_since_ms'=>$context['transfer_since_ms'],'captured_until_ms'=>$now+1]];
    };
    $run=static function(bool $shared=true)use(&$copy,&$preparation,$db,$root,$settings,$policy,$market,$venue,$prices,$snapshot):array {
        $copy=new QualificationLedger($db->path());
        $copy->copyArchives($root);
        $preparation=$shared?new FinancialPreparation($copy->database(),$settings,$copy->dataDirectory()):null;
        try {
            return (new FinancialQualification($copy,$venue,$snapshot,$preparation,$prices))->check($market,$policy);
        } finally {
            $preparation?->close();$preparation=null;$copy->close();$copy=null;
        }
    };
    $report=$run();
    preparationCheck($report['status']==='financial_preparation_passed' && $report['financial_preparation']==='passed',
        'unused Crypto.com account passes the shared preparation diagnostic');
    preparationCheck($report['m3_wallet_reconciled'] && $report['m3_inventory_balanced'] && $report['wallet_discrepancy_count']===0,
        'preparation pass includes final M3 wallet and inventory checks');
    preparationCheck($report['market_registered'] && $report['market_state']==='ACTIVE' && $report['market_acquisition_cost_known']
        && $report['pending_transfer_reviews']===0 && $report['pending_movement_reviews']===0,
        'empty account retains exact active market and review gates');
    preparationCheck($seenContext['since_ms']===$origin && $seenContext['transfer_since_ms']===$origin
        && $report['history_boundary_ms']===$origin,'declared empty origin remains fixed through shared preparation');
    preparationCheck($prices->reads===0,'empty preparation performs no historical valuation request');
    preparationCheck($report['production_financial_preparation']==='verified_in_isolated_copy'
        && $report['financial_preparation_scope']==='isolated_copy' && $report['source_ledger_modified']===false,
        'preparation report identifies the private-copy scope');
    preparationCheck($report['new_transfer_matching']==='completed' && $report['financial_handoff']==='shared_lease_and_generation_verified',
        'report distinguishes complete financial preparation from snapshot capture');
    preparationCheck(!$report['live_execution_qualified'] && $report['controlled_live']==='not_run'
        && $report['exchange_orders_submitted']===0 && $report['exchange_orders_cancelled']===0 && $venue->writes===0,
        'financial preparation never grants or probes exchange-write authorization');
    foreach ([new Authorization(),new Qualification()] as $gate) {
        try {
            $gate instanceof Authorization?$gate->requireWrite($market):$gate->requireQualified($market);
            throw new LogicException('Gate unexpectedly passed.');
        } catch (RuntimeException $error) {
            preparationCheck(true,'independent default execution gate remains closed');
        }
    }
    preparationCheck($source===$ledger->accountSnapshot($account,true),'successful empty preparation leaves source financial state unchanged');
    $legacy=$run(false);
    preparationCheck($legacy['status']==='read_only_evidence_passed' && $legacy['pricing_policy']==='existing_ledger_basis_only'
        && $legacy['production_financial_preparation']==='not_qualified','original read-only evidence report retains its scope');

    $operations=[['id'=>'private-deposit-identifier','kind'=>'deposit','currency'=>'ETH','amount'=>'17.123456789',
        'timestamp'=>$origin+1000,'fees'=>[]]];
    $venue->wallet=['ETH'=>['free'=>'17.123456789','used'=>'0','total'=>'17.123456789']];
    $funded=$run();
    preparationCheck($funded['status']==='financial_preparation_passed' && $prices->reads>0
        && $funded['market_acquisition_cost_known'],'funded fixture obtains historical basis through the shared M3 service');
    preparationCheck($funded['pricing_policy']==='shared_m3_historical_valuation' && $funded['transfer_evidence_count']===1,
        'funded report records the shared valuation path without publishing the deposit');
    preparationCheck(!str_contains(json_encode($funded),'17.123456789') && !str_contains(json_encode($funded),'123.4567')
        && !str_contains(json_encode($funded),'private-deposit-identifier'),'shared report withholds balances, acquisition prices and exchange identifiers');
    preparationCheck($source===$ledger->accountSnapshot($account,true),'new historical prices and replay remain confined to the copy');
    $prices->available=false;
    $unknown=$run();
    preparationCheck($unknown['status']==='needs_review' && $unknown['financial_preparation']==='needs_review'
        && $unknown['m3_wallet_reconciled'] && !$unknown['market_acquisition_cost_known']
        && $unknown['markets_with_unknown_cost']===1,'missing historical valuation cannot turn quantity reconciliation into financial readiness');
    preparationCheck($unknown['production_financial_preparation']==='not_qualified' && !$unknown['live_execution_qualified'],
        'unknown acquisition cost retains both financial and live-execution blocks');
    preparationCheck($source===$ledger->accountSnapshot($account,true) && $venue->writes===0,
        'blocked preparation changes neither source financial state nor exchange orders');
    $prices->available=true;
    $prices->onRead=static function()use($venue):void {
        $venue->wallet['ETH']=['free'=>'18','used'=>'0','total'=>'18'];
    };
    $driftRejected=false;
    try { $run(); } catch (RuntimeException $error) {
        $driftRejected=$error->getMessage()==='Exchange wallet or orders changed during financial preparation.';
    }
    preparationCheck($driftRejected,'wallet change during historical pricing rejects the final preparation pass');
    preparationCheck($source===$ledger->accountSnapshot($account,true) && $venue->writes===0,
        'late wallet drift leaves source financial evidence and exchange orders unchanged');
    $prices->onRead=null;
    $copy=new QualificationLedger($db->path());$copy->copyArchives($root);
    foreach ([new FinancialPreparation($db,$settings,$root),new FinancialPreparation($copy->database(),$settings,$root)] as $wrongScope) {
        $rejected=false;
        try { (new FinancialQualification($copy,$venue,$snapshot,$wrongScope,$prices))->check($market,$policy); }
        catch (RuntimeException $error) { $rejected=str_contains($error->getMessage(),'scope mismatch'); }
        preparationCheck($rejected,'private-copy qualification rejects a service bound to the source ledger or live archives');
        $wrongScope->close();
    }
    unset($wrongScope);
    preparationCheck($source===$ledger->accountSnapshot($account,true),'invalid service scope cannot write to the source financial state');
} finally {
    $preparation?->close();$copy?->close();
    unset($run,$db,$ledger);
    gc_collect_cycles();
    Backup::removeTree($root);
}
echo json_encode(['suite'=>'m5-financial-preparation','status'=>'passed','checks'=>$checks,'network_requests'=>0,
    'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;

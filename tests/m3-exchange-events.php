<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Config,Database,Ledger,Paths};
use Trademinator\Client\M3\{Accounting,KrakenMovements,MovementCommand,MovementDecisions,MovementProposals,Numbers,Reconciler,Transfers};
use Trademinator\Client\M5\{ExchangePort,FinancialQualification,QualificationLedger};

$checks=0;
function check(bool $ok,string $label):void {
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$label); }
    ++$checks;echo "PASS $label\n";
}
function refuses(Closure $f,string $label,string $reason):void {
    try { $f(); } catch (Throwable $e) {
        if (!str_contains($e->getMessage(),$reason)) { throw $e; }
        check(true,$label);return;
    }
    check(false,$label);
}

function rawBatch(string $account):array {
    $entries=$funding=[];
    $add=static function(string $currency,string $amount,int $time,string $type,string $direction,string $balance,
        string $subtype='',?int $scale=null)use(&$entries,&$funding):void {
        $n=count($entries);
        $id='synthetic-ref-'.$n;
        $entries[]=['id'=>'synthetic-ledger-'.$n,'referenceId'=>$id,'type'=>$type,'subtype'=>$subtype,
            'amount'=>$amount,'direction'=>$direction,'fee'=>'0','currency'=>$currency,
            'asset'=>['BTC'=>'XXBT','ETH'=>'XETH'][$currency]??$currency,
            'balance_after'=>$balance,'timestamp'=>$time*1000,'amount_scale'=>$scale];
        if ($type==='deposit') {
            $funding['deposit:'.$id]=['kind'=>'deposit','id'=>'deposit:'.$id,'currency'=>$currency,
                'amount'=>$amount,'timestamp'=>$time*1000,'fees'=>[],'txid'=>null,'address'=>null,'network'=>null,'tag'=>null];
        }
    };
    $add('BTC','1.2345',1480000000,'deposit','in','1.2345');
    $add('BCH','1.2345',1501594500,'transfer','in','1.2345');
    $add('BSV','1.2345',1542584500,'transfer','in','1.2345');
    $add('BSV','1.2345',1575763200,'transfer','out','0');
    $add('BTC','0.012345',1575763210,'transfer','in','1.246845');
    $add('ETH','0.123456789',1600000000,'deposit','in','0.123456789');
    $add('ETHW','0.12345678',1663372900,'transfer','in','0.12345678','spotfromfutures',8);
    $add('ETHW','0.12345678',1772668800,'transfer','out','0');
    $add('USDC','3.14',1773014400,'transfer','in','3.14');
    $add('USDC','0.02',1773100800,'staking','in','3.16');
    $balances=[];
    foreach (['BTC'=>'1.246845','BCH'=>'1.2345','ETH'=>'0.123456789','USDC'=>'3.16'] as $currency=>$total) {
        $balances[$currency]=['total'=>$total,'free'=>$total,'used'=>'0'];
    }
    $audit=KrakenMovements::audit(array_reverse($entries),$funding,$balances,0);
    $now=(int)floor(microtime(true)*1000);
    return $audit['report']+[
        'complete'=>true,'started_at_ms'=>$now,'at_ms'=>$now,'since_ms'=>0,'balances'=>$balances,
        'orders'=>[],'trades'=>[],'markets'=>[],'operations'=>array_values($funding+$audit['credits']),'prices'=>[],
        'movement_scope'=>['account'=>$account,'exchange'=>'kraken','since_ms'=>0],
        'unclassified_movements'=>$audit['reviews'],'kraken_ledger_review_count'=>count($audit['reviews']),
        'kraken_ledger_reviews'=>array_map(KrakenMovements::project(...),$audit['reviews']),
        'kraken_ledger_entry_count'=>$audit['entry_count'],'kraken_income_credit_count'=>count($audit['credits']),
        'kraken_trade_ledger_verified'=>true,'kraken_funding_ledger_verified'=>$audit['funding_verified'],
        'kraken_transfer_history_verified'=>false,'kraken_fork_fingerprints'=>$audit['fork_fingerprints'],
    ];
}

final class NoTrading implements ExchangePort {
    public function __construct(private array $wallet) {}
    public function rules(array $market):array { return ['buy_gtd'=>false,'highest_fee'=>'0.008','live_fee_policy_ready'=>false]; }
    public function openOrders(array $market):array { return []; }
    public function balances(array $market):array { return $this->wallet; }
    public function order(array $market,string $exchangeId):array { throw new LogicException('Unexpected order lookup'); }
    public function submit(array $market,array $order,?Closure $beforeWrite=null):array { throw new LogicException('Unexpected order'); }
    public function cancel(array $market,string $exchangeId):void { throw new LogicException('Unexpected cancellation'); }
}
function qualify(Database $db,string $id,array $policy):array {
    $copy=new QualificationLedger($db->path());
    try {
        $venue=new NoTrading(rawBatch($id)['balances']);
        $probe=new FinancialQualification($copy,$venue,static fn($account,$context)=>rawBatch($account));
        return $probe->check(['account_id'=>$id,'exchange'=>'kraken','symbol'=>'BTC/USD'],$policy);
    } finally { unset($probe);$copy->close(); }
}

$root=sys_get_temp_dir().'/tm-event-test-'.bin2hex(random_bytes(12));
try {
    $db=new Database($root.'/client.sqlite');
    $ledger=new Ledger($db);
    $id=$ledger->createAccount('kraken','fixture');
    $config=new Config(['data_dir'=>$root,'exchange'=>['accounts'=>[
        ['exchange'=>'kraken','account_id'=>$id,'history_since_ms'=>0,'api_key_env'=>'UNUSED','secret_env'=>'UNUSED']]]]);
    $policy=$config->exchange['accounts'][0];
    $options=['exchange'=>'kraken','account'=>$id];
    $cli=static fn($cmd,$args=[],$capture=null)=>MovementCommand::run($config,'movement-'.$cmd,
        $args+$options,$capture??static fn($account,$ctx)=>rawBatch($account));
    $before=$ledger->accountSnapshot($id,true);
    $public=$cli('review');
    $private=$cli('review',['details'=>'yes']);
    $props=array_column($private['proposals'],null,'kind');
    check($public['unresolved_postings']===5 && count($props)===3 && isset($props['conversion'],$props['liquidation'],$props['hard_fork']),
        'three proposed events cover five Kraken postings');
    check($props['hard_fork']['facts']['ledger_subtype']==='spotfromfutures'
        && $props['hard_fork']['facts']['matches_truncation_at_posted_scale']
        && $props['conversion']['facts']['gap_seconds']===10 && $props['liquidation']['facts']['gap_seconds']===345600,
        'operator sees the conflicting origin, truncation and independent pair timing');
    $confirmation=$props['conversion']['confirm_token'];
    $rejection=$props['conversion']['reject_token'];
    check($props['conversion']['postings'][0]['amount']==='1.2345' && $confirmation!==$rejection,
        'private review shows amounts and independent action tokens');
    $report=qualify($db,$id,$policy);
    check($report['movement_proposal_count']===3 && $report['kraken_ledger_review_count']===5
        && !$report['isolated_replay'] && !$report['live_execution_qualified'],'M5 review shows proposals before any replay');
    unset($report['account_id']);
    check(!preg_match('/synthetic-|0\.012345|1\.2345|0\.12345678|confirm_token|reject_token|reference_hash|operator note/',
        Numbers::json([$public,$report])) && $before===$ledger->accountSnapshot($id,true),'shared reports are redacted and the live ledger is unchanged');
    $reason=['reason'=>'operator note'];
    refuses(fn()=>$cli('confirm',['approve'=>'yes']+$reason),'blanket confirmation refused','matching private action token');
    refuses(fn()=>$cli('confirm',['approve'=>$confirmation]),'reason required','matching private action token');
    refuses(fn()=>$cli('reject',['approve'=>$confirmation]+$reason),'token bound to action','stale');
    $lock=(new Paths($config))->acquireLock();
    try { refuses(fn()=>$cli('confirm',['approve'=>$confirmation]+$reason),'exclusive client lock protects decisions','Another M1'); }
    finally { flock($lock,LOCK_UN);fclose($lock); }
    $raw=rawBatch($id);
    $changed=$raw;$changed['unclassified_movements'][0]['amount']='1.2346';
    refuses(fn()=>$cli('confirm',['approve'=>$confirmation]+$reason,fn()=>$changed),'changed legs invalidate displayed token','stale');
    $other=(new Ledger($db))->createAccount('kraken','other');
    refuses(fn()=>(new MovementDecisions($db))->decide($other,rawBatch($other),'confirm',$confirmation,'wrong account'),
        'token bound to local account','stale');
    check($before===$ledger->accountSnapshot($id,true),'invalid decisions never change source state');
    $bad=$raw;$bad['complete']=false;
    check(!MovementProposals::discover($id,'kraken',$bad),'partial history supplies no proposal');
    $bad=$raw;$bad['movement_scope']['since_ms']=1;
    check(!MovementProposals::discover($id,'kraken',$bad),'nonzero history boundary supplies no proposal');
    $bad=$raw;$bad['kraken_posting_discrepancy_count']=1;
    check(!MovementProposals::discover($id,'kraken',$bad),'wallet mismatch supplies no proposal');
    $bad=$raw;$bad['unclassified_movements'][0]['fee_present']=true;
    check(count(MovementProposals::discover($id,'kraken',$bad))===2,'separate fees prevent a second fee inference');
    $bad=$raw;$bad['unclassified_movements'][0]['balance_cleared']=false;
    check(count(MovementProposals::discover($id,'kraken',$bad))===2,'partial disposal is not proposed as a complete delisting');
    $bad=$raw;$bad['kraken_fork_checks']['ETHW']['matches_truncation_at_posted_scale']=false;
    check(count(MovementProposals::discover($id,'kraken',$bad))===2,'unexplained futures transfers do not become distributions');
    $bad=$raw;$bad['unclassified_movements'][]=array_replace($raw['unclassified_movements'][1],['source_ref'=>hash('sha256','extra')]);
    check(count(MovementProposals::discover($id,'kraken',array_replace($bad,['kraken_ledger_review_count'=>6])))===2,
        'ambiguous conversion window is excluded');
    $answer=$cli('reject',['approve'=>$rejection]+$reason);
    check($answer['unresolved_postings']===5 && $answer['decision']['status']==='rejected',
        'rejection persists both legs and keeps them unresolved');
    $again=array_column($cli('review',['details'=>'yes'])['proposals'],null,'kind');
    check($again['conversion']['status']==='rejected' && !isset($again['conversion']['reject_token'])
        && $again['conversion']['confirm_token']!==$confirmation,'reconsideration requires a fresh token');
    refuses(fn()=>$cli('confirm',['approve'=>$confirmation]+$reason),'pre-rejection token stays invalid','stale');
    $decision=$cli('confirm',['approve'=>$again['conversion']['confirm_token']]+$reason);
    check($decision['unresolved_postings']===3 && $decision['financial_replay']==='not_run_unresolved_movements'
        && $decision['source_financial_operations_written']===0,'confirmation covers both conversion legs atomically');
    refuses(fn()=>$cli('confirm',['approve'=>$again['conversion']['confirm_token']]+$reason),'old confirmation cannot be repeated','stale');
    $history=$cli('history',[],static fn()=>throw new LogicException('History made a request'));
    check(array_column($history['history'][0]['audit'],'status')===['rejected','confirmed']
        && !str_contains(Numbers::json($history),'operator note'),'rejection and subsequent confirmation preserved without private reasoning');
    check($cli('history',['details'=>'yes'])['history'][0]['audit'][0]['reason']==='operator note','private history retains the audit reason');
    $report=qualify($db,$id,$policy);
    check($report['kraken_ledger_review_count']===3 && !$report['isolated_replay'] && $report['operator_confirmed_postings']===2,
        'partial approvals do not trigger a partial replay');
    $decisions=new MovementDecisions($db);
    refuses(fn()=>$decisions->prepare($id,$changed),'subsequent evidence drift stops replay','conflicts');
    $missing=$raw;array_shift($missing['unclassified_movements']);
    refuses(fn()=>$decisions->prepare($id,$missing),'missing paired leg stops replay','conflicts');
    $decision=$cli('confirm',['approve'=>$props['hard_fork']['confirm_token']]+$reason);
    check($decision['unresolved_postings']===2 && !$ledger->accountSnapshot($id)['operations'],'confirmed fork cannot leak into unresolved wallet');
    $bad=$raw;$bad['balances']['BTC']['total']='100';
    $final=['approve'=>$props['liquidation']['confirm_token']]+$reason;
    refuses(fn()=>$cli('confirm',$final,fn()=>$bad),'failed private replay cannot persist the final decision','Isolated replay failed');
    check(count($cli('history')['history'])===2,'no partial audit after failed replay');
    $done=$cli('confirm',$final);
    check($done['unresolved_postings']===0 && $done['financial_replay']==='isolated_reconciled'
        && !$ledger->accountSnapshot($id)['operations'],'last confirmation validates inventory and Comptability only in the copy');
    $report=qualify($db,$id,$policy);
    check($report['isolated_replay'] && $report['m3_inventory_balanced'] && $report['m3_wallet_reconciled']
        && !$report['live_execution_qualified'] && !$report['transfer_history_verified'] && $report['transfer_evidence_count']===2
        && $report['pending_movement_reviews']===0,'M5 reproduces accepted events and retains independent authorization gates');
    $recon=new Reconciler($db);
    $recon->validateInventory($id,$raw,$policy);
    check($recon->apply($id,$raw,$policy)['reconciled'] && $ledger->accountState($id)['inventory_balanced'],
        'normal M3 sync consumes all five reviewed postings and reconciles the wallet');
    $sql=new Accounting($db);
    $ops=$sql->rows('SELECT * FROM operations WHERE account_id=?',[$id]);
    $resolved=[];
    foreach ($ops as $row) {
        $event=Numbers::decode($row['metadata_json'])['m3']['evidence']['exchange_event']??null;
        if ($event!==null) { $resolved[$row['currency'].':'.$event['direction']]=$row; }
    }
    check(count($resolved)===5 && count($ops)===10 && !$ledger->accountSnapshot($id)['orders']
        && $resolved['BTC:in']['amount']==='0.012345' && $resolved['BTC:in']['fee_amount']==='0'
        && $resolved['BTC:in']['price_basis']===null,'actual proceeds retained, no fake trade or duplicate fee, unknown cost stays unknown');
    $beforeRev=$db->revision($id);
    check($recon->apply($id,$raw,$policy)['reconciled'] && $beforeRev===$db->revision($id),'confirmed replay is idempotent');
    $priced=$raw;
    $btcId=$resolved['BTC:in']['exchange_operation_id'];
    $ethwId=$resolved['ETHW:in']['exchange_operation_id'];
    $priced['movement_rates'][$btcId]=['asset'=>'BSV','source'=>'ccxt:kraken','quote'=>'USD','price'=>'8','estimated'=>true,'at_ms'=>1575763200000];
    $priced['prices'][$ethwId]=['source'=>'ccxt:kraken','quote'=>'USD','price'=>'19','estimated'=>true,'at_ms'=>1663372900000];
    $wrong=$priced;$wrong['movement_rates'][$btcId]['at_ms']++;
    refuses(fn()=>$recon->apply($id,$wrong,$policy),'wrong-date debit valuation rejected','Invalid historical');
    $recon->apply($id,$priced,$policy);
    $stored=array_column($sql->rows('SELECT * FROM operations WHERE account_id=?',[$id]),null,'exchange_operation_id');
    check($stored[$btcId]['price_basis']==='800' && $stored[$ethwId]['price_basis']==='19',
        'conversion uses historical debit value over actual proceeds, fork uses receipt time');
    $forged=$decisions->prepare($id,$raw);array_pop($forged['operations']);
    refuses(fn()=>$recon->apply($id,$forged,$policy),'one-sided financial import is rejected','conflicts');
    $external=$ledger->createAccount('bitso','source',null,['BTC'=>'1']);
    $externalMarket=$sql->market($external,'BTC/USD');
    $withdrawal=$ledger->recordOperation(['account_id'=>$external,'market_id'=>$externalMarket['id'],'kind'=>'withdrawal',
        'amount'=>'0.012345','currency'=>'BTC','exchange_operation_id'=>'source','occurred_at'=>'2019-12-08T00:00:00Z',
        'metadata'=>['m3'=>['origin'=>'exchange']]]);
    refuses(fn()=>(new Transfers($db,$config->exchange))->link($withdrawal,$resolved['BTC:in']['id'],true),
        'reviewed conversion cannot be relinked as an external transfer','Exchange events cannot');
    $archive=$ledger->accountSnapshot($id,true);
    $restored=new Database(':memory:');(new Ledger($restored))->restoreAccountSnapshot($archive);
    check((new MovementDecisions($restored))->history($id,true)===$decisions->history($id,true),
        'archived decisions restore with their local audit history');
    $tampered=$archive;$tampered['movement_reviews']=array_values(array_filter($tampered['movement_reviews'],static fn($row)=>$row['currency']!=='BSV'));
    $restored=new Database(':memory:');
    refuses(fn()=>(new Ledger($restored))->restoreAccountSnapshot($tampered),'missing half of the decision blocks a restored pair','conflicts');
    check(!$restored->pdo()->query('SELECT id FROM exchange_accounts')->fetchColumn(),'incomplete decision restores roll back the entire account');
} finally {
    unset($db,$ledger,$recon,$decisions,$sql);
    if (is_dir($root)) { Backup::removeTree($root); }
}
echo json_encode(['suite'=>'m3-exchange-events','status'=>'passed','checks'=>$checks,
    'network_requests'=>0,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0],JSON_THROW_ON_ERROR).PHP_EOL;

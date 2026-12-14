<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use React\EventLoop\Loop;
use Trademinator\Client\M1\Config;
use Trademinator\Client\M3\{AccountSetup,CredentialError,InventoryEvidenceError,LightningHashError,SyncDiagnostics,UnclassifiedMovementError,WithdrawalEvidenceError};
use Trademinator\Client\M4\Server;
use Trademinator\Client\M5\{Authorization,CcxtExchange,CcxtSnapshot,ExchangeInformationUnavailable,FinancialQualification,Qualification,QualificationLedger};

$options=getopt('', ['config:','data-dir:','exchange:','symbol:','account:','help']);
if (isset($options['help']) || !is_string($options['config']??null)
    || !is_string($options['exchange']??null) || !is_string($options['symbol']??null)) {
    fwrite(isset($options['help'])?STDOUT:STDERR,
        "Usage: php tools/m5-qualify-read-only.php --config=FILE --exchange=ID --symbol=BASE/QUOTE [--account=ID] [--data-dir=DIR]\n"
        ."Uses existing local credentials and a disposable ledger copy; no writes to the exchange or live ledger.\n"
        ."Reuses stored acquisition basis; new valuation and transfer matching are not performed.\n");
    exit(isset($options['help'])?0:2);
}
$exchange=$options['exchange'];$symbol=$options['symbol'];
if (!in_array($exchange,['bitso','kraken','ndax','binance','cryptocom'],true)
    || !preg_match('/^[A-Z0-9._-]{1,32}\/[A-Z0-9._-]{1,32}$/D',$symbol)) {
    fwrite(STDERR,"Unsupported exchange or invalid spot symbol.\n");exit(2);
}
$copy=$snapshot=$timer=null;$stage='configuration';$exit=1;
$report=['tool'=>'m5-qualify-read-only','exchange'=>$exchange,'symbol'=>$symbol,
    'read_only'=>true,'source_ledger_modified'=>false,'live_execution_qualified'=>false,'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0];
try {
    $config=Config::load($options['config'],$options['data-dir']??null);
    $stage='ledger_copy';fwrite(STDERR,"Creating private, consistent ledger copy...\n");
    $copy=new QualificationLedger($config->dataDir.'/client.sqlite');
    $db=$copy->database();
    $rows=$db->pdo()->query('SELECT id,exchange FROM exchange_accounts')->fetchAll();
    $existing=array_column($rows,'exchange','id');
    $settings=$config->exchange;
    // Resolve using the same binding rules as M3, but only on the disposable copy.
    $settings['accounts']=array_values(array_filter($settings['accounts'],static fn($a)=>
        ($a['exchange']??$existing[$a['account_id']??'']??null)===$exchange));
    if ($settings['accounts']===[]) { throw new RuntimeException('No configured account for selected exchange.'); }
    $binding=$config->dataDir.'/exchange-account-bindings.json';
    $scratch=dirname($db->path());
    if (is_file($binding)) {
        if (is_link($binding) || !copy($binding,$scratch.'/exchange-account-bindings.json')) {
            throw new RuntimeException('Unable to copy existing account bindings.');
        }
        if (PHP_OS_FAMILY!=='Windows') { chmod($scratch.'/exchange-account-bindings.json',0600); }
    }
    $settings=AccountSetup::resolve($db,$settings,$scratch);
    $accounts=array_values(array_filter($settings['accounts'],static fn($a)=>
        !isset($options['account']) || $a['account_id']===$options['account']));
    if (count($accounts)!==1 || ($existing[$accounts[0]['account_id']]??null)!==$exchange) {
        throw new RuntimeException('Qualification requires one existing configured account; use --account if ambiguous.');
    }
    $account=$accounts[0];$account['exchange']=$exchange;
    $market=['account_id'=>$account['account_id'],'exchange'=>$exchange,'symbol'=>$symbol];
    $stage='credentials';
    $adapter=CcxtExchange::create($account,$settings['timeout_ms'],new Authorization(),new Qualification(),new Server($config),static fn()=>null);
    $snapshot=CcxtSnapshot::create($exchange,$settings,$account);
    $report['snapshot_reader']=$snapshot->readerClass();
    $timer=Loop::addPeriodicTimer(15,static function()use($snapshot,&$stage):void {
        if ($stage==='account_history') {
            fwrite(STDERR,json_encode(['stage'=>$stage]+$snapshot->progress(),JSON_UNESCAPED_SLASHES).PHP_EOL);
        }
    });
    $probe=new FinancialQualification($copy,$adapter,Closure::fromCallable($snapshot));
    $result=$probe->check($market,$account,static function(string $next)use(&$stage):void {
        $stage=$next;fwrite(STDERR,"Stage: ".$stage.PHP_EOL);
    });
    // Never expose account IDs or actual financial amounts.
    unset($result['account_id']);
    $report=array_replace($report,$result);
    $exit=$report['status']==='read_only_evidence_passed'?0:1;
} catch (Throwable $e) {
    $report['status']='needs_review';$report['stage']=$stage;
    if ($stage==='account_history' && $snapshot!==null) {
        $request=$snapshot->failureContext($e);
        if ($request!==[]) { $report['failed_request']=$request; }
    }
    if (in_array($stage,['m3_inventory_validation','m3_ledger_replay'],true)) {
        $report['read_only_snapshot_verified']=true;
    }
    if ($e instanceof ExchangeInformationUnavailable) {
        $report['error']=array_intersect_key($e->context,array_flip(['reason','ccxt_reason','server_reason','missing_minimums','market_rules','retry_after_seconds']));
    } elseif ($e instanceof CredentialError) {
        $report['error']=array_intersect_key($e->diagnostic,array_flip(['reason','credential_field','detail']));
    } else {
        $safe=SyncDiagnostics::describe($e,$exchange);
        $report['error']=['error_class'=>get_class($e)]+array_intersect_key($safe,array_flip(['reason','exchange_code','detail','source_file','source_line']));
        // Specialized diagnostics can contain exact private amounts. Retain
        // their safe reason/reference fields, not the human-readable amounts.
        if ($e instanceof InventoryEvidenceError || $e instanceof WithdrawalEvidenceError
            || $e instanceof LightningHashError || $e instanceof UnclassifiedMovementError) {
            unset($report['error']['detail']);
            $report['error']+=array_intersect_key($safe,array_flip([
                'outflow_ref','outflow_at','outflow_kind','outflow_currency','symbol',
                'withdrawal_ref','withdrawal_created_at','withdrawal_currency','movement_ref',
            ]));
        }
    }
} finally {
    if ($timer!==null) { Loop::cancelTimer($timer); }
    $snapshot?->close();
    unset($probe,$db);
    $copy?->close();
}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit($exit);

<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use React\EventLoop\Loop;
use Trademinator\Client\M1\{Config,Paths};
use Trademinator\Client\M3\{CoinGeckoMappings,CredentialError,FinancialPreparation,HistoryCoverageError,InventoryEvidenceError,LightningHashError,SyncDiagnostics,UnclassifiedMovementError,WithdrawalEvidenceError};
use Trademinator\Client\M4\Server;
use Trademinator\Client\M5\{Authorization,CcxtExchange,CcxtSnapshot,ExchangeInformationUnavailable,FinancialQualification,Qualification,QualificationLedger,QualificationStore};

$options=getopt('', ['config:','data-dir:','exchange:','symbol:','account:','record-qualification:','help']);
if (isset($options['help']) || !is_string($options['config']??null)
    || !is_string($options['exchange']??null) || !is_string($options['symbol']??null)) {
    fwrite(isset($options['help'])?STDOUT:STDERR,
        "Usage: php tools/m5-prepare-read-only.php --config=FILE --exchange=ID --symbol=BASE/QUOTE [--account=ID] [--data-dir=DIR] [--record-qualification=yes]\n"
        ."Runs shared M3 historical pricing, financial replay and managed transfer matching on a private ledger copy.\n"
        ."Reads exchange history and public historical prices. No exchange orders or live ledger/configuration changes. Optional recording requires the daemon stopped.\n");
    exit(isset($options['help'])?0:2);
}
$exchange=$options['exchange'];$symbol=$options['symbol'];
if (!in_array($exchange,['bitso','kraken','ndax','binance','cryptocom'],true)
    || !preg_match('/^[A-Z0-9._-]{1,32}\/[A-Z0-9._-]{1,32}$/D',$symbol)) {
    fwrite(STDERR,"Unsupported exchange or invalid spot symbol.\n");exit(2);
}
$copy=$snapshot=$preparation=$mappings=$progressTimer=$mappingTimer=$qualificationStore=$qualificationLock=null;
$recordQualification=$options['record-qualification']??null;
if ($recordQualification!==null&&$recordQualification!=='yes') { fwrite(STDERR,"Use --record-qualification=yes or omit the option.\n");exit(2); }
$stage='configuration';$exit=1;
$report=['tool'=>'m5-prepare-read-only','exchange'=>$exchange,'symbol'=>$symbol,
    'read_only'=>true,'source_ledger_modified'=>false,'configuration_changed'=>false,
    'source_financial_operations_written'=>0,'live_execution_qualified'=>false,'controlled_live'=>'not_run',
    'financial_preparation'=>'not_run','financial_preparation_scope'=>'isolated_copy',
    'production_financial_preparation'=>'not_qualified','exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0];
try {
    $config=Config::load($options['config'],$options['data-dir']??null);
    if ($recordQualification==='yes') {
        if ($config->liveExecution['enabled']) { throw new RuntimeException('Disable production live authorization before recording qualification.'); }
        $qualificationLock=(new Paths($config))->acquireLock();
        $qualificationStore=new QualificationStore($config->dataDir);
        if ($qualificationStore->offline()===null) { throw new RuntimeException('Capture offline qualification first.'); }
    }
    $stage='ledger_copy';fwrite(STDERR,"Creating private, consistent ledger copy...\n");
    $copy=new QualificationLedger($config->dataDir.'/client.sqlite');
    [$settings,$account]=$copy->resolveAccount($config,$exchange,$options['account']??null,true);
    $stage='archive_copy';$copy->copyArchives($config->dataDir);
    $report['managed_account_count']=count($settings['accounts']);
    $market=['account_id'=>$account['account_id'],'exchange'=>$exchange,'symbol'=>$symbol];
    $qualificationBinding=$qualificationStore?->binding($market,$settings);
    $stage='credentials';
    $adapter=CcxtExchange::create($account,$settings['timeout_ms'],new Authorization(),new Qualification(),new Server($config),static fn()=>null);
    $snapshot=CcxtSnapshot::create($exchange,$settings,$account);
    $report['snapshot_reader']=$snapshot->readerClass();
    $mappings=new CoinGeckoMappings($config->serverSettings());
    $preparation=new FinancialPreparation($copy->database(),$settings,$copy->dataDirectory(),$mappings);
    $mappingTimer=Loop::addPeriodicTimer(0.1,static function()use($mappings,&$stage):void {
        if ($stage==='m3_deposit_pricing') { $mappings->tick(); }
    });
    $progressTimer=Loop::addPeriodicTimer(15,static function()use($snapshot,$preparation,$account,&$stage):void {
        $progress=$stage==='account_history'?$snapshot->progress():$preparation->progress($account['account_id']);
        // No account/order identifiers, balances, cost basis, tokens or raw responses.
        $safe=array_intersect_key($progress,array_flip(['requests_started','requests_finished','operation','phase',
            'page','limit','window','since_ms','until_ms','elapsed_ms','in_flight']));
        $safe+=array_intersect_key($progress['request']??[],array_flip(['operation','timeframe','since_ms','elapsed_ms','in_flight']));
        fwrite(STDERR,json_encode(['stage'=>$stage]+$safe,JSON_UNESCAPED_SLASHES).PHP_EOL);
    });
    $probe=new FinancialQualification($copy,$adapter,Closure::fromCallable($snapshot),$preparation,$snapshot->publicClient());
    $result=$probe->check($market,$account,static function(string $next)use(&$stage):void {
        $stage=$next;fwrite(STDERR,"Stage: ".$stage.PHP_EOL);
    });
    unset($result['account_id']);
    $report=array_replace($report,$result);
    $exit=$report['status']==='financial_preparation_passed'?0:1;
} catch (Throwable $error) {
    $report['status']='needs_review';$report['stage']=$stage;$report['financial_preparation']='needs_review';
    if ($stage==='account_history' && $snapshot!==null) {
        $request=$snapshot->failureContext($error);
        if ($request!==[]) { $report['failed_request']=$request; }
    }
    if (str_starts_with($stage,'m3_')) { $report['read_only_snapshot_verified']=true; }
    if ($error instanceof ExchangeInformationUnavailable) {
        $report['error']=array_intersect_key($error->context,array_flip(['reason','ccxt_reason','server_reason','missing_minimums','market_rules','retry_after_seconds']));
    } elseif ($error instanceof CredentialError) {
        $report['error']=array_intersect_key($error->diagnostic,array_flip(['reason','credential_field','detail']));
    } else {
        $safe=SyncDiagnostics::describe($error,$exchange);
        $report['error']=['error_class'=>get_class($error)]+array_intersect_key($safe,array_flip(['reason','exchange_code','detail','source_file','source_line']));
        if ($error instanceof HistoryCoverageError) {
            $report['history_coverage']=array_intersect_key($safe,array_flip([
                'history_coverage_complete','requested_since_ms','earliest_supported_since_ms','capture_until_ms','retention_policy',
            ]));
        }
        if ($error instanceof InventoryEvidenceError || $error instanceof WithdrawalEvidenceError
            || $error instanceof LightningHashError || $error instanceof UnclassifiedMovementError) {
            unset($report['error']['detail']);
            $report['error']+=array_intersect_key($safe,array_flip([
                'outflow_ref','outflow_at','outflow_kind','outflow_currency','symbol',
                'withdrawal_ref','withdrawal_created_at','withdrawal_currency','movement_ref',
            ]));
        }
    }
} finally {
    if ($progressTimer!==null) { Loop::cancelTimer($progressTimer); }
    if ($mappingTimer!==null) { Loop::cancelTimer($mappingTimer); }
    $progressTimer=$mappingTimer=null;
    $cleanupFailed=false;
    foreach ([$preparation,$mappings,$snapshot] as $resource) {
        try { $resource?->close(); } catch (Throwable) { $cleanupFailed=true; }
    }
    unset($resource);
    unset($probe,$adapter,$preparation,$mappings,$snapshot);
    try { $copy?->close(); } catch (Throwable) { $cleanupFailed=true; }
    if ($cleanupFailed) {
        $report['status']='needs_review';$report['cleanup']='incomplete';$exit=1;
        $report['error']??=['reason'=>'preparation_cleanup_failed',
            'detail'=>'Private preparation resources could not all be closed or removed.'];
    }
}
if ($qualificationStore!==null) {
    $report['qualification_recorded']=false;
    if ($exit===0) {
        try {
            $qualificationStore->assertBuildCurrent();
            if ($config->sourceSha256!==hash_file('sha256',$config->sourceFile)
                || $qualificationBinding!==$qualificationStore->binding($market,$settings)) {
                throw new RuntimeException('Qualification input changed during preparation.');
            }
            $qualificationStore->captureReadOnly($market,$settings,$report);
            $report['qualification_recorded']=true;
            $report['qualification_review_required']=true;
        } catch (Throwable) {
            $report['qualification_recording_status']='failed';
            $exit=1;
        }
    }
}
if (is_resource($qualificationLock)) { flock($qualificationLock,LOCK_UN);fclose($qualificationLock); }
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit($exit);

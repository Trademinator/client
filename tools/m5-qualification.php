<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/m1/bootstrap.php';

use React\EventLoop\Loop;
use Trademinator\Client\M1\{Config,Database,Paths};
use Trademinator\Client\M3\CoinGeckoMappings;
use Trademinator\Client\M4\{Decimal as D,Server};
use Trademinator\Client\M5\{Authorization,CcxtExchange,Comptability,ControlledLive,Journal,Qualification,QualificationLedger,QualificationStore,TrialPermit};

$options=getopt('', ['action:','config:','data-dir:','exchange:','symbol:','account:','details:','token:','reason:','side:','price:','max-quote:','help']);
$action=$options['action']??null;
if (isset($options['help'])||!is_string($options['config']??null)||!in_array($action,
    ['offline','status','review-read-only','plan','execute','observe','review-final','revoke'],true)) {
    fwrite(isset($options['help'])?STDOUT:STDERR,
        "Usage: php tools/m5-qualification.php --config=FILE --action=offline|status|review-read-only|plan|execute|observe|review-final|revoke\n"
        ."All actions except offline need --exchange=ID --symbol=BASE/QUOTE [--account=ID].\n"
        ."Private review: --details=yes. Reviews/revocation: --token=TOKEN --reason=REASON.\n"
        ."Plan: --side=buy|sell --price=DECIMAL --max-quote=DECIMAL. Plan submits nothing.\n"
        ."Execute is a REAL minimum-limit order and, if still open, one cancellation of that order. Requires its private one-use --token.\n"
        ."Observe reads the exchange and reconciles a known attempted order; never submits or cancels.\n"
        ."Stop the daemon before any action. Production live authorization must be disabled.\n");
    exit(isset($options['help'])?0:2);
}
$lock=$copy=$accounting=$mappings=$mappingTimer=$offlineSuite=null;$exit=1;
try {
    $config=Config::load($options['config'],$options['data-dir']??null);
    if ($config->liveExecution['enabled']&&$action!=='status'&&$action!=='revoke') {
        throw new RuntimeException('Production authorization must remain disabled throughout qualification.');
    }
    $lock=(new Paths($config))->acquireLock();
    $store=new QualificationStore($config->dataDir);
    if ($action==='offline') {
        $results=[];
        foreach (QualificationStore::SUITES as $suite) {
            $offlineSuite=$suite;
            $path=dirname(__DIR__).'/tests/'.$suite.'.php';
            $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
            $log=tmpfile();
            $process=proc_open([PHP_BINARY,'-d','memory_limit=512M',$path],[0=>['file',$null,'r'],1=>$log,2=>$log],$pipes,null,null,['bypass_shell'=>true]);
            if (!is_resource($process)) { throw new RuntimeException('Cannot start required offline qualification suite.'); }
            $code=proc_close($process);rewind($log);$output=stream_get_contents($log);fclose($log);
            $output="\n".trim($output);
            $start=strrpos($output,"\n{");
            $result=$start===false?null:json_decode(substr($output,$start+1),true);
            $legacyMilestones=['m5'=>'M5.2','m3-cryptocom-history'=>'M3 Crypto.com history'];
            if (isset($legacyMilestones[$suite])&&($result['milestone']??null)===$legacyMilestones[$suite]) { $result['suite']=$suite; }
            if ($code!==0||!is_array($result)||($result['status']??null)!=='passed') {
                throw new RuntimeException('Required offline suite failed: '.$suite);
            }
            $results[$suite]=array_intersect_key($result,array_flip(['suite','status','checks','network_requests','exchange_orders_submitted','exchange_orders_cancelled']));
            fwrite(STDERR,$suite.": passed\n");
        }
        $offlineSuite='evidence_validation';
        $store->assertBuildCurrent();
        $store->captureOffline($results);
        $report=['status'=>'offline_evidence_recorded','suites'=>count($results),'live_execution_qualified'=>false];
    } else {
        $exchange=$options['exchange']??null;$symbol=$options['symbol']??null;
        if (!in_array($exchange,['bitso','kraken','ndax','binance','cryptocom'],true)||!is_string($symbol)) {
            throw new RuntimeException('Select one existing spot market.');
        }
        $copy=new QualificationLedger($config->dataDir.'/client.sqlite');
        [$settings,$account]=$copy->resolveAccount($config,$exchange,$options['account']??null,true);
        $market=Journal::market(['account_id'=>$account['account_id'],'exchange'=>$exchange,'symbol'=>$symbol]);
        $copy->close();$copy=null;
        $r=$store->record($market);
        $token=is_string($options['token']??null)?$options['token']:'';
        $reason=is_string($options['reason']??null)?$options['reason']:'';
        if (in_array($action,['review-read-only','review-final'],true)) {
            $r=$store->review($market,$settings,$action==='review-final'?'final':'read_only',$token,$reason);
        } elseif ($action==='revoke') {
            $r=$store->revoke($market,$token,$reason);
        } elseif (in_array($action,['plan','execute','observe'],true)) {
            $expectedBinding=$store->binding($market,$settings);
            $guard=static function()use($config,$store,$market,$settings,$expectedBinding):void {
                $store->assertBuildCurrent();
                if ($config->sourceFile===null||$config->sourceSha256!==hash_file('sha256',$config->sourceFile)
                    ||$expectedBinding!==$store->binding($market,$settings)) { throw new RuntimeException('Trial configuration or credentials changed.'); }
            };
            $server=new Server($config);
            $factory=static fn(?TrialPermit $permit=null):CcxtExchange=>CcxtExchange::create($account,$settings['timeout_ms'],
                new Authorization(),new Qualification(),$server,static fn()=>null,trial:$permit);
            $trial=new ControlledLive($store,$settings,new Journal($config->dataDir.'/live'),$guard,
                static fn():int=>(int)floor(microtime(true)*1000));
            if ($action==='plan') {
                foreach (['side','price','max-quote'] as $key) { if (!is_string($options[$key]??null)) { throw new RuntimeException('Exact trial price, side and quote cap required.'); } }
                $r=$trial->plan($market,$factory(),$options['side'],$options['price'],$options['max-quote']);
            } else {
                // Refuse unknown or stale authorization before opening exchange clients.
                $r=$store->current($market,$settings);
                if ($action==='execute') { $store->requireToken($r,'execute_trial',$token); }
                $db=new Database($config->dataDir.'/client.sqlite');
                $mappings=new CoinGeckoMappings($config->serverSettings());
                $accounting=Comptability::create($db,$settings,$account,$config->dataDir,$mappings);
                $mappingTimer=Loop::addPeriodicTimer(0.1,static fn()=>$mappings->tick());
                $proof=static function(array $m,string $id,array $actual)use($db):?array {
                    $q=$db->pdo()->prepare('SELECT o.* FROM orders o JOIN markets m ON o.market_id=m.id AND o.account_id=m.account_id
                        WHERE o.account_id=? AND m.symbol=? AND o.exchange_order_id=?');
                    $q->execute([$m['account_id'],$m['symbol'],$id]);$row=$q->fetch();
                    $matches=is_array($row)&&$row['status']===$actual['status']&&$row['side']===strtoupper($actual['side'])
                        &&$row['order_type']==='LIMIT'&&D::cmp($row['quantity'],$actual['amount'])===0
                        &&D::cmp($row['filled_quantity'],$actual['filled'])===0&&D::cmp($row['price'],$actual['price'])===0;
                    if (!$matches) { return null; }
                    return ['order_digest'=>hash('sha256',json_encode($row,JSON_THROW_ON_ERROR)),
                        'ledger_cost_amount'=>$row['cost_amount'],'ledger_fee_amount'=>$row['fee_amount'],
                        'ledger_fee_currency'=>$row['fee_currency']];
                };
                $r=$action==='execute'?$trial->execute($market,$token,$factory,$accounting,$proof)
                    :$trial->observe($market,$factory(),$accounting,$proof);
            }
        }
        $current=false;$qualified=false;
        try { $store->current($market,$settings);$current=true;$store->requireQualified($market,$settings);$qualified=true; } catch (Throwable) {}
        $report=['status'=>$r===null?'not_recorded':($qualified?'qualified':($current?'requires_review':'stale_or_revoked')),
            'exchange'=>$exchange,'symbol'=>$symbol,'current'=>$current,'offline_recorded'=>$store->offline()!==null,
            'read_only_recorded'=>$r!==null,'read_only_reviewed'=>($r['read_only_review']??null)!==null,
            'controlled_trial_state'=>$r['trial']['state']??'not_run',
            'controlled_evidence_count'=>count($r['controlled_evidence']??[]),
            'controlled_live_passed'=>$current&&QualificationStore::controlledPassed($r),
            'live_execution_qualified'=>$qualified,'production_authorization_enabled'=>$config->liveExecution['enabled']];
        if ($r!==null&&(($options['details']??null)==='yes'||$action==='plan')) {
            $report['private_details']=true;
            $report['account_id']=$market['account_id'];
            $report['read_only_evidence']=$r['read_only'];
            $report['read_only_review']=$r['read_only_review'];
            $report['final_review']=$r['final_review'];
            $report['trial']=$r['trial'];
            $report['controlled_evidence']=$r['controlled_evidence'];
            if ($current&&$r['read_only_review']===null) { $report['review_read_only_token']=$store->token($r,'review_read_only'); }
            if ($current&&($r['trial']['state']??null)==='planned') { $report['execute_trial_token']=$store->token($r,'execute_trial'); }
            if ($current&&$r['final_review']===null&&QualificationStore::controlledPassed($r)) { $report['review_final_token']=$store->token($r,'review_final'); }
            $report['revoke_token']=$store->token($r,'revoke');
        }
    }
    $exit=0;
} catch (Throwable $error) {
    // Do not disclose order IDs, credentials, balances or remote response bodies.
    $report=['status'=>'blocked_or_needs_review','action'=>$action,'error_class'=>get_class($error),
        'detail'=>'Qualification action failed. For a live attempt, inspect private status and actual venue orders before taking any further action. Never blindly retry.',
        'live_execution_qualified'=>false];
    if ($action==='offline') { $report['failed_suite']=$offlineSuite;$report['detail']='Offline qualification evidence was not recorded. Run the indicated suite separately.'; }
} finally {
    if ($mappingTimer!==null) { Loop::cancelTimer($mappingTimer); }
    try { $accounting?->close();$mappings?->close();$copy?->close(); } catch (Throwable) { $exit=1;$report['cleanup']='incomplete'; }
    if (is_resource($lock)) { flock($lock,LOCK_UN);fclose($lock); }
}
echo json_encode($report,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
exit($exit);

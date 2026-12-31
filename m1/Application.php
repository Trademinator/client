<?php
declare(strict_types=1);
namespace Trademinator\Client\M1;

use RuntimeException;
use Throwable;
use Trademinator\Client\M6\{ChartStore,Operations,VisualJobs};

final class Application
{
    public function run(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        if (str_starts_with($command, 'paper-')) { return (new \Trademinator\Client\M4\Application())->run($argv); }
        $console = null;
        $daemon = null;
        try {
            if (in_array($command, ['web-setup','instances','languages','ui'], true)) {
                require_once dirname(__DIR__).'/vendor/autoload.php';
                self::output(\Trademinator\Client\M6\Cli::run($command, array_slice($argv, 2)));
                return 0;
            }
            $options = [];
            foreach (array_slice($argv, 2) as $arg) {
                if (in_array($arg, ['--verbose', '-v'], true)) {
                    if (isset($options['verbose'])) { throw new RuntimeException('Duplicate verbose option.'); }
                    $options['verbose'] = true;
                    continue;
                }
                if (!preg_match('/^--(config|data-dir|seconds|account|approve|point|exchange|symbol|label|subscription|market|checks|offset|limit|output|color|operation|price|reason|withdrawal|deposit|currency|details)=(.+)$/D', $arg, $m) || isset($options[$m[1]])) {
                    throw new RuntimeException('Unknown or duplicate option. See help.');
                }
                $options[$m[1]] = $m[2];
            }
            if ($command === 'help') { $this->help(); return 0; }
            if ($command === 'version') { self::output(['milestone'=>'M6','version'=>\Trademinator\Client\M6\Foundation::VERSION]); return 0; }
            if ($command === 'doctor') { return $this->doctor(); }
            if ($command === 'run') {
                $autoload = dirname(__DIR__).'/vendor/autoload.php';
                if (!is_file($autoload)) { throw new RuntimeException('Console dependencies are missing. Run composer install.'); }
                require_once $autoload;
                if (!class_exists(\Symfony\Component\Console\Output\StreamOutput::class)) {
                    throw new RuntimeException('Symfony Console is missing. Run composer install.');
                }
                $console = new ConsoleEvents($options['output'] ?? 'human', $options['color'] ?? 'auto', isset($options['verbose']));
            } elseif (isset($options['output']) || isset($options['color']) || isset($options['verbose'])) {
                throw new RuntimeException('Output, color and verbose options apply to run only.');
            }
            if ($command === 'diagnostics') {
                self::output(Diagnostics::report(Diagnostics::dataDirectory(
                    $options['config'] ?? null, $options['data-dir'] ?? null)));
                return 0;
            }
            self::requirements();
            $config = Config::load($options['config'] ?? null, $options['data-dir'] ?? null);
            if (in_array($command,['movement-review','movement-confirm','movement-reject','movement-history'],true)) {
                require_once dirname(__DIR__).'/vendor/autoload.php';
                self::output(\Trademinator\Client\M3\MovementCommand::run($config,$command,$options));
                return 0;
            }
            if (isset($options['details'])) { throw new RuntimeException('Details apply only to movement review and history.'); }
            if ($command === 'recover-backup') {
                self::output(Backup::restoreLatest($config->dataDir, ($options['approve'] ?? '') === 'yes')); return 0;
            }
            if (in_array($command, ['status','stop','reload'], true)) {
                self::output(Control::request($config, $command)); return 0;
            }
            if (in_array($command, ['credits','fallback','priority','subscriptions','markets','market-activate','market-stop','market-checks','intelligence-refresh','server-refresh','accounts','account-add','exchange-status','exchange-refresh','exchange-adjust','deposit-basis','ndax-transfer-ack','transfer-link','hard-h-propose','hard-h-promote'], true)) {
                $arguments = array_intersect_key($options, array_flip(['account','subscription','market','exchange','label','operation','price','reason','withdrawal','deposit','approve','currency','classification','evidence']));
                foreach (['offset'=>1000000, 'limit'=>100] as $field=>$max) {
                    if (!isset($options[$field])) { continue; }
                    if (!preg_match('/^[0-9]+$/D', $options[$field]) || strlen($options[$field]) > 7 || (int) $options[$field] > $max
                        || ($field === 'limit' && (int) $options[$field] < 1)) { throw new RuntimeException('Invalid pagination option.'); }
                    $arguments[$field] = (int) $options[$field];
                }
                if (isset($options['checks'])) {
                    if ($options['checks'] === 'default') { $arguments['checks'] = null; }
                    elseif (preg_match('/^[0-9]+$/D', $options['checks']) && (int) $options['checks'] >= 1 && (int) $options['checks'] <= 59) {
                        $arguments['checks'] = (int) $options['checks'];
                    } else { throw new RuntimeException('checks must be 1 through 59, or default.'); }
                }
                self::output(Control::request($config, $command, $arguments)); return 0;
            }
            if ($command === 'run') {
                $seconds = $options['seconds'] ?? '0';
                if (!preg_match('/^[0-9]+$/D', $seconds) || strlen($seconds)>7 || (int)$seconds>604800) {
                    throw new RuntimeException('seconds must be an integer from 0 to 604800.');
                }
                $db = null; $backup = null; $backupVerifier = null; $backupCreator=null; $valuationPump=null; $scheduledMaintenance = null; $hard = null; $runtime = null; $exchange = null; $paper = null; $live = null; $nextMaintenance = 0.0; $hardCandidates = [];
                $wallet = static function (string $venue, string $account) use (&$paper, &$live): void {
                    $paper?->requestCheck('wallet', $venue);
                    $live?->requestCheck('wallet', $venue, $account);
                };
                $refresh = static function (?array $evaluation=null) use (&$paper, &$live) {
                    if ($evaluation!==null) {
                        $target=$evaluation['mode']==='live'?$live:$paper;
                        return $target?->manualReview($evaluation['exchange'],$evaluation['symbol'],$evaluation['account'])??false;
                    }
                    $paper?->requestCheck('refresh');
                    $live?->requestCheck('refresh');
                };
                $commercial = null;
                $valuationAt=0;
                $valuationSequence=null;
                $valuationDirty=false;
                $tick = function (Daemon $daemon, Config $config) use (&$db, &$backup, &$backupCreator, &$valuationPump, &$backupVerifier, &$scheduledMaintenance, &$hard, &$runtime, &$exchange, &$paper, &$live, &$nextMaintenance, &$hardCandidates, &$commercial, $wallet, &$valuationAt, &$valuationSequence, &$valuationDirty): void {
                    $tickStarted=hrtime(true);
                    if ($db === null) {
                        $db = new Database($config->dataDir.'/client.sqlite');
                        $backup = new Backup($db, $config->dataDir);
                        $backupCreator=new BackupCreator($config->dataDir,fn($level,$event,$context,$message)=>$daemon->log($level,$event,$context,$message));
                        $valuationPump=new \Trademinator\Client\M6\ValuationPump($config->dataDir);
                        $backupVerifier = new BackupVerifier($config->dataDir,
                            fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message));
                        $scheduledMaintenance = new ScheduledMaintenance($config->dataDir,
                            fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message));
                        $hard = new HardPoints($db, $config->dataDir);
                        $hard->recover();
                        if (!$db->integrityCheck()['ok']) { throw new RuntimeException('Database integrity validation failed.'); }
                        $settings = $config->serverSettings();
                        if ($settings['enabled']) {
                            $settings['instance_id'] = \Trademinator\Client\M2\CommercialState::instance($config->dataDir);
                            $settings['data_dir'] = $config->dataDir;
                            $commercial = new \Trademinator\Client\M2\CommercialRuntime($config,
                                fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message));
                        }
                        EventRecord::hideSecret($settings['token']);
                        $exchange = new \Trademinator\Client\M3\Runtime($db, $config->exchange, null,
                            fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message),
                            new \Trademinator\Client\M3\HardPoints($db, $config->dataDir), $config->dataDir,
                            new \Trademinator\Client\M3\CoinGeckoMappings($settings, sink:
                                fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message)), $wallet, $config->liveExecution);
                        $live = new \Trademinator\Client\M5\Runtime($config, $db,
                            fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message),
                            resolvedExchangeSettings: $exchange->resolvedSettings(),
                            onWalletReview: static function (string $venue, string $account) use (&$paper): void {
                                $paper?->requestCheck('wallet', $venue);
                            });
                        $runtime = new \Trademinator\Client\M2\Runtime($db, $settings, null, null,
                            fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message), $live);
                        $paper = new \Trademinator\Client\M4\Runtime($config,
                            static function(string $level,string $event,array $context,string $message)use($daemon,&$valuationDirty):void {
                                static $counts=[];
                                $key=$context['paper_run_id']??'';
                                if (isset($context['fills'],$context['orders'])) {
                                    $value=[$context['fills'],$context['orders']];
                                    if (($counts[$key]??null)!==$value) { $valuationDirty=true;$counts[$key]=$value; }
                                }
                                $daemon->log($level,$event,$context,$message);
                            });
                        $daemon->log('info', 'storage_ready', ['schema_version'=>Database::SCHEMA_VERSION,
                            'live_order_execution'=>($live->status()['writes_enabled'] ?? false) === true], 'Local storage verified; execution status is available.');
                        if (!$settings['enabled']) { $daemon->log('info', 'server_disabled', [], 'Server integration is disabled; local core is running.'); }
                    }
                    $live->tick();
                    foreach ($live->drainEvaluations() as $account) { $exchange->evaluation($account); }
                    if (($live->status()['qualified_scope_count'] ?? 0) > 0 || $live->hasWorker()) {
                        $runtime->tick();
                        // Give the supervised child priority only on its own wallet.
                        $exchange->tick(reservedAccounts:$live->reservedAccounts());
                    } else {
                        // Preserve the existing read-only and paper daemon ordering.
                        $exchange->tick();
                        $runtime->tick();
                    }
                    $commercial?->tick($runtime->commercialTargets());
                    if ($commercial !== null) { $paper->commercialChanged($commercial->status()['markets']); }
                    $paper->tick();
                    // Record valuations independently of any browser. Reuse financial events and paper state.
                    try {
                        $sequence=$db->pdo()->query('SELECT total_changes()')->fetchColumn();
                        if ($valuationDirty || $sequence!==$valuationSequence) {
                            $valuationDirty=false;
                            $valuationSequence=$sequence;
                            $paper->operations(); // Ask existing paper workers to publish updated balances.
                            $valuationAt=min($valuationAt,time()+1);
                        }
                        if (time()>=$valuationAt) {
                            $valuationAt=time()+60;
                            $valuationSequence=$sequence;
                            $ops=Operations::snapshot($db->pdo(),$config->dataDir,$daemon->status()['ledger'],$paper->operations(),$live);
                            if ($ops['accounts']) { $valuationPump->enqueue($ops); }
                        }
                    } catch (Throwable $error) { $daemon->log('warning','valuation_capture_failed',['error'=>$error->getMessage()],'Valuation capture failed; reporting evidence may be incomplete.'); }
                    try { $valuationPump->poll(); } catch (Throwable) { /* Accepted captures remain durable for retry. */ }
                    $backupCreator->poll();
                    $scheduledMaintenance->poll($db,(hrtime(true)-$tickStarted)/1000000);
                    $now = hrtime(true) / 1e9;
                    if ($now < $nextMaintenance) { $backupVerifier->poll(); return; }
                    foreach ($db->pdo()->query('SELECT id FROM exchange_accounts')->fetchAll(\PDO::FETCH_COLUMN) as $id) {
                        if (in_array($id, $exchange->configuredAccountIds(), true)) { continue; }
                        $candidate = $hard->proposeT1($id);
                        $candidateId = $candidate['token'] ?? null;
                        if ($candidateId !== null && ($hardCandidates[$id] ?? null) !== $candidateId) {
                            $daemon->log('info', 'hard_t1_available', ['account_id'=>$id, 'requires_approval'=>true], 'A new Hard T1 candidate is ready for local review.');
                        }
                        $hardCandidates[$id] = $candidateId;
                    }
                    $nextMaintenance = $now + 60;
                    $backupVerifier->poll();
                };
                $status = function () use (&$db, &$runtime, &$exchange, &$paper, &$live, &$commercial, &$scheduledMaintenance): array {
                    $executionStatus = $live?->status();
                    return ['maintenance'=>$scheduledMaintenance?->status(),'ready'=>$db!==null,'live_order_execution'=>($executionStatus['writes_enabled'] ?? false) === true,'exchange_connected'=>!empty($exchange?->status()['accounts']),
                        'exchange'=>$exchange?->status(), 'accounts'=>$db ? (int)$db->pdo()->query('SELECT COUNT(*) FROM exchange_accounts')->fetchColumn() : 0,
                        'commercial'=>$commercial?->status(), 'server'=>$runtime?->status(), 'paper_trading'=>$paper?->status(), 'live_execution'=>$executionStatus];
                };
                $reload = function (Config $candidate) use (&$runtime, &$exchange, &$live, &$db, &$daemon, &$commercial, $wallet): void {
                    VisualJobs::close();
                    $settings = $candidate->serverSettings();
                    if ($settings['enabled']) {
                        $settings['instance_id'] = \Trademinator\Client\M2\CommercialState::instance($candidate->dataDir);
                        $settings['data_dir'] = $candidate->dataDir;
                    }
                    EventRecord::hideSecret($settings['token']);
                    $nextExchange = new \Trademinator\Client\M3\Runtime($db, $candidate->exchange, null,
                        fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message),
                        new \Trademinator\Client\M3\HardPoints($db, $candidate->dataDir), $candidate->dataDir,
                        new \Trademinator\Client\M3\CoinGeckoMappings($settings, sink:
                            fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message)), $wallet, $candidate->liveExecution);
                    $live?->reconfigure($candidate, $nextExchange->resolvedSettings());
                    $commercial?->close($live?->commercialOutstanding() ?? []);
                    $commercial = $settings['enabled'] ? new \Trademinator\Client\M2\CommercialRuntime($candidate,
                        fn(string $level, string $event, array $context, string $message) => $daemon->log($level, $event, $context, $message)) : null;
                    $runtime?->reconfigure($settings);
                    $exchange?->close(); $exchange = $nextExchange;
                };
                $daemon = new Daemon($config, $tick, $status, $reload, [$console, 'write'], $refresh);
                $daemon->setOwnerCheck(static function()use(&$commercial):bool { return $commercial?->owner()??false; });
                $daemon->setStopHandler(function () use (&$live): void { $live?->stop(); });
                $daemon->setShutdownHandler(function () use (&$paper, &$exchange, &$live, &$commercial, &$backupVerifier, &$scheduledMaintenance, &$backupCreator, &$valuationPump): void { $backupCreator?->close(); $valuationPump?->close(); $scheduledMaintenance?->close(); $backupVerifier?->close(); $live?->close(); $paper?->close(); $commercial?->close($live?->commercialOutstanding() ?? []); $exchange?->close(); });
                $daemon->setHandler(function (string $command, array $arguments) use (&$runtime, &$db, &$exchange, &$commercial, &$paper, &$live, $daemon, $config): array {
                    if ($db === null || $runtime === null) { throw new RuntimeException('Local storage is not ready.'); }
                    if (in_array($command,['reviews.account','reviews.action','reviews.import','reviews.preview'],true)) {
                        if (!$exchange) { throw new RuntimeException('review_unavailable'); }
                        return $exchange->reviews($command,$arguments);
                    }
                    if (in_array($command,['chart.read','orders.scopes','orders.estimate','orders.history','sales.read','performance.read','wallets.activity'],true)) {
                        $owner=$commercial?->owner()??false;
                        if ($command==='performance.read') {
                            $arguments['timezone']=$daemon->config()->webUi['reporting_timezone']??date_default_timezone_get();
                        }
                        if ($command==='chart.read') {
                            // Recheck scope on every poll, without constructing wallets, orders or sales.
                            $accounts=($arguments['mode']??null)==='paper'
                                ?$paper->operations($arguments['account']??''):ChartStore::liveScope($db->pdo(),$arguments);
                            $arguments=ChartStore::resolve($arguments,['catalog'=>$runtime->chartCatalog()],$accounts);
                            if (($arguments['part']??null)==='indicators' && !$owner) { throw new RuntimeException('forbidden'); }
                            if (!$arguments['period']) { return ['waiting'=>true,'candles'=>[]]; }
                        }
                        return VisualJobs::request($daemon->config(),$command,$arguments,$owner);
                    }
                    if (in_array($command,['wallets.options','wallets.deposit','wallets.reset','wallets.job'],true)) {
                        if (($arguments['mode']??null)==='live') {
                            if (!$exchange) { throw new RuntimeException('wallet_unavailable'); }
                            return $exchange->walletCommand($command,$arguments);
                        }
                        if (!$paper) { throw new RuntimeException('wallet_unavailable'); }
                        return $paper->walletCommand($command,$arguments,$exchange?fn($source)=>$exchange->command('exchange-refresh',['account'=>$source]):null);
                    }
                    if ($command==='operations.snapshot') {
                        return \Trademinator\Client\M6\Operations::snapshot($db->pdo(),$config->dataDir,
                            $daemon->status()['ledger'],$paper?->operations()??[],$live);
                    }
                    if (in_array($command, ['credits','fallback','priority'], true)) {
                        if ($commercial === null) { throw new RuntimeException('Server commercial integration is disabled.'); }
                        return $commercial->command($command, $arguments);
                    }
                    if ($command === 'accounts') {
                        return ['accounts'=>$db->pdo()->query('SELECT id,exchange,label FROM exchange_accounts ORDER BY created_at,id')->fetchAll()];
                    }
                    if ($command === 'account-add') {
                        $exchange = $arguments['exchange'] ?? null; $label = $arguments['label'] ?? null;
                        if (!is_string($exchange) || !is_string($label)) { throw new RuntimeException('Supply --exchange and --label for the local account.'); }
                        if (strlen($label) > 128) { throw new RuntimeException('Account label is too long.'); }
                        $account = (new Ledger($db))->createAccount($exchange, $label);
                        $result = ['account_id'=>$account, 'exchange_connected'=>false];
                        try { $daemon->log('info', 'account_created', ['account_id'=>$account, 'exchange'=>$exchange, 'exchange_connected'=>false], 'Local exchange account registered.'); }
                        catch (Throwable) { $result['warning'] = 'account_created_reporting_failed'; }
                        return $result;
                    }
                    if (in_array($command, ['exchange-status','exchange-refresh','exchange-adjust','deposit-basis','ndax-transfer-ack','transfer-link','hard-h-propose','hard-h-promote'], true)) { return $exchange->command($command, $arguments); }
                    return $runtime->command($command, $arguments);
                });
                try { return $daemon->run((int)$seconds); } finally { $live?->close(); $paper?->close(); $exchange?->close(); }
            }
            if (!in_array($command,['init','check','backup','review-compact','valuation-compact','checkpoint-compact','cycle-compact','managed-compact','queue-compact','hard-t0','hard-t1-propose','hard-restore','recover'],true)) {
                throw new RuntimeException('Unknown command. See help.');
            }
            $paths = new Paths($config);
            $lock = $paths->acquireLock();
            try {
                if ($command === 'valuation-compact') {
                    self::output(\Trademinator\Client\M6\Performance::compact($config->dataDir,(int)floor(microtime(true)*1000)));
                    return 0;
                }
                if ($command === 'queue-compact') {
                    self::output(\Trademinator\Client\M6\QueueArchive::maintain($config->dataDir));
                    return 0;
                }
                if ($command === 'managed-compact') {
                    $market=\Trademinator\Client\M5\Journal::market(['account_id'=>$options['account']??'',
                        'exchange'=>$options['exchange']??'','symbol'=>$options['symbol']??'']);
                    $path=$config->dataDir.'/live/live-orders.sqlite';
                    self::output(is_file($path) || is_link($path)
                        ?(new \Trademinator\Client\M5\Journal($config->dataDir.'/live'))->compactManaged($market):['archived'=>0]);
                    return 0;
                }
                if ($command === 'cycle-compact') {
                    $path=$config->dataDir.'/live/live-orders.sqlite';
                    self::output(is_file($path) || is_link($path)
                        ? (new \Trademinator\Client\M5\Journal($config->dataDir.'/live'))->compact()
                        : ['indexed'=>0,'archived'=>0]);
                    return 0;
                }
                $db = new Database($config->dataDir.'/client.sqlite');
                $hard = new HardPoints($db, $config->dataDir);
                $hard->recover();
                $account = $options['account'] ?? '';
                if ((str_starts_with($command, 'hard-') || $command === 'checkpoint-compact') && $account === '') { throw new RuntimeException('Supply --account=UUID.'); }
                $result = match($command) {
                    'init' => ['status'=>'initialized','data_dir'=>$config->dataDir,'milestone'=>'M2','live_order_execution'=>false],
                    'check' => ['status'=>'checked','integrity'=>$db->integrityCheck()],
                    'review-compact' => ['account'=>$account ?: null,'archived'=>(new \Trademinator\Client\M3\ReviewArchive($db))->compact($account ?: null)],
                    'checkpoint-compact' => ['account'=>$account,'archived'=>(new CheckpointArchive($db))->compact($account)],
                    'backup' => (new Backup($db,$config->dataDir))->create('manual'),
                    'hard-t0' => $hard->createT0($account, ($options['approve'] ?? '') === 'yes'),
                    'hard-t1-propose' => $hard->proposeT1($account),
                    'hard-t1-promote' => $hard->promoteT1($account, $options['approve'] ?? ''),
                    'hard-restore' => $hard->restore($account, $options['point'] ?? '', ($options['approve'] ?? '') === 'yes'),
                    'recover' => ['status'=>'recovered'],
                };
                self::output(is_array($result) ? $result : ['result'=>$result]);
                if ($command === 'check' && !($result['integrity']['ok'] ?? false)) { return 1; }
            } finally { flock($lock,LOCK_UN); fclose($lock); }
            return 0;
        } catch (Throwable $error) {
            if ($console !== null) {
                $console->write(EventRecord::create('error', 'startup_failed', ['error_type'=>get_class($error), 'message'=>$error->getMessage()],
                    $daemon?->status()['run_id'] ?? '', 'Client could not start.'));
            } else {
                fwrite(STDERR,json_encode(['ok'=>false,'error'=>$error->getMessage()],JSON_INVALID_UTF8_SUBSTITUTE|JSON_UNESCAPED_SLASHES).PHP_EOL);
            }
            return 1;
        }
    }

    private static function requirements(): void
    {
        if (PHP_VERSION_ID<80300 || PHP_INT_SIZE!==8 || !extension_loaded('pdo_sqlite') || !extension_loaded('bcmath')) {
            throw new RuntimeException('M1 needs 64-bit PHP 8.3+ with PDO SQLite and BCMath.');
        }
    }

    private function doctor(): int
    {
        $asyncDns = extension_loaded('curl') && (curl_version()['features'] & CURL_VERSION_ASYNCHDNS) !== 0;
        $consoleAvailable = is_file(dirname(__DIR__).'/vendor/autoload.php')
            && is_file(dirname(__DIR__).'/vendor/symfony/console/Output/StreamOutput.php')
            && is_file(dirname(__DIR__).'/vendor/symfony/service-contracts/ResetInterface.php');
        $ready = PHP_VERSION_ID>=80300 && PHP_INT_SIZE===8 && extension_loaded('pdo_sqlite') && extension_loaded('bcmath') && extension_loaded('curl') && extension_loaded('openssl') && extension_loaded('gmp') && extension_loaded('mbstring') && $asyncDns && $consoleAvailable;
        self::output(['milestone'=>'M6','web_ui'=>[
            'listener'=>is_file(dirname(__DIR__).'/vendor/ratchet/rfc6455/src/Messaging/MessageBuffer.php')
                && is_file(dirname(__DIR__).'/vendor/react/socket/src/SocketServer.php')
                && is_file(dirname(__DIR__).'/m6/web/index.html')
                && (PHP_OS_FAMILY !== 'Windows' || extension_loaded('sockets')),
            'argon2id'=>defined('PASSWORD_ARGON2ID'), 'totp'=>extension_loaded('sodium'),
            'lan_discovery'=>extension_loaded('sockets'),
        ],'status'=>$ready?'ready':'missing_requirements','php'=>PHP_VERSION,'platform'=>PHP_OS_FAMILY,
            'architecture_bits'=>PHP_INT_SIZE*8,'extensions'=>['pdo_sqlite'=>extension_loaded('pdo_sqlite'),'bcmath'=>extension_loaded('bcmath'),'curl'=>extension_loaded('curl'),'openssl'=>extension_loaded('openssl'),'gmp'=>extension_loaded('gmp'),'mbstring'=>extension_loaded('mbstring')],
            'console_dependencies'=>$consoleAvailable, 'console_dependency_hint'=>$consoleAvailable?null:'Run composer install from the Client directory.',
            'curl_async_dns'=>$asyncDns,
            'ipc'=>PHP_OS_FAMILY==='Windows'?'Windows named pipe (PowerShell bridge)':'Unix domain socket',
            'live_order_execution'=>false,'native_build'=>'separate validation required']);
        return $ready?0:1;
    }

    private static function output(array $value): void
    {
        echo json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR).PHP_EOL;
    }

    private function help(): void
    {
        echo <<<'HELP'
Trademinator Client M6 — local Web UI and activity
  php bin/client.php web-setup [--config=PATH] [--data-dir=PATH] [--replace] [--totp | --password-stdin]
  php bin/client.php instances [--lan] [--manual=URL] [--save=URL --label=NAME | --forget=URL]
  php bin/client.php languages [--config=PATH] [--template=LOCALE | --install=PATH [--sha256=HASH] | --remove=LOCALE]
  php bin/client.php ui [--config=PATH] [--command=commands|status|activity.history|instances.list] [--args=JSON]
  php bin/client.php doctor
  php bin/client.php diagnostics [--config=PATH] [--data-dir=PATH] > trademinator-diagnostics.json
  php bin/client.php init [--config=PATH] [--data-dir=PATH]
  php bin/client.php run [--config=PATH] [--data-dir=PATH] [--seconds=60]
                         [--output=human|json] [--color=auto|always|never] [--verbose|-v]
  php bin/client.php credits [--config=PATH]
  php bin/client.php fallback --market=SERVER_MARKET_ID [--config=PATH]
  php bin/client.php priority --markets=COMMERCIAL_ID,COMMERCIAL_ID [--config=PATH]
  php bin/client.php status|stop|reload [--config=PATH] [--data-dir=PATH]
  php bin/client.php subscriptions|markets|accounts|server-refresh [--config=PATH]
  php bin/client.php subscriptions|markets --offset=0 --limit=50 [--config=PATH]
  php bin/client.php review-compact [--account=UUID] [--config=PATH]
  php bin/client.php checkpoint-compact --account=UUID [--config=PATH]
  php bin/client.php cycle-compact [--config=PATH]
  php bin/client.php valuation-compact [--config=PATH]
  php bin/client.php queue-compact [--config=PATH]
  php bin/client.php managed-compact --account=UUID --exchange=ID --symbol=BASE/QUOTE [--config=PATH]
  php bin/client.php account-add --exchange=bitso --label=paper [--config=PATH]
  php bin/client.php market-activate --account=UUID --subscription=UUID [--checks=3] [--config=PATH]
  php bin/client.php intelligence-refresh --market=UUID [--config=PATH]
  php bin/client.php market-stop --market=UUID [--config=PATH]
  php bin/client.php market-checks --market=UUID --checks=3|default [--config=PATH]
  php bin/client.php check|backup|recover [--config=PATH] [--data-dir=PATH]
  php bin/client.php recover-backup --approve=yes [--config=PATH] [--data-dir=PATH]
  php bin/client.php hard-t0 --account=UUID --approve=yes [--data-dir=PATH]
  php bin/client.php hard-t1-propose --account=UUID [--data-dir=PATH]
  php bin/client.php hard-t1-promote --account=UUID --approve=TOKEN [--data-dir=PATH]
  php bin/client.php hard-restore --account=UUID --point=UNIX_MS --approve=yes [--data-dir=PATH]

M3 account commands (daemon running):
  php bin/client.php exchange-status [--config=PATH]
  php bin/client.php exchange-refresh --account=UUID [--config=PATH]
  php bin/client.php exchange-adjust --account=UUID --currency=CODE --classification=rounding --evidence=REFERENCE --reason=TEXT --approve=TOKEN [--price=DECIMAL --config=PATH]
  php bin/client.php deposit-basis --operation=UUID --price=DECIMAL --reason=TEXT [--config=PATH]
  php bin/client.php ndax-transfer-ack --account=UUID --approve=REVIEW_REF [--config=PATH]
  php bin/client.php transfer-link --withdrawal=UUID --deposit=UUID --approve=yes [--config=PATH]
  php bin/client.php hard-h-propose --account=UUID [--config=PATH]
  php bin/client.php hard-h-promote --account=UUID --approve=TOKEN [--config=PATH]

Exchange movement review (local decisions require the daemon stopped)
  php bin/client.php movement-review --config=FILE --exchange=ID [--account=UUID] [--details=yes]
  php bin/client.php movement-history --config=FILE --exchange=ID [--account=UUID] [--details=yes]
  php bin/client.php movement-confirm --config=FILE --exchange=ID [--account=UUID] --approve=CONFIRM_TOKEN --reason=TEXT
  php bin/client.php movement-reject --config=FILE --exchange=ID [--account=UUID] --approve=REJECT_TOKEN --reason=TEXT
  Keep private details and action tokens local. Review never changes the source ledger.
Offline database/hard-point commands require the daemon stopped.
Use config.example.json as the unified template. When paper_trading.enabled is true,
run discovers subscriptions and models and creates or resumes paper accounts.
status and stop include their workers; paper-report uses the same --config.
M5 execution status is reported under ledger.live_execution. It is disabled by default.
Enabling an exact scope still requires independently reviewed qualification records.
Custom research configurations can still specify paper_trading.run_id.
Hard T1 promotion uses the exact reviewed candidate token. A stale token is rejected.
Hard restore is an explicit replacement of account state; inspect the archive first.
Use a NEW isolated directory for simulation: php tools/m1-simulate.php --data-dir=PATH --orders=10000
Market control commands use the running daemon; activation does not require restart.
Run tests: php tests/m2.php and php tests/m1.php. M0 is preserved at bin/m0.php.
HELP;
        echo PHP_EOL;
    }
}

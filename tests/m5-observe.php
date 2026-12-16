<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup, Config, Database, Ledger, Paths};
use Trademinator\Client\M2\Markets;
use Trademinator\Client\M5\{CcxtExchange, Journal, OrderObservation, Qualification, Worker};

$checks = 0;
function observed(bool $ok, string $description): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$description); }
    ++$checks;
    echo 'PASS '.$description.PHP_EOL;
}

/** Only read methods exist in this fixture. No credentials or transport are loaded. */
final class ObservedSpot
{
    public string $id = 'bitso';
    public array $listed = [], $details = [], $reads = [];
    public ?Closure $hook = null;

    public function fetch_open_orders(string $symbol, mixed $since, int $limit, array $params): array
    {
        if ($symbol !== 'XRP/USD' || $params !== ['source'=>'all'] || $limit !== 500) {
            throw new RuntimeException('Unexpected market or incomplete scope.');
        }
        $this->reads[] = 'open';
        if ($this->hook !== null) { ($this->hook)(); }
        return $this->listed;
    }

    public function fetch_order(string $id, string $symbol): array
    {
        $this->reads[] = $id;
        return $this->details[$id] ?? throw new RuntimeException('private sentinel '.$id);
    }
}

$root = sys_get_temp_dir().'/m5-observe-'.bin2hex(random_bytes(12));
Backup::ensureDirectory($root);
try {
    $db = new Database($root.'/client.sqlite');
    $ledger = new Ledger($db);
    $account = $ledger->createAccount('bitso', 'offline observer');
    $id = $ledger->registerMarket($account, 'XRP/USD', 'XRP', 'USD');
    $db->pdo()->prepare("UPDATE markets SET state='ACTIVE',subscription_id=? WHERE id=?")
        ->execute(['00000000-0000-4000-8000-000000000015', $id]);
    $market = (new Markets($db))->get($id);
    $scope = Journal::market($market);
    $policy = ['enabled'=>true, 'acknowledgement'=>'I_AUTHORIZE_LIVE_ORDERS', 'scopes'=>[$scope]];
    $spot = new ObservedSpot();
    $at = 1_000_000;
    $clock = static function () use (&$at): int { return $at; };
    $factory = static function (Config $config, Database $reader) use ($spot, $scope): array {
        if ((int)$reader->pdo()->query('PRAGMA query_only')->fetchColumn() !== 1) {
            throw new RuntimeException('Observer must not have a writable ledger.');
        }
        return ['exchange'=>new CcxtExchange($spot, $scope)];
    };
    $job = ['version'=>Worker::JOB_VERSION, 'job_id'=>bin2hex(random_bytes(32)), 'generation'=>bin2hex(random_bytes(32)),
        'operation'=>'observe', 'market'=>$market, 'period'=>'4h', 'subscription'=>null,
        'slot_ms'=>$at, 'dispatch_deadline_ms'=>$at + 30_000, 'next_evaluation_ms'=>0, 'exchange_ids'=>[]];
    $run = static function (bool $enabled = true, bool $qualified = true)
        use ($root, &$job, $scope, $policy, $clock, $spot, $factory): array {
        $spot->reads = [];
        $cfg = new Config(['data_dir'=>$root, 'live_execution'=>$enabled ? $policy : []]);
        Paths::atomicJson($root.'/config.json', $cfg->toArray());
        $job['config_sha256'] = hash_file('sha256', $root.'/config.json');
        Paths::atomicJson($root.'/job.json', $job);
        Paths::atomicStatusJson($root.'/lease.json', [
            'job_id'=>$job['job_id'], 'generation'=>$job['generation'], 'job_sha256'=>hash_file('sha256', $root.'/job.json'),
            'heartbeat_ms'=>$clock(),
        ]);
        $qualification = static fn() => new Qualification($qualified
            ? [$scope + ['offline'=>true, 'read_only'=>true, 'controlled_live'=>true]] : []);
        $exit = Worker::run($root.'/job.json', $factory, $qualification, $clock);
        return ['exit'=>$exit] + json_decode(file_get_contents($root.'/status.json'), true, 32, JSON_THROW_ON_ERROR);
    };
    $before = $ledger->accountSnapshot($account);
    observed($run(false)['reason'] === 'authorization_required' && !$spot->reads, 'disabled live market is never queried');
    observed($run(true, false)['reason'] === 'qualification_required' && !$spot->reads, 'unqualified scopes never reach CCXT');
    $result = $run();
    observed($result['state'] === 'observed' && !$result['open'] && !$result['partial'] && $spot->reads === ['open'],
        'idle market checks use exactly one read');
    $order = ['symbol'=>'XRP/USD', 'status'=>'open', 'amount'=>'10', 'price'=>'2', 'side'=>'buy', 'type'=>'limit', 'timestamp'=>$at];
    $job['exchange_ids'] = ['12345', 'private-backup'];
    $spot->listed = [['id'=>'12345', 'filled'=>'3'] + $order, ['id'=>'private-backup', 'filled'=>'0'] + $order];
    $result = $run();
    observed($result['open'] && $result['partial'] && $result['open_indices'] === [0,1] && $spot->reads === ['open'],
        'one open-orders snapshot identifies a partial Main and open Backup');
    observed(!str_contains(json_encode($result), '"12345"') && !str_contains(json_encode($result), 'private-backup')
        && !isset($result['wallet_reviewed']), 'observation returns only aggregate states and indices without a feedback loop');
    $spot->listed = [['id'=>'private-backup', 'filled'=>'0'] + $order];
    $spot->details['12345'] = ['id'=>'12345', 'status'=>'closed', 'filled'=>'10'] + $order;
    $result = $run();
    observed($result['open_indices'] === [1] && $result['open'] && !$result['partial'] && $spot->reads === ['open','12345'],
        'a disappeared Main requires a terminal lookup while Backup remains open');
    $spot->listed[] = ['id'=>'manual-private', 'symbol'=>'XRP/USD', 'status'=>'open'];
    $spot->details['manual-private'] = ['id'=>'manual-private', 'filled'=>'0.1'] + $order;
    $result = $run();
    observed($result['partial'] && $result['open_indices'] === [1] && $spot->reads === ['open','12345','manual-private'],
        'a sparse manual order receives its own detail check and can trigger minute checks');
    $spot->listed = [];
    $result = $run();
    observed($result['state'] === 'failed' && !isset($result['partial']) && !str_contains(json_encode($result), 'private'),
        'missing status never becomes a false terminal event or discloses raw venue errors');
    $spot->listed = [['id'=>'12345', 'filled'=>'0.25'] + $order];
    $result = $run();
    observed($result['state'] === 'failed' && $result['partial'] && !isset($result['open_indices']),
        'a verified partial survives a different unresolved order without clearing pending checks');
    $spot->listed = [];
    $spot->details['private-backup'] = ['id'=>'private-backup', 'status'=>'canceled', 'filled'=>'0.2'] + $order;
    $result = $run();
    observed(!$result['open'] && !$result['partial'] && !$result['open_indices'], 'cancelled remainder ends partial checks');
    $spot->hook = static function () use ($root): void { unlink($root.'/lease.json'); };
    $result = $run();
    observed($result['state'] === 'revoked' && $spot->reads === ['open'], 'revoked lease prevents further reads');
    $spot->hook = null;
    $at += 30_000;
    observed($run()['reason'] === 'dispatch_window_expired' && !$spot->reads, 'expired observation never starts');
    $at -= 30_000;
    observed(!is_dir($root.'/live') && $ledger->accountSnapshot($account) === $before,
        'observations leave the ledger unchanged and never open the execution journal');
    $db->pdo()->prepare("UPDATE markets SET state='STOPPING' WHERE id=?")->execute([$id]);
    observed($run()['reason'] === 'market_scope_changed' && !$spot->reads, 'stale market snapshot is rejected');
    $job['market'] = (new Markets($db))->get($id);
    $job['period'] = null;
    $spot->listed = [['id'=>'private-backup', 'filled'=>'0.1'] + $order];
    $result = $run();
    observed($result['state'] === 'observed' && $result['partial'], 'approved STOPPING orders can still be observed');

    $report = new OrderObservation();
    $report->submitted(['id'=>'z', 'status'=>'partially_filled'], [], static fn() => [], $at);
    $report->submitted(['id'=>'a', 'status'=>'filled'], [], static fn() => [], $at);
    observed($report->sawPartial(), 'a partial acknowledgement survives an interrupted evaluation');
    $summary = $report->afterEvaluation();
    observed($summary['partial'] && $summary['open_indices'] === [1],
        'partial acknowledgement uses the same sorted positions as the execution journal');
    echo json_encode(['suite'=>'m5-observe', 'status'=>'passed', 'checks'=>$checks,
        'network_requests'=>0, 'exchange_orders_submitted'=>0, 'exchange_orders_cancelled'=>0], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    unset($ledger, $db);
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); }
    rmdir($root);
}

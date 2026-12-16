<?php
declare(strict_types=1);

require_once dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup, Paths};
use Trademinator\Client\M6\{DiscoveryLan, Instances};

$checks = 0;
function checkInstance(bool $ok, string $message): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException('FAIL '.$message); }
    ++$checks;
    echo 'PASS '.$message.PHP_EOL;
}
function refuseInstance(callable $work, string $message): void
{
    try { $work(); } catch (RuntimeException) { checkInstance(true, $message); return; }
    checkInstance(false, $message);
}

$root = sys_get_temp_dir().'/tm-m6-instances-'.bin2hex(random_bytes(10));
foreach (['HOME', 'XDG_DATA_HOME', 'LOCALAPPDATA'] as $name) { putenv("$name=$root"); }
Backup::ensureDirectory($root.'/one');
Backup::ensureDirectory($root.'/two');
$factory = static fn(int $port) => (object) ['port' => $port];
$busy = static function (int $port): object {
    if ($port === 8765) { throw new RuntimeException('Already in use', 98); }
    return (object) ['port' => $port];
};
try {
    $one = new Instances($root.'/one', ['name' => 'Paper · Canada']);
    $two = new Instances($root.'/two', []);
    checkInstance($one->listen($factory)->port === 8765, 'default port');
    $id = $one->identity()['id'];
    checkInstance($id[14] === '7' && $one->identity()['url'] === 'http://127.0.0.1:8765/', 'UUIDv7 and loopback');
    checkInstance($two->listen($busy)->port === 8766 && $two->identity()['id'] !== $id, 'parallel instances select distinct ports and UUIDs');
    $two->poll();
    $local = Instances::discover([]);
    checkInstance(count($local['local']) === 2 && $local['lan'] === [], 'local discovery needs no network');
    checkInstance(count($local['local'][0]) === 5, 'only public metadata');
    $two->close();
    checkInstance(count(Instances::discover([])['local']) === 1, 'unpublished on shutdown');
    checkInstance($two->listen($factory)->port === 8766, 'automatic port reused');
    $two->close();
    $one->close();
    checkInstance($one->listen($busy)->port === 8766 && $one->identity()['id'] === $id, 'occupied saved port falls back without changing identity');
    $one->close();
    $manual = new Instances($root.'/two', ['port' => 8765]);
    refuseInstance(fn() => $manual->listen($busy), 'manual conflict fails');
    checkInstance($manual->listen($factory)->port === 8765, 'manual never shifts');
    $manual->close();
    checkInstance(Instances::discover([])['local'] === [], 'all listeners unpublished');
    $registry = Paths::defaultDataDir().'/discovery';
    $stale = array_column($local['local'], null, 'id')[$id];
    Paths::atomicStatusJson($registry.'/'.$id.'.json', $stale);
    checkInstance(Instances::discover([])['local'] === [], 'stale record without a lock ignored');
    if (PHP_OS_FAMILY !== 'Windows') {
        checkInstance((fileperms($registry) & 0777) === 0700
            && (fileperms($root.'/one/instance.json') & 0777) === 0600, 'private registry and identity');
    }
    $addr = 'https://192.168.1.23:8888';
    $entry = Instances::discover(['manual' => $addr, 'save' => $addr, 'label' => 'Desk']);
    checkInstance($entry['manual'] === $entry['saved'] && $entry['saved'][0]['url'] === $addr.'/', 'manual address and saved label');
    checkInstance(Instances::discover([])['saved'][0]['name'] === 'Desk', 'saved between calls');
    checkInstance(Instances::discover(['forget' => $addr.'/'])['saved'] === [], 'forget canonical URL');
    checkInstance(Instances::discover(['manual'=>'http://[::1]:8765'])['manual'][0]['url'] === 'http://[::1]:8765/', 'manual IPv6');
    foreach (['http://192.168.1.1', 'https://user:pass@localhost', 'https://localhost/?key=test', 'https://localhost:65536', 'http://127.fake.local'] as $bad) {
        refuseInstance(fn() => Instances::discover(['save' => $bad]), 'invalid or unsafe bookmark rejected');
    }
    refuseInstance(fn() => (new Instances($root.'/one', ['bind'=>'192.168.1.1', 'advertise'=>true]))->listen($factory), 'no LAN advertisement without TLS');
    refuseInstance(fn() => (new Instances($root.'/one', ['advertise'=>true, 'tls'=>['local_cert'=>'fixture']]))->listen($factory), 'no loopback advertisement');
    $packet = ['service'=>'trademinator-client/1', 'id'=>$id, 'name'=>'Desk', 'port'=>8888, 'url'=>'http://fake', 'credentials'=>'omitted'];
    $decoded = DiscoveryLan::decode(json_encode($packet), '192.168.1.23');
    checkInstance($decoded['url'] === $addr.'/' && !isset($decoded['credentials']), 'LAN uses source address, TLS, restricted fields');
    checkInstance(DiscoveryLan::decode(json_encode($packet), '8.8.8.8') === null, 'reject public-source LAN hint');
    $packet['name'] = "Bad\nName";
    checkInstance(DiscoveryLan::decode(json_encode($packet), '192.168.1.23') === null, 'reject invalid advertisement');
    echo "$checks instance checks passed".PHP_EOL;
} finally {
    if (isset($one)) { $one->close(); }
    if (isset($two)) { $two->close(); }
    if (isset($manual)) { $manual->close(); }
    Backup::removeTree($root);
}

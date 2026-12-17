<?php
declare(strict_types=1);
require dirname(__DIR__).'/m1/bootstrap.php';
use Trademinator\Client\M4\{Store,TwoOrderEngine};
use Trademinator\Client\M5\Journal;

function expectStorage(bool $ok,string $message):void
{
    if (!$ok) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}
$root=sys_get_temp_dir().'/m61a-'.bin2hex(random_bytes(12));
$config=['account'=>'fixture','source_exchange'=>'bitso','execution_exchange'=>'bitso','reporting_currency'=>'USD',
    'balances'=>['USD'=>'1000','BTC'=>'0'],'opening_lots'=>[],
    'markets'=>['BTC/USD'=>['tick_size'=>'1','amount_step'=>'0.01','minimum_amount'=>'0.01','minimum_cost'=>'1']]];
try {
    $store=new Store($root.'/paper');
    $journal=new Journal($root.'/live');
    $scope=['exchange'=>'bitso','account_id'=>'fixture','symbol'=>'BTC/USD'];
    $journal->remember($scope,'a',['role'=>'main','price'=>'100','side'=>'buy'],null,null,5000);
    $journal->remember($scope,'b',['role'=>'backup','price'=>'95','side'=>'buy'],'a',null,5000);
    $journal->renew($scope,'a',7500);
    expectStorage($journal->identity($scope,'a')['expires_at_ms']===7500 && $journal->identity($scope,'b')['expires_at_ms']===5000,
        'New authorization updates only the reviewed order deadline');
    unset($journal);
    $journal=new Journal($root.'/live');
    expectStorage($journal->identity($scope,'b')['parent_id']==='a','Parent identity survives restart');
    expectStorage($journal->identity(['account_id'=>'other']+$scope,'b')===null,'Account identity is isolated');
    $store->create('demo',$config,true);
    $store->apply('demo',['id'=>'old','type'=>'clock','time_ms'=>1000]);
    $store->apply('demo',['id'=>'new','type'=>'clock','time_ms'=>2000,'engine'=>TwoOrderEngine::VERSION]);
    expectStorage($store->replay('demo','copy')['matched'],'Mixed-version paper history replays');
    $before=$store->run('demo');
    $db=new PDO('sqlite:'.$root.'/paper/paper.sqlite');
    $db->exec("UPDATE runs SET state='{' WHERE id='demo'");
    expectStorage($store->ensure('demo',$config)==='recovered','Corrupt paper run isolated');
    $after=$store->run('demo');
    expectStorage($before['simulation_uuid']!==$after['simulation_uuid'] && $after['state']['balances']===$config['balances'],
        'Recovery uses a fresh simulation and configured funds');
    expectStorage($journal->identity($scope,'b')['parent_id']==='a' && $store->run('copy')['state']===$before['state'],
        'Paper reset leaves live identity and other runs untouched');
    unset($db,$store);
    $broken=$root.'/corrupt';
    mkdir($broken,0700);
    file_put_contents($broken.'/paper.sqlite',str_repeat('damaged',500));
    $fresh=new Store($broken);
    $fresh->ensure('fresh',$config);
    expectStorage($fresh->run('fresh')['state']['balances']===$config['balances'] && count(glob($broken.'/damaged-*/paper.sqlite'))===1,
        'Physical corruption isolated and fresh paper database initialized');
    unset($fresh);
    foreach (glob($broken.'/damaged-*') as $archive) {
        foreach (glob($archive.'/*') as $path) { unlink($path); }
        rmdir($archive);
    }
} finally {
    unset($db,$store,$journal);
    foreach (['paper','live','corrupt'] as $dir) {
        foreach (glob($root.'/'.$dir.'/*') as $file) { unlink($file); }
        if (is_dir($root.'/'.$dir)) { rmdir($root.'/'.$dir); }
    }
    if (is_dir($root)) { rmdir($root); }
}

<?php
declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';

use Trademinator\Client\M1\{Backup,Config};
use Trademinator\Client\M2\{CommercialRuntime,ServerApi};
use Trademinator\Client\M6\{Visibility,Registry};

function verifyVisibility(bool $result,string $label):void {
    if (!$result) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

$directory=sys_get_temp_dir().'/gplus-access-'.bin2hex(random_bytes(12));
Backup::ensureDirectory($directory);
putenv('TM_VISIBILITY_TEST=simulated-key');
try {
    $config=new Config(['data_dir'=>$directory,'server_url'=>'https://example.invalid','server_api_key_env'=>'TM_VISIBILITY_TEST']);
    $transport=new class {
        public ?array $response=null;
        public function start(...$arguments):void {}
        public function poll():array {
            $reply=$this->response;
            $this->response=null;
            return $reply?[$reply]:[];
        }
        public function answer(mixed $owner,int $age=0,int $status=200):void {
            $this->response=['body'=>json_encode(['owner'=>$owner,'protocol_version'=>1,'checked_at'=>gmdate('c',time()-$age),
                'markets'=>[]]),'status'=>$status,'error'=>null];
        }
    };
    $runtime=new CommercialRuntime($config,static function(){},$transport);
    $targets=['catalog'=>[],'local'=>[]];
    $runtime->tick($targets);
    verifyVisibility(!$runtime->owner(),'No owner privilege from local configuration');
    foreach ([[true,0,200,true],['true',0,200,false],[true,180,200,false],[true,0,403,false],[false,0,200,false],[true,0,200,true]] as $i=>$case) {
        [$owner,$age,$status,$expected]=$case;
        $transport->answer($owner,$age,$status);
        $runtime->tick($targets,time()+($i+1)*70);
        verifyVisibility($runtime->owner()===$expected,'Ownership follows authenticated response, case '.($i+1));
    }
    putenv('TM_VISIBILITY_TEST=changed-key');
    verifyVisibility(!$runtime->owner(),'Changing the key revokes prior owner visibility');
    $raw=['decision'=>['model_id'=>'private','action'=>'buy','confidence'=>0.88,'forecast'=>['projection'=>20],
        'reason'=>'private','periods'=>[60]],'payload'=>['algorithm'=>'private','secret_threshold'=>2],'orders'=>[['role'=>'main']]];
    $public=Visibility::publicView($raw);
    verifyVisibility($public['decision']===['action'=>'buy','confidence'=>0.88] && $public['payload']===[]
        && $public['orders']===$raw['orders'] && isset($raw['decision']['model_id']),'Private inputs removed while orders and confidence survive');
    $catalog=ServerApi::validateMarkets(['api_version'=>1,'markets'=>[['active'=>true,'subscription_id'=>'abc',
        'exchange'=>['class'=>'kraken','name'=>'Kraken'],'symbol'=>'ETH/USD','period'=>'1d','has_winner'=>false,'chart_period'=>'4h']]]);
    verifyVisibility($catalog[0]['chart_period']==='4h' && $catalog[0]['period']==='1d','Prior chart and execution periods remain independent');
    foreach (['chart.read','chart.preferences','performance.read','orders.history'] as $command) {
        try { Registry::validate($command,['owner'=>'true'],'web');throw new RuntimeException('accepted forged owner'); }
        catch (InvalidArgumentException) { verifyVisibility(true,'No owner override in '.$command); }
    }
} finally {
    putenv('TM_VISIBILITY_TEST');
    $tree=new RecursiveDirectoryIterator($directory,FilesystemIterator::SKIP_DOTS);
    foreach(new RecursiveIteratorIterator($tree,RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
        if ($entry->isDir() && !$entry->isLink()) {rmdir($entry->getPathname());} else {unlink($entry->getPathname());}
    }
    rmdir($directory);
}

<?php
declare(strict_types=1);

use Trademinator\Client\M1\Config;
use Trademinator\Client\M2\{CommercialRuntime,CommercialState,Emergency};
use Trademinator\Client\M5\{Execution,Journal};

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/m1/bootstrap.php';
require __DIR__.'/fixtures/acceptance-exchange.php';

function ensure(bool $ok,string $label):void
{
    if (!$ok) throw new DomainException($label);
}

/** Test-only transport. No external host, redirect, proxy or exchange credentials. */
final class LoopbackTransport
{
    private array $pending=[];
    public function __construct(private int $port,private string $token,private string $instance) {}
    public function call(string $path,?array $payload=null):array
    {
        ensure(str_starts_with($path,'/api/v1/client/'),'Unexpected route');
        $headers=[];
        $ch=curl_init('http://127.0.0.1:'.$this->port.$path);
        curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
            CURLOPT_HEADERFUNCTION=>static function($ch,string $line)use(&$headers):int{
                if (str_contains($line,':')) {
                    [$key,$value]=explode(':',$line,2);
                    $headers[strtolower(trim($key))]=trim($value);
                }
                return strlen($line);
            },CURLOPT_TIMEOUT=>10,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$this->token,'Accept: application/json',
                'Content-Type: application/json','X-Trademinator-Instance: '.$this->instance,'X-F5: '.getenv('F5_SECRET')]]);
        if ($payload!==null) curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($payload,JSON_THROW_ON_ERROR));
        $body=curl_exec($ch);
        $status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
        ensure(is_string($body) && $status>0,'No HTTP response');
        $data=json_decode($body,true,flags:JSON_THROW_ON_ERROR);
        ensure(($data['meta']['http_status']??null)===$status,'Status mismatch '.$status);
        ensure($status===200 || ($data['signal']['action']??'none')==='none','Leaked trading direction');
        return [$status,$data,$headers];
    }
    public function start(string $id,string $path,string $method='GET',?array $body=null):void
    {
        [$status,$data,$headers]=$this->call($path,$body);
        $this->pending[]=['request_id'=>$id,'status'=>$status,'body'=>json_encode($data,JSON_THROW_ON_ERROR),'error'=>null,
            'headers'=>$headers];
    }
    public function poll():array { $batch=$this->pending;$this->pending=[];return $batch; }
}

try {
    $root=getenv('F5_ROOT');
    ensure(PHP_SAPI==='cli' && $root && realpath($root)===$root && preg_match('/^tm-f5-[a-f0-9]{24}$/D',basename($root))===1
        && strlen((string)getenv('F5_SECRET'))===64 && getenv('APP_ENV')==='testing','Requires isolated Server runner');
    $input=json_decode(stream_get_contents(STDIN),true,flags:JSON_THROW_ON_ERROR);
    $dir=$root.'/client-'.$input['scenario'];
    ensure(in_array($input['scenario'],['S1','S4'],true) && !is_link($dir),'Unexpected journey');
    if (!is_dir($dir)) mkdir($dir,0700);
    $id=CommercialState::instance($dir);
    $key=$input['key'];
    ensure(preg_match('/^tmk_[a-zA-Z0-9]{43}$/D',$key)===1 && $input['port']>1024 && $input['port']<65536,'Invalid fixture');
    putenv('F5_TOKEN='.$key);
    $transport=new LoopbackTransport($input['port'],$key,$id);
    $cfg=new Config(['data_dir'=>$dir,'server_url'=>'https://fixture.invalid','server_api_key_env'=>'F5_TOKEN']);
    $runtime=new CommercialRuntime($cfg,static function(){},$transport);
    $target=['catalog'=>[],'local'=>[]];
    $mode=$input['mode'];
    $now=$input['time'];
    $base='/api/v1/client/commercial';
    if ($mode==='claim') {
        [$status,$snapshot]=$transport->call($base.'/markets/'.$input['subscription'].'/claim',['instance_id'=>$id]);
        ensure($status===200,'Claim denied '.$status);
        CommercialState::validate($snapshot);
    }
    if ($mode==='dispute') {
        [$http,$reply]=$transport->call($base.'/emergency?instance_id='.$id);
        Emergency::receive($dir,$http,$reply);
        $m=market();
        ensure(Emergency::blocked($dir,$m),'Dispute did not block Client');
        $rules=array_filter(Emergency::read($dir)['rules'],fn($r)=>$r['action']==='CANCEL_MANAGED_ORDERS');
        ensure(count($rules)===1,'Missing managed order instruction');
        $control=array_key_first($rules);
        $clock=static fn():int=>$now*1000;
        [$auth,$qualification]=approved([$m]);
        $journal=new Journal($dir.'/journal');
        $exchange=new FakeExchange();
        $wallet=$exchange->wallet;
        $execution=new Execution($journal,$exchange,new FakeAccounting($exchange,$clock),$auth,$qualification,$clock);
        foreach (['main','backup','manual'] as $order) {
            $exchange->manual($order);
            if ($order!=='manual') $journal->remember($m,$order,['role'=>$order,'side'=>'buy','price'=>'2'],$order==='backup'?'main':null,null,$now*1000);
        }
        $manual=$exchange->orders['manual'];
        $exchange->failId='backup';
        $failed=false;
        try { $execution->cancelManaged($m); } catch (RuntimeException) { $failed=true; }
        ensure($failed && $exchange->openOrders($m)===['backup','manual'],'Missing partial failure');
        foreach (['PARTIAL','COMPLETED'] as $state) {
            if ($state==='COMPLETED') {
                $exchange->failId=null;
                $execution->cancelManaged($m);
                $execution->cancelManaged($m);
                ensure($exchange->openOrders($m)===['manual'] && $manual===$exchange->orders['manual']
                    && !in_array('cancel:manual',$exchange->log,true) && !$exchange->submitted && $wallet===$exchange->wallet,'Unsafe cancellation');
            }
            Emergency::progress($dir,$control,$state);
            [$http,$ack]=$transport->call($base.'/ack',['instance_id'=>$id,'id'=>$control,'state'=>$state]);
            ensure($http===200 && $ack['state']===$state,'Receipt not accepted');
            Emergency::confirm($dir,$control,$state);
        }
        // Bypass all local policy checks, as a modified Client could.
        [$denied]=$transport->call('/api/v1/client/markets/'.$input['subscription']);
        ensure($denied===403,'Server trusted a receipt');
    } else {
        for ($i=0;$i<12;$i++) {
            $runtime->tick($target,$now+$i);
            if ($runtime->status()['markets']) break;
        }
        $state=$runtime->status();
        ensure(count($state['markets'])===1 && !Emergency::blocked($dir,market()),'No authorized snapshot');
        $row=$state['markets'][0];
        ensure($row['paid']===$input['paid'] && $row['owned_by_this_instance'] && $row['permissions']['paper_trading'],'Unexpected access');
        if (!$input['paid']) ensure(!$row['permissions']['live_trading'] && $row['free_fallback'],'Free restrictions');
        $rejected=false;
        try { Emergency::receive($dir,403,['signal'=>['action'=>'buy'],'meta'=>['http_status'=>200]]); } catch(RuntimeException) { $rejected=true; }
        ensure($rejected,'Conflicting status accepted');
    }
    echo json_encode(['ok'=>true,'instance'=>$id],JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    echo json_encode(['ok'=>false,'line'=>$error->getLine(),'file'=>basename($error->getFile()),'type'=>$error::class]);
    exit(1);
}

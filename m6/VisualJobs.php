<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Config,WorkerBudget};

/**
 * Per-daemon read queue. One request is shared by all viewers of identical
 * data, but a result is only returned on a new, separately authorized RPC.
 * Temporary descriptors are private and are removed automatically on close.
 */
final class VisualJobs
{
    private const LEASE = 10;
    private const TIMEOUT = 45;
    private const KIND = [
        'chart.read'=>'chart','orders.scopes'=>'history','orders.estimate'=>'history','orders.history'=>'history','sales.read'=>'history',
        'wallets.activity'=>'history','performance.read'=>'report','valuations.record'=>'valuation',
    ];
    private static array $waiting=[], $active=[], $done=[];
    private static ?bool $owner=null;
    // Never persist model series in the public candle cache. A changed winner or
    // credential context invalidates the short-lived, in-memory owner projection.
    private static array $metadata=[];
    private static float $compactAt=0;

    public static function authorization(bool $owner):void
    {
        if (self::$owner!==null && self::$owner!==$owner) {
            self::$done=self::$metadata=[];
            foreach (self::$waiting as $key=>$job) {
                if ($job['read']) { unset(self::$waiting[$key]); }
            }
            foreach (self::$active as $key=>$job) {
                if ($job['read']) { self::cancel($key); }
            }
        }
        self::$owner=$owner;
    }

    public static function request(Config $config,string $command,#[\SensitiveParameter] array $args,bool $owner):array
    {
        if (!isset(self::KIND[$command])) { throw new RuntimeException('invalid_arguments'); }
        $read=$command!=='valuations.record';
        if ($read) { self::authorization($owner); }
        else { $owner=false; }
        $now=hrtime(true)/1e9;
        $dir=$config->dataDir;
        // Keep the key and all private exchange settings out of the serialized request.
        $settings=['data_dir'=>$dir,'server_url'=>$config->serverUrl,
            'server_api_key_env'=>$config->serverApiKeyEnv,'server_api_key_file'=>$config->serverApiKeyFile,
            'web_ui'=>array_intersect_key($config->webUi,['chart_cache_mb'=>true])];
        ksort($args);
        $payload=json_encode(compact('command','owner','args','settings'),JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
        if (strlen($payload)>($read?65536:1048576)) { throw new RuntimeException('invalid_arguments'); }
        $key=hash('sha256',$payload);
        if ($owner && $command==='chart.read' && ($args['part']??null)==='indicators'
            && (self::$metadata[$key]['until']??0)>$now) {
            return ['owner'=>true,'period'=>$args['period']]+json_decode(self::$metadata[$key]['json'],true);
        }
        if ((self::$done[$key]['until']??0)>$now) {
            $result=json_decode(self::$done[$key]['json'],true,64);
            if (is_array($result['data']??null)) {
                $data=$result['data'];
                if ($owner && $command==='chart.read' && ($data['owner']??false) && !empty($args['has_winner'])) {
                    if (isset($data['indicators'])) {
                        $series=array_intersect_key($data,['indicators'=>true,'algorithm'=>true]);
                        if (count(self::$metadata)>=12) { array_shift(self::$metadata); }
                        self::$metadata[$key]=['json'=>json_encode($series,JSON_THROW_ON_ERROR),'until'=>$now+min(60,max(1,($data['period_ms']??0)/1000))];
                    } elseif ((self::$metadata[$key]['until']??0)>$now) {
                        $data+=json_decode(self::$metadata[$key]['json'],true);
                    }
                }
                return $data;
            }
            $error=$result['error']??'visual_unavailable';
            throw new RuntimeException(in_array($error,['invalid_arguments','history_unavailable','chart_unavailable','visual_busy'],true)
                ?$error:'visual_unavailable');
        }
        unset(self::$done[$key]);
        $lease=$now+($read?self::LEASE:120);
        if (isset(self::$active[$key])) { self::$active[$key]['lease']=$lease; }
        elseif (isset(self::$waiting[$key])) { self::$waiting[$key]['lease']=$lease; }
        else {
            if (count(self::$waiting)>=32) { throw new RuntimeException('visual_busy'); }
            if ($owner && $command==='chart.read' && (self::$metadata[$key]['until']??0)>$now) {
                $args['skip_metadata']=true;
                $payload=json_encode(compact('command','owner','args','settings'),JSON_THROW_ON_ERROR);
            }
            $priority=$command!=='chart.read'?2:match ($args['part']??null) {
                'preview'=>0,'indicators'=>2,default=>1,
            };
            self::$waiting[$key]=compact('payload','lease','dir','command','read','priority')+['queued'=>$now];
        }
        return ['pending_read'=>true];
    }

    /** No waiting for the worker or for remote data in the trading loop. */
    public static function poll():void
    {
        if (!self::$active && !self::$waiting && !self::$done) { return; }
        $now=hrtime(true)/1e9;
        foreach (self::$done as $key=>$entry) {
            if ($entry['until']<=$now) { unset(self::$done[$key]); }
        }
        foreach (self::$active as $key=>$job) {
            $status=proc_get_status($job['process']);
            if ($status['running']) {
                if ($job['deadline']<=$now || $job['lease']<=$now) {
                    self::cancel($key);
                    if ($job['read']) { self::remember($key,null,$now); }
                }
                continue;
            }
            proc_close($job['process']);
            $result=null;
            if ($status['exitcode']===0 && $job['read']) {
                rewind($job['output']);
                $json=stream_get_contents($job['output'],500001);
                if (is_string($json) && strlen($json)<=500000) { $result=$json; }
            }
            fclose($job['output']);WorkerBudget::release($job['reservation']??null);
            unset(self::$active[$key]);
            if ($job['read']) { self::remember($key,$result,$now); }
        }
        foreach (self::$waiting as $key=>$job) {
            if ($job['lease']<=$now) { unset(self::$waiting[$key]); }
        }
        // Stable FIFO within each tier. Age background reads to avoid starvation.
        $rank=static fn(array $job):int=>$now-$job['queued']>=5?-1:$job['priority'];
        uasort(self::$waiting,static fn($a,$b)=>($rank($a)<=>$rank($b)) ?: ($a['queued']<=>$b['queued']));
        $resources=Resources::status();
        $slots=($resources['budget']??0)>=25 && ($resources['available']??0)>=20 ? 2 : 1;
        foreach (self::$waiting as $key=>$job) {
            if (count(self::$active)>=$slots) { break; }
            // All four queue types suspend together. Do not rescan the pressure file per queued request.
            if (!Resources::allow($job['dir'],self::KIND[$job['command']])) { break; }
            // Serialize writes to the separate valuation store and preserve observation order.
            if (!$job['read'] && in_array(false,array_column(self::$active,'read'),true)) { continue; }
            unset(self::$waiting[$key]);
            try {
                if(!self::launch($key,$job,$now)){self::$waiting[$key]=$job;}
            } catch (Throwable) {
                if ($job['read']) { self::remember($key,null,$now); }
            }
            // Only one spawn per daemon turn, including when a new process cannot start.
            break;
        }
    }

    private static function launch(string $key,array $job,float $now):bool
    {
        $role=$job['command']==='chart.read'?'chart':($job['read']?'visual':'valuation');
        $reservation=WorkerBudget::reserve($job['dir'],$role,120);
        if($reservation===null){return false;}
        $input=tmpfile();
        $output=tmpfile();
        $process=null;
        try {
            $compact=!$job['read'] && $now>=self::$compactAt && Resources::allow($job['dir'],'maintenance');
            $request=($compact?'1':'0').$job['payload'];
            if (!$input || !$output || fwrite($input,$request)!==strlen($request) || !rewind($input)) {
                throw new RuntimeException('visual_unavailable');
            }
            $null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
            $process=proc_open([PHP_BINARY,'-d','display_errors=0','-d','memory_limit='.WorkerBudget::limit($role),
                __DIR__.'/visual-worker.php'],[$input,$output,['file',$null,'a']],$pipes,null,null,['bypass_shell'=>true]);
            if (!is_resource($process)) { throw new RuntimeException('visual_unavailable'); }
            WorkerBudget::attach($reservation,proc_get_status($process)['pid']);
            if ($compact) { self::$compactAt=$now+3600; }
            self::$active[$key]=compact('process','output','reservation')+['deadline'=>$now+self::TIMEOUT,
                'lease'=>$job['lease'],'read'=>$job['read']];
            return true;
        } catch (\Throwable $error) {
            if(is_resource($process)){@proc_terminate($process,9);proc_close($process);$process=null;}
            throw $error;
        } finally {
            if (is_resource($input)) { fclose($input); }
            if (!is_resource($process)) { if(is_resource($output)){fclose($output);}WorkerBudget::release($reservation); }
        }
    }

    private static function remember(string $key,?string $json,float $now):void
    {
        // Keep at most 8 MB of encoded replies. Unpacking a large report in the
        // daemon's regular poll loop would defeat the purpose of offloading it.
        if (count(self::$done)>=16) { array_shift(self::$done); }
        self::$done[$key]=['json'=>$json??'{}','until'=>$now+1.5];
    }

    private static function cancel(string $key):void
    {
        $job=self::$active[$key];
        unset(self::$active[$key]);
        if (proc_get_status($job['process'])['running']) { @proc_terminate($job['process'],9); }
        proc_close($job['process']);
        WorkerBudget::release($job['reservation']??null);
        fclose($job['output']);
    }

    public static function close():void
    {
        foreach (array_keys(self::$active) as $key) { self::cancel($key); }
        self::$waiting=self::$done=self::$metadata=[];
        self::$owner=null;
        self::$compactAt=0;
    }
}

<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\{Config,Paths,Database};

/** One outstanding request per running paper account, consumed between market cycles. */
final class WalletCommands
{
    public static function validate(string $command,array $args):void
    {
        if (($args['mode']??null)==='live' && in_array($command,['wallets.options','wallets.job','wallets.reset'],true)) {
            if (!preg_match('/^[a-f0-9-]{36}$/Di',$args['account']??'') || !preg_match('/^[a-f0-9]{32}$/D',$args['request']??'')
                || !empty($args['simulation']) || (isset($args['source']) && $args['source']!==$args['account'])) { throw new RuntimeException('invalid_arguments'); }
            if ($command==='wallets.reset' && ($args['confirm']??false)!==true) { throw new RuntimeException('confirmation_required'); }
            return;
        }
        if (($args['mode']??null)!=='paper' || !preg_match('/^[A-Za-z0-9_-]{1,96}$/D',$args['account']??'')
            || (!(in_array($command,['wallets.options','wallets.job'],true) && ($args['simulation']??'')==='') && !preg_match('/^[a-f0-9-]{36}$/Di',$args['simulation']??''))
            || !preg_match('/^[a-f0-9]{32}$/D',$args['request']??'')) { throw new RuntimeException('invalid_arguments'); }
        if (in_array($command,['wallets.deposit','wallets.reset'],true) && ($args['confirm']??false)!==true) {
            throw new RuntimeException('confirmation_required');
        }
        if ($command==='wallets.deposit') {
            if (!is_string($args['amount']??null) || !preg_match('/^[0-9]{1,35}(?:\.[0-9]{1,24})?$/D',$args['amount'])
                || Decimal::cmp($args['amount'],'0')<=0 || !preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}$/D',$args['currency']??'')) {
                throw new RuntimeException('invalid_arguments');
            }
        }
        if ($command==='wallets.reset' && !preg_match('/^[a-f0-9-]{36}$/Di',$args['source']??'')) { throw new RuntimeException('invalid_arguments'); }
    }
    /** Resolve only identities already bound by the live runtime; never create accounts here. */
    public static function sources(Config $config,string $exchange):array
    {
        if (!is_file($config->dataDir.'/client.sqlite')) { return []; }
        $bindingFile=$config->dataDir.'/exchange-account-bindings.json';
        $bindings=is_file($bindingFile)?json_decode(file_get_contents($bindingFile),true,32,JSON_THROW_ON_ERROR):[];
        $allowed=[];
        foreach ($config->exchange['accounts'] as $account) {
            if (isset($account['account_id'])) { $allowed[]=$account['account_id'];continue; }
            $refs=array_intersect_key($account,array_flip(['exchange','api_key_env','api_key_file','uid_env','uid_file']));
            ksort($refs);$key=hash('sha256',json_encode($refs,JSON_THROW_ON_ERROR));
            if (isset($bindings[$key])) { $allowed[]=$bindings[$key]; }
        }
        $database=new Database($config->dataDir.'/client.sqlite',readOnly:true);
        $q=$database->pdo()->prepare('SELECT id,label,exchange FROM exchange_accounts WHERE exchange=? ORDER BY label,id');
        $q->execute([$exchange]);
        return array_values(array_filter($q->fetchAll(),fn($row)=>in_array($row['id'],$allowed,true)));
    }
    public static function enqueue(string $directory,string $command,array $args,?callable $refresh=null,?string $dataDir=null):array
    {
        self::validate($command,$args);$request=$args['request'];
        $result=$directory.'/wallet-result-'.$request.'.json';
        $reply=is_file($result)?json_decode(file_get_contents($result),true,64,JSON_THROW_ON_ERROR):null;
        $reply??=$dataDir===null?null:self::receipt($dataDir,$args);
        if ($reply) {
            if (($reply['_scope']??null)!==$args['simulation'] || ($command!=='wallets.job' && ($reply['_intent']??null)!==self::intent($command,$args))) {
                throw new RuntimeException('invalid_arguments');
            }
            return array_diff_key($reply,['_scope'=>true,'_intent'=>true]);
        }
        $file=$directory.'/wallet-request.json';
        if ($command==='wallets.job') {
            if (!is_file($file)) { throw new RuntimeException('wallet_unavailable'); }
            $pending=json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
            if ($pending['args']['request']!==$request || $pending['args']['account']!==$args['account']
                || $pending['args']['simulation']!==$args['simulation']) { throw new RuntimeException('wallet_unavailable'); }
            return ['pending'=>true];
        }
        if (is_file($file)) {
            $pending=json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
            if ($pending['command']===$command && $pending['args']===$args) { return ['pending'=>true]; }
            throw new RuntimeException('wallet_busy');
        }
        $at=(int)floor(microtime(true)*1000);
        if ($command==='wallets.reset') { $refresh($args['source']); }
        // Keep results bounded; a stale browser never silently submits an operation again.
        $results=glob($directory.'/wallet-result-*.json')?:[];
        if (count($results)>32) { foreach (array_slice($results,0,count($results)-32) as $old) { @unlink($old); } }
        Paths::atomicJson($file,['command'=>$command,'args'=>$args,'at_ms'=>$at,'expires_ms'=>$at+300000]);
        return ['pending'=>true];
    }
    public static function receipt(string $directory,array $args):?array
    {
        $path=$directory.'/paper/paper.sqlite';
        if (!is_file($path)) { return null; }
        $db=new \PDO('sqlite:'.$path,null,null,[\PDO::SQLITE_ATTR_OPEN_FLAGS=>\PDO::SQLITE_OPEN_READONLY]);
        $db->exec('PRAGMA busy_timeout=0');
        if (!$db->query("SELECT 1 FROM sqlite_master WHERE name='wallet_receipts'")->fetchColumn()) { return null; }
        $q=$db->prepare('SELECT result FROM wallet_receipts WHERE run_id=? AND request_id=?');$q->execute([$args['account'],$args['request']]);
        $raw=$q->fetchColumn();
        if ($raw===false) { return null; }
        $reply=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if (($reply['_scope']??null)!==$args['simulation']) { throw new RuntimeException('invalid_arguments'); }
        return $reply;
    }
    private static function intent(string $command,array $args):string
    {
        ksort($args);return hash('sha256',json_encode([$command,$args],JSON_THROW_ON_ERROR));
    }
    /** Called exclusively by the worker holding this run's live lock. */
    public static function process(string $directory,Config $config,Store $store,object $feed,?callable $alive=null):?string
    {
        $file=$directory.'/wallet-request.json';clearstatcache(true,$file);
        if (!is_file($file)) { return null; }
        $request=json_decode(file_get_contents($file),true,64,JSON_THROW_ON_ERROR);
        $args=$request['args'];$command=$request['command'];$now=(int)floor(microtime(true)*1000);$reset=false;
        try {
            self::validate($command,$args);
            if ($args['account']!==$config->paperTrading['run_id']) { throw new RuntimeException('Wrong paper account.'); }
            if ($now>$request['expires_ms'] && !(isset($request['event']) && self::receipt($config->dataDir,$args)!==null)) { throw new RuntimeException('Wallet request expired. Existing paper data was preserved.'); }
            $run=$store->activeRun($args['account']);
            if (isset($request['event'])) {
                $result=$store->wallet($args['account'],$args['simulation'],$args['request'],$request['event']);
                $reset=$request['event']['type']==='wallet_sync';
            } else {
                if ($command!=='wallets.options' && $run['simulation_uuid']!==$args['simulation']) { throw new RuntimeException('Paper simulation changed. Reload Wallets.'); }
                if ($command==='wallets.options') {
                    $sources=self::sources($config,$run['config']['execution_exchange']);
                    $result=['complete'=>true,'simulation'=>$run['simulation_uuid'],'currencies'=>$feed->walletCurrencies(),'sources'=>$sources];
                } else {
                    if ($command==='wallets.deposit') {
                        if (!in_array($args['currency'],$feed->walletCurrencies(),true)) { throw new RuntimeException('Currency is unavailable on this exchange.'); }
                        $rates=$feed->depositRates($args['currency'],$run['config']['markets'],$request['at_ms']);
                        $event=['type'=>'wallet_deposit','currency'=>$args['currency'],'amount'=>$args['amount'],
                            'deposited_at_ms'=>$request['at_ms'],'rates'=>$rates];
                    } elseif ($command==='wallets.reset') {
                        $snapshot=WalletSnapshot::read($config->dataDir,$run['config'],$args['source'],$request['at_ms'],$now);
                        if ($snapshot===null) { return 'wallet_wait'; }
                        $event=['type'=>'wallet_sync','snapshot'=>$snapshot];$reset=true;
                    } else { throw new RuntimeException('Invalid wallet action.'); }
                    if ($alive && !$alive()) { throw new RuntimeException('Paper worker stopped before the wallet change.'); }
                    $event+=['time_ms'=>max($run['state']['time_ms'],(int)floor(microtime(true)*1000)),
                        'id'=>'wallet-'.$args['request'],'engine'=>TwoOrderEngine::VERSION];
                    $event['_intent']=self::intent($command,$args);
                    $request['event']=$event;Paths::atomicJson($file,$request);
                    $result=$store->wallet($args['account'],$args['simulation'],$args['request'],$event);
                }
            }
        } catch (\Throwable $error) {
            $result=['complete'=>true,'error'=>get_class($error)===RuntimeException::class?$error->getMessage():
                'Wallet action failed. Existing paper data was preserved. Check exchange connectivity and try again.'];
        }
        $result+=['_scope'=>$args['simulation'],'_intent'=>self::intent($command,$args)];
        Paths::atomicJson($directory.'/wallet-result-'.$args['request'].'.json',$result);
        unlink($file);@unlink($directory.'/operations.json');touch($directory.'/sample');
        return !isset($result['error']) && $reset?'wallet_reset':null;
    }
}

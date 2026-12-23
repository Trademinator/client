<?php
declare(strict_types=1);
namespace Trademinator\Client\M2;

use RuntimeException;
use Trademinator\Client\M1\Paths;

/** Durable, instance-bound policy snapshots. Only a newer authenticated snapshot can lift a hold. */
final class Emergency
{
    public const CANCEL = ['CANCEL_MANAGED_ORDERS','CANCEL_MARKET_ORDERS','CANCEL_EXCHANGE_ORDERS','DELIST_MARKET'];
    private const ACTIONS = [...self::CANCEL,'SUSPEND_TRADING','SUSPEND_ACCOUNT','CLOSE_ACCOUNT','FREEZE_CREDITS',
        'SUSPEND_MARKET','SUSPEND_EXCHANGE','INVALIDATE_INTELLIGENCE','SUSPEND_RENEWALS','REQUIRE_TERMS_ACCEPTANCE',
        'REQUIRE_PAYMENT_REVIEW','REVOKE_MARKET_OWNERSHIP','REQUIRE_CLIENT_UPDATE','REQUIRE_RECONCILIATION',
        'ENTER_MAINTENANCE','INVALIDATE_CACHE','SUSPEND_INSTANCE'];

    public static function read(string $dir):array
    {
        $file=CommercialState::directory($dir).'/emergency.json';
        $state=CommercialState::read($file);
        if (is_file($file) && (!isset($state['revision']) || !is_array($state['rules']??null))) {
            throw new RuntimeException('Invalid emergency state.');
        }
        return $state+['revision'=>0,'rules'=>[],'progress'=>[],'sent'=>[],'done'=>[]];
    }

    private static function update(string $dir, callable $change):void
    {
        $root=CommercialState::directory($dir);
        if (is_link($root.'/emergency.lock')) { throw new RuntimeException('Invalid policy lock.'); }
        $lock=fopen($root.'/emergency.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock policy.'); }
        try {
            $before=self::read($dir);
            $after=$change($before);
            if ($after!==$before) { Paths::atomicJson($root.'/emergency.json',$after); }
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    public static function resetContext(string $dir):void
    {
        self::update($dir,static fn(array $state):array=>['revision'=>0,'rules'=>[],'progress'=>[],'sent'=>[],'done'=>[]]);
    }

    public static function receive(string $dir,int $http,array $body):void
    {
        $meta=$body['meta']??[];
        if (!is_array($meta) || (isset($meta['http_status']) && $meta['http_status']!==$http)
            || (is_int($body['status']??null) && $body['status']!==$http)
            || ($http===200 && isset($body['error']))) {
            throw new RuntimeException('Conflicting Server status.');
        }
        if (!array_key_exists('instructions',$meta) || $http===401) { return; }
        if (($meta['http_status']??null)!==$http) { throw new RuntimeException('Missing instruction status.'); }
        if (($meta['instance_id']??null)!==CommercialState::instance($dir) || !is_int($meta['revision']??null)
            || $meta['revision']<1 || !is_array($meta['instructions']) || !array_is_list($meta['instructions'])) {
            throw new RuntimeException('Invalid emergency envelope.');
        }
        $rules=[];
        foreach ($meta['instructions'] as $r) {
            if (!is_array($r) || (isset($r['exchange']) && !is_string($r['exchange']))
                || (isset($r['symbol']) && !is_string($r['symbol']))) { throw new RuntimeException('Malformed instruction.'); }
            $action=$r['action']??'';
            if (!in_array($action,self::ACTIONS,true) || !is_string($r['id']??null)
                || !preg_match('/^[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D',$r['id'])
                || !is_string($r['reason']??null) || !preg_match('/^[A-Z0-9_]{1,80}$/D',$r['reason'])
                || isset($rules[$r['id']])) { throw new RuntimeException('Invalid Server instruction.'); }
            $pair=in_array($action,['CANCEL_MARKET_ORDERS','DELIST_MARKET','SUSPEND_MARKET','REVOKE_MARKET_OWNERSHIP'],true);
            $exchange=$pair || in_array($action,['CANCEL_EXCHANGE_ORDERS','SUSPEND_EXCHANGE'],true);
            if (($exchange ? !preg_match('/^[a-z][a-z0-9]{1,40}$/D',$r['exchange']??'') : isset($r['exchange']))
                || ($pair ? !preg_match('~^[A-Z0-9._-]{1,32}/[A-Z0-9._-]{1,32}$~D',$r['symbol']??'') : isset($r['symbol']))) {
                throw new RuntimeException('Invalid instruction scope.');
            }
            $rules[$r['id']]=array_intersect_key($r,array_flip(['id','reason','action','exchange','symbol']));
        }
        self::update($dir,static function(array $state)use($rules,$meta,$http,$dir):array {
            if ($meta['revision']<$state['revision']) { throw new RuntimeException('Obsolete emergency revision.'); }
            if ($http!==200) { $rules+=$state['rules']; }
            foreach ($rules as $id=>$rule) {
                if (isset($state['rules'][$id]) && $state['rules'][$id]!=$rule) { throw new RuntimeException('Instruction identity changed.'); }
                if (isset($state['completed'][$id]) && in_array($rule['action'],self::CANCEL,true)) { $state['progress'][$id]='COMPLETED'; }
            }
            foreach ($state['rules'] as $id=>$old) {
                if (in_array($old['action'],self::CANCEL,true) && ($state['progress'][$id]??'')!=='COMPLETED') { $rules[$id]=$old; }
            }
            if ($state['rules']!==$rules) {
                Paths::atomicJson(CommercialState::directory($dir).'/snapshot.json',[]);
            }
            $state['revision']=$meta['revision'];$state['rules']=$rules;
            foreach (['progress','sent','done'] as $field) { $state[$field]=array_intersect_key($state[$field],$rules); }
            foreach ($rules as $id=>$rule) {
                $state['progress'][$id]??=in_array($rule['action'],self::CANCEL,true)?'DELIVERED':'COMPLETED';
            }
            return $state;
        });
    }

    public static function matches(array $r,array $market):bool
    {
        return (!isset($r['exchange']) || $r['exchange']===$market['exchange'])
            && (!isset($r['symbol']) || $r['symbol']===$market['symbol']);
    }

    public static function blocked(string $dir,array $market):bool
    {
        foreach (self::read($dir)['rules'] as $r) {
            if (self::matches($r,$market) && !in_array($r['action'],['FREEZE_CREDITS','SUSPEND_RENEWALS','REQUIRE_PAYMENT_REVIEW'],true)) { return true; }
        }
        return false;
    }

    public static function progress(string $dir,string $id,string $status,?string $marketId=null):void
    {
        self::update($dir,static function(array $s)use($id,$status,$marketId):array {
            if (isset($s['rules'][$id]) && ($s['progress'][$id]??'')!=='COMPLETED') {
                $s['progress'][$id]=$status;
                if ($status==='COMPLETED') {
                    $s['completed'][$id]=true;
                    $s['completed']=array_slice($s['completed'],-1024,null,true);
                }
                if ($marketId!==null) { $s['done'][$id][$marketId]=true; }
            }
            return $s;
        });
    }

    public static function confirm(string $dir,string $id,string $status):void
    {
        self::update($dir,static function(array $s)use($id,$status):array {
            if (isset($s['rules'][$id])) { $s['sent'][$id]=$status; }
            return $s;
        });
    }
}

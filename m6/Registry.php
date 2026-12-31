<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use InvalidArgumentException;
use RuntimeException;

/** Canonical vocabulary. Only registered commands can cross the UI boundary.
 * The local OS-authenticated control socket retains its legacy commands separately.
 */
final class Registry
{
    private const FILTERS = ['severity','exchange','market','event','search','limit'];
    private const COMMANDS = [
        'operators.list'       => ['read', [], 'operators'],
        'operators.pair'       => ['reauth', ['confirm'], 'pairing'],
        'operators.approve'    => ['reauth', ['pairing','identity','label','policy','confirm'], 'operator'],
        'operators.update'     => ['reauth', ['identity','revision','label','policy','confirm'], 'operator'],
        'operators.revoke'     => ['reauth', ['identity','revision','confirm'], 'ack'],
        'operators.audit'      => ['read', ['identity','warnings'], 'events'],
        'operators.targets'    => ['read', ['identity','revision'], 'targets'],
        'operators.report'     => ['read', ['identity','revision','report','filters'], 'report'],
        'operators.context'    => ['read', ['identity','revision'], 'context'],
        'operators.context.set'=> ['reauth', ['identity','revision','context','confirm'], 'context'],
        'hello'                => ['public', ['locale'], 'catalog'],
        'auth.login'           => ['public', ['password','code','remember'], 'session'],
        'auth.resume'          => ['public', ['token'], 'session'],
        'auth.logout'          => ['read', [], 'ack'],
        'auth.reauthenticate'  => ['read', ['password','code'], 'session'],
        'auth.sessions'        => ['read', [], 'sessions'],
        'auth.revoke'          => ['reauth', ['id','confirm'], 'ack'],
        'commands'             => ['read', [], 'commands'],
        'credits'              => ['read', [], 'credits'],
        'fallback'             => ['reauth', ['market'], 'ack'],
        'priority'             => ['reauth', ['markets'], 'ack'],
        'status'               => ['read', [], 'status'],
        'news.status'          => ['read', [], 'status'],
        'news.configure'       => ['reauth', ['mode','subscription','value','confirm'], 'ack'],
        'backup.cpu'           => ['read', [], 'status'],
        'backup.configure'     => ['reauth', ['percent'], 'ack'],
        'chart.read'           => ['read',['mode','account','symbol','before','count','part'],'status'],
        'chart.preferences'    => ['read',['key','value'],'status'],
        'wallets.options'      => ['read',['mode','account','simulation','request'],'status'],
        'wallets.job'          => ['read',['mode','account','simulation','request'],'status'],
        'wallets.deposit'      => ['reauth',['mode','account','simulation','request','currency','amount','confirm'],'ack'],
        'wallets.reset'        => ['critical',['mode','account','simulation','request','source','confirm'],'ack'],
        'wallets.activity'     => ['read',['mode','account','simulation'],'status'],
        'orders.scopes'        => ['read',[],'status'],
        'orders.estimate'      => ['read',['mode','account','simulation','symbol','quantity','order'],'status'],
        'sales.read'           => ['read',['mode','account','simulation','symbol'],'status'],
        'orders.history'       => ['read',['mode','account','simulation','symbol','page','order','from','to','view','cursor','count','search','market','role','side','state'],'status'],
        'performance.read'     => ['read',['mode','account','simulation','exchange','symbol','asset','base','quote','role','model',
            'currency','from','to','compareFrom','compareTo','timezone','resolution'],'status'],
        'reviews.account'      => ['read', ['account','page'], 'status'],
        'reviews.preview'      => ['read', ['account','csv'], 'preview'],
        'reviews.import'       => ['critical', ['account','csv','remove','confirm'], 'ack'],
        'reviews.action'       => ['critical', ['account','action','ticket','tickets','reason','confirm'], 'ack'],
        'operations.snapshot'  => ['read', [], 'status'],
        'market.detail'        => ['read', ['market'], 'status'],
        'market.evaluate'      => ['reauth', ['exchange','symbol','mode','account','confirm'], 'ack'],
        'intelligence.refresh' => ['read', ['market'], 'ack'],
        'market.refresh'       => ['read', [], 'ack'],
        'instances.list'       => ['read', [], 'instances'],
        'activity.history'     => ['read', self::FILTERS, 'events'],
        'activity.subscribe'   => ['read', self::FILTERS, 'stream'],
        'activity.unsubscribe' => ['read', [], 'ack'],
    ];
    private const LOCAL = ['credits','fallback','priority','commands','status','instances.list','activity.history'];

    public static function describe(): array
    {
        $items = [];
        foreach (self::COMMANDS as $name => [$level, $args, $result]) {
            $items[$name] = [
                'parameters' => $args, 'permission' => $level === 'public' ? 'public' : 'administrator',
                'confirmation' => $level === 'public' ? 'none' : $level, 'result' => $result,
                'help_key' => 'command.'.str_replace('.', '_', $name),
                'interfaces' => in_array($name, self::LOCAL, true) ? ['web','cli'] : ['web'],
            ];
        }
        return $items;
    }

    /** Shared descriptive inventory. Does not register or enable any command. */
    public static function capabilities(): array
    {
        return Capabilities::catalogue();
    }

    public static function validate(string $command, array $args, string $interface): string
    {
        if (!isset(self::COMMANDS[$command]) || !in_array($interface, ['web','cli'], true)
            || ($interface === 'cli' && !in_array($command, self::LOCAL, true))) {
            throw new RuntimeException('unknown_command');
        }
        [$level, $allowed] = self::COMMANDS[$command];
        if (array_diff(array_keys($args), $allowed)) { throw new InvalidArgumentException('invalid_arguments'); }
        foreach ($args as $key => $value) {
            $valid = match ($key) {
                'policy','filters','context' => str_starts_with($command,'operators.') && is_array($value)
                    && strlen(json_encode($value,JSON_THROW_ON_ERROR))<=8192,
                'revision' => is_int($value) && $value>=1,
                'warnings' => is_bool($value),
                'view' => $value==='list',
                'cursor' => is_string($value) && strlen($value)<=1024,
                'part' => in_array($value,['preview','candles','indicators'],true),
                'before' => is_int($value) && $value>=0 && $value<=(int)(microtime(true)*1000)+1,
                'count' => is_int($value) && $value>=1 && $value<=300,
                'value' => is_string($value) && strlen($value)<=2048,
                'amount','quantity' => is_string($value) && preg_match('/^[0-9]{1,35}(?:\.[0-9]{1,24})?$/D',$value),
                'order' => is_string($value) && strlen($value)<=512,
                'page' => is_int($value) && $value>=0 && $value<=10000,
                'csv' => is_string($value) && strlen($value)<=12000 && !preg_match('/[\x00-\x09\x0b\x0c\x0e-\x1f]/',$value),
                'tickets' => is_array($value) && array_is_list($value) && count($value)>=1 && count($value)<=100
                    && ($args['action']??null)==='confirm' && !array_key_exists('ticket',$args)
                    && !array_filter($value,static fn($v)=>!is_string($v) || !preg_match('/^[a-f0-9]{64}$/D',$v))
                    && count(array_unique($value))===count($value),
                'reason' => is_string($value) && strlen($value)<=512 && preg_match('/[[:cntrl:]]/u',$value)===0,
                'limit' => is_int($value),
                'remember', 'confirm', 'remove' => is_bool($value),
                default => is_string($value) && strlen($value) <= ($key === 'markets' ? 8192 : ($key === 'password' ? 1024 : 128)),
            };
            if (!$valid) { throw new InvalidArgumentException('invalid_arguments'); }
        }
        return $level;
    }

    /** Single expansion. A placeholder is a value, never an executable. */
    public static function expand(string $name, array $args, array $aliases): array
    {
        if (!isset($aliases[$name])) { return [$name, $args]; }
        $rule = $aliases[$name];
        $expanded = [];
        foreach ($rule['args'] ?? [] as $key => $value) {
            if (is_string($value) && str_starts_with($value, '$')) {
                $param = substr($value, 1);
                if (!array_key_exists($param, $args)) { throw new InvalidArgumentException('missing_argument'); }
                $value = $args[$param];
            }
            $expanded[$key] = $value;
        }
        return [$rule['command'], $expanded];
    }

    public static function aliases(mixed $rules): array
    {
        if (!is_array($rules) || count($rules) > 100) { throw new InvalidArgumentException('Invalid command_aliases.'); }
        foreach ($rules as $name => $rule) {
            if (!is_string($name) || !preg_match('/^[a-z][a-z0-9_-]{0,47}$/D', $name)
                || isset(self::COMMANDS[$name]) || !is_array($rule) || array_diff(array_keys($rule), ['command','args'])
                || !in_array($rule['command'] ?? null, self::LOCAL, true)
                || !is_array($rule['args'] ?? []) || array_diff(array_keys($rule['args'] ?? []), self::COMMANDS[$rule['command']][1])) {
                throw new InvalidArgumentException('Invalid internal command alias.');
            }
            foreach ($rule['args'] ?? [] as $value) {
                if ((!is_string($value) && !is_int($value)) || strlen((string)$value) > 128) {
                    throw new InvalidArgumentException('Invalid command alias value.');
                }
            }
        }
        return $rules;
    }
}

<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use Trademinator\Client\M2\Intelligence;
use Trademinator\Client\M4\Server;

/** Reuse M2's validated current, fresh production signal contract. */
final class ServerSignal
{
    private readonly Closure $clock;
    public function __construct(private readonly string $subscription,private readonly string $period,
        private readonly Closure $fetch,?Closure $clock=null)
    {
        $this->clock=$clock??static fn():int=>(int)floor(microtime(true)*1000);
    }
    public static function fromServer(Server $server,string $subscription,string $period):self
    {
        return new self($subscription,$period,static fn(string $id):array=>$server->request($id,'market'));
    }
    public function __invoke(array $market):array
    {
        $answer=($this->fetch)($this->subscription);
        $valid=Intelligence::validate($answer,$this->subscription,$this->period,($this->clock)(),
            exchange:$market['exchange'],symbol:$market['symbol']);
        return ['eligible'=>$valid['eligible'],'action'=>$valid['action'],
            'expires_at_ms'=>$valid['signal']['expires_at_ms']??null,'evidence'=>$valid];
    }
}

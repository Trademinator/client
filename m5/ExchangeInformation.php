<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Closure;
use RuntimeException;
use Trademinator\Client\M4\Server;

/** Authenticated Server exchange metadata. Never consults an exchange directly. */
final class ExchangeInformation
{
    private ?array $entries=null;
    private int $until=0;
    private readonly Closure $clock;

    public function __construct(private readonly Closure $fetch,?Closure $clock=null)
    {
        $this->clock=$clock??static fn():int=>time();
    }

    public static function fromServer(Server $server):self
    {
        return new self(static fn():array=>$server->request('','exchanges'));
    }

    public function validUntil():int { return $this->entries===null?0:$this->until; }

    public function fees(string $exchange,string $symbol):array
    {
        $now=($this->clock)();
        if ($this->entries===null || $now >= $this->until) {
            // Do not reuse expired evidence if the refresh fails.
            $this->entries=null;
            $data=($this->fetch)();
            if (($data['api_version']??null)!==1 || !is_array($data['exchanges']??null)
                || !array_is_list($data['exchanges']) || count($data['exchanges'])>10000) {
                throw new RuntimeException('Invalid Server exchange information contract.');
            }
            $entries=[];
            foreach ($data['exchanges'] as $entry) {
                $class=$entry['class']??null;
                if (!is_string($class) || !preg_match('/^[a-z][a-z0-9]{1,40}$/D',$class)
                    || array_key_exists($class,$entries) || !array_key_exists('fees',$entry)) {
                    throw new RuntimeException('Invalid or duplicate Server exchange class.');
                }
                $entries[$class]=$entry['fees'];
            }
            $this->entries=$entries;$this->until=$now+300;
        }
        $fees=$this->entries[$exchange]??null;
        if (!is_array($fees) || ($fees['scope']??null)!=='spot' || ($fees['percentage']??null)!==true
            || !is_string($fees['source']??null) || !filter_var($fees['source'],FILTER_VALIDATE_URL)
            || parse_url($fees['source'],PHP_URL_SCHEME)!=='https'
            || !is_string($fees['reviewed_at']??null) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$fees['reviewed_at'])
            || !checkdate((int)substr($fees['reviewed_at'],5,2),(int)substr($fees['reviewed_at'],8,2),(int)substr($fees['reviewed_at'],0,4))
            || $fees['reviewed_at']>gmdate('Y-m-d',$now)) {
            throw new RuntimeException('No applicable reviewed Server spot fee evidence.');
        }
        $out=['percentage'=>true];
        foreach (['maker','taker'] as $kind) {
            $value=$fees['published_'.$kind.'_ceiling']??null;
            if ($value===null) { continue; }
            if (!is_string($value) || !preg_match('/^0(?:\.\d{1,24})?$/D',$value)) {
                throw new RuntimeException('Invalid Server fee ceiling.');
            }
            $out[$kind]=$value;
        }
        if (!isset($out['taker'])) { throw new RuntimeException('Server taker ceiling unavailable.'); }
        $side=$fees['fee_side']??null;$quotes=$fees['fee_side_quote_currencies']??[];
        if (in_array($side,['base','quote','get','give'],true) && is_array($quotes)
            && in_array(explode('/',$symbol)[1]??null,$quotes,true)) { $out['feeSide']=$side; }
        return $out;
    }
}

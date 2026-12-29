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

    private static function reviewed(mixed $e,int $now):bool
    {
        return is_array($e) && ($e['scope']??null)==='spot' && ($e['percentage']??null)===true
            && is_string($e['source']??null) && filter_var($e['source'],FILTER_VALIDATE_URL)
            && parse_url($e['source'],PHP_URL_SCHEME)==='https'
            && is_string($e['reviewed_at']??null) && preg_match('/^\d{4}-\d{2}-\d{2}$/D',$e['reviewed_at'])
            && checkdate((int)substr($e['reviewed_at'],5,2),(int)substr($e['reviewed_at'],8,2),(int)substr($e['reviewed_at'],0,4))
            && $e['reviewed_at']<=gmdate('Y-m-d',$now);
    }

    private function entry(string $exchange):array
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
                if (!is_array($entry)) { throw new RuntimeException('Invalid Server exchange information entry.'); }
                $class=$entry['class']??null;
                if (!is_string($class) || !preg_match('/^[a-z][a-z0-9]{1,40}$/D',$class)
                    || array_key_exists($class,$entries) || !array_key_exists('fees',$entry)) {
                    throw new RuntimeException('Invalid or duplicate Server exchange class.');
                }
                $entries[$class]=$entry;
            }
            $this->entries=$entries;$this->until=$now+300;
        }
        return $this->entries[$exchange]??[];
    }

    public function paperMinimum(string $exchange):?array
    {
        $rule=$this->entry($exchange)['paper_spot_minimum']??null;
        if($rule===null){return null;}
        $date=$rule['reviewed_at']??null;
        if(!is_array($rule) || ($rule['usage']??null)!=='paper_only' || ($rule['scope']??null)!=='spot_limit'
            || !is_string($date) || !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date)
            || !checkdate((int)substr($date,5,2),(int)substr($date,8,2),(int)substr($date,0,4))
            || $date>gmdate('Y-m-d',($this->clock)()) || !is_string($rule['source']??null)
            || !filter_var($rule['source'],FILTER_VALIDATE_URL) || parse_url($rule['source'],PHP_URL_SCHEME)!=='https'){
            throw new RuntimeException('Invalid Server spot minimum evidence.');
        }
        return $rule;
    }

    public function fees(string $exchange,string $symbol,bool $paper=false):array
    {
        $entry=$this->entry($exchange);
        $now=($this->clock)();
        $fees=$entry['fees']??null;
        $out=[];
        if ($fees!==null) {
            if (!self::reviewed($fees,$now)) { throw new RuntimeException('No applicable reviewed Server spot fee evidence.'); }
            $out['percentage']=true;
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
        }

        // An independent, exact-symbol convention can fill the denomination gap
        // without manufacturing a maker or taker rate or changing training fees.
        $paperConvention=$paper && isset($entry['paper_spot_fee_convention']);
        $convention=$paperConvention?$entry['paper_spot_fee_convention']:($entry['spot_fee_convention']??null);
        if ($convention!==null) {
            $symbols=$convention['symbols']??null;
            $side=$convention['fee_side']??null;
            $source=$convention['additional_source']??null;
            if (!self::reviewed($convention,$now) || ($convention['evidence_status']??null)!==($paperConvention?'simulation_assumption':'documented_examples')
                || ($paperConvention && ($convention['usage']??null)!=='paper_only')
                || !is_array($symbols) || !array_is_list($symbols) || $symbols===[]
                || array_filter($symbols,static fn($s)=>!is_string($s)||!preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}\/[A-Z0-9][A-Z0-9._-]{0,31}$/D',$s))!==[]
                || count(array_unique($symbols))!==count($symbols)
                || !in_array($side,['base','quote','get','give'],true)
                || !is_string($source) || !filter_var($source,FILTER_VALIDATE_URL) || parse_url($source,PHP_URL_SCHEME)!=='https') {
                throw new RuntimeException('Invalid Server spot fee convention.');
            }
            if (in_array($symbol,$symbols,true)) {
                if (isset($out['feeSide']) && $out['feeSide']!==$side) { throw new RuntimeException('Conflicting Server fee denominations.'); }
                $out['percentage']=true;
                $out['feeSide']=$side;
                $out['fee_side_evidence']=$paperConvention?'simulation_assumption':'documented_examples';
            }
        }
        if ($out===[]) { throw new RuntimeException('No applicable reviewed Server spot fee evidence.'); }
        return $out;
    }
}

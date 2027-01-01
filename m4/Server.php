<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use Trademinator\Client\M1\Config;
use Trademinator\Client\M2\Credentials;

final class Server
{
    private string $key;
    private readonly ?ServerRequestGate $gate;

    public function __construct(private readonly Config $config, private readonly ?\Closure $transport=null)
    {
        if($config->serverUrl==='') { throw new RuntimeException('Set server_url in the Client configuration.'); }
        $this->key=Credentials::read($config->serverApiKeyEnv,$config->serverApiKeyFile);
        \Trademinator\Client\M1\EventRecord::hideSecret($this->key);
        $this->gate=$transport===null?new ServerRequestGate($config->dataDir.'/runtime',hash('sha256',$config->serverUrl."\0".$this->key)):null;
    }

    public function newsQueue():?\Trademinator\Client\M2\NewsQueue
    {
        return \Trademinator\Client\M2\NewsQueue::optional($this->config->dataDir);
    }

    public function hypothetical(string $subscription,array $body,int $until):array
    {
        while ((int)floor(microtime(true)*1000)<$until) {
            try { return $this->request($subscription,'replay/hypothetical',$body,[],true); }
            catch (RequestDeferred $delay) { usleep(min(250,$delay->retryAfterMs)*1000); }
        }
        return [];
    }

    public function forecast(array $input,array $forecast):void
    {
        $ctx=$input['backup_context']??[];
        if ($this->transport || !isset($ctx['winner']['epoch'],$ctx['calibration_scope'],$ctx['candles'],$ctx['local_atr'],$ctx['period_ms'])) { return; }
        try {
            $steps=(int)ceil($forecast['horizon']/$ctx['period_ms']);
            \Trademinator\Client\M5\Competition::enqueue($this->config->dataDir,$ctx['calibration_scope'],$ctx['candles'],
                $input['action'],$steps,['epoch'=>$ctx['winner']['epoch'],'price'=>(float)$forecast['projection'],'scale'=>(float)$ctx['local_atr']*sqrt($steps)]);
        } catch (\Throwable) {}
    }

    public function calibration(array $signal,string $exchange,string $symbol,int $remaining):array
    {
        $context=$signal['backup_context']??[];
        if (!isset($context['candles'],$context['period_ms']) || $this->transport!==null) { return $signal; }
        unset($signal['backup_context']['winner']);
        $signal['backup_context']['calibration_scope']=$exchange.'|'.$symbol.'|'.$context['period_ms'];
        try {
            $steps=(int)ceil($remaining/(2*$context['period_ms']));
            $signal['backup_context']['winner']=\Trademinator\Client\M5\Competition::enqueue(
                $this->config->dataDir,$exchange.'|'.$symbol.'|'.$context['period_ms'],$context['candles'],
                $signal['action'],$steps);
            if ($signal['backup_context']['winner']) {
                $signal['backup_context']['candles']=\Trademinator\Client\M5\Competition::trainingRows(
                    $this->config->dataDir,$signal['backup_context']['calibration_scope'],$signal['action'],$steps,$context['candles']);
            }
        } catch (\Throwable) { /* Cache I/O cannot block trading. */ }
        return $signal;
    }

    public function commercial(string $resource = '', ?array $body = null, string $method = 'GET'): array
    {
        return $this->request('', 'commercial'.($resource === '' ? '' : '/'.$resource), $body, $method === 'GET' ? ['instance_id' => \Trademinator\Client\M2\CommercialState::instance($this->config->dataDir)] : [], method: $method);
    }

    public function request(string $subscription,string $resource,?array $body=null,array $query=[],bool $defer=false, string $method='POST'): array
    {
        if ($subscription === '' && preg_match('~^commercial(?:/(?:heartbeat|shutdown|priority|fallback|markets/[a-f0-9-]{36}/(?:claim|state)))?$~D', $resource)) {
            $path = '/api/v1/client/'.$resource;
        } elseif ($subscription === '' && in_array($resource, ['markets', 'risk-factor', 'exchanges', 'exchange-market-rules'], true) && $body === null) {
            $path = '/api/v1/client/'.$resource;
        } elseif (preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/Di',$subscription)
            && in_array($resource,['market','chart','signal-check','replay/history','replay/models','replay/infer','replay/hypothetical'],true)) {
            $path = '/api/v1/client/markets/'.$subscription.($resource === 'market' ? '' : '/'.$resource);
        } else { throw new RuntimeException('Invalid paper Server endpoint.'); }
        if($this->transport!==null) { return ($this->transport)($subscription,$resource,$body,$query); }
        if ($subscription !== '') {
            $authority = \Trademinator\Client\M2\CommercialState::read(\Trademinator\Client\M2\CommercialState::directory($this->config->dataDir).'/snapshot.json');
            $allowed = false;
            foreach ($authority['markets'] ?? [] as $row) {
                if (($row['subscription_id'] ?? null) === $subscription) {
                    $allowed = !\Trademinator\Client\M2\Emergency::blocked($this->config->dataDir,$row) && \Trademinator\Client\M2\CommercialState::permits($authority, $row['exchange'], $row['symbol'], 'intelligence');
                    break;
                }
            }
            if (!$allowed) { throw new ServerRequestFailed(403); }
        }
        // Never hold the gate lock during network I/O or sleep. Live inference
        // defers immediately; discovery may wait only one short pacing interval.
        $deadline=(int)floor(microtime(true)*1000)+2100;
        while(($wait=$this->gate->reserve(in_array($resource,['signal-check','replay/infer','replay/hypothetical'],true)))>0) {
            if($defer || (int)floor(microtime(true)*1000)+$wait>$deadline) { throw new RequestDeferred($wait); }
            usleep($wait*1000);
        }
        $url=$this->config->serverUrl.$path;
        if($query) { $url.='?'.http_build_query($query); }
        $h=curl_init($url);$buffer='';$retryAfter=null;
        curl_setopt_array($h,[CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$this->key,'Accept: application/json','Content-Type: application/json','X-Trademinator-Instance: '.\Trademinator\Client\M2\CommercialState::instance($this->config->dataDir)],
            CURLOPT_TIMEOUT_MS=>$this->config->serverTimeoutMs,CURLOPT_CONNECTTIMEOUT_MS=>$this->config->serverTimeoutMs,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION=>static function($handle,string $line)use(&$retryAfter):int {
                if(strlen($line)<=8192 && strncasecmp($line,'Retry-After:',12)===0) { $retryAfter=trim(substr($line,12)); }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>static function($handle,string $bytes) use(&$buffer): int { if(strlen($buffer)+strlen($bytes)>16777216) { return 0; }$buffer.=$bytes;return strlen($bytes); }]);
        if($body!==null) { curl_setopt($h,CURLOPT_CUSTOMREQUEST,$method);curl_setopt($h,CURLOPT_POSTFIELDS,json_encode($body,JSON_THROW_ON_ERROR)); }
        $ok=curl_exec($h);$status=curl_getinfo($h,CURLINFO_RESPONSE_CODE);curl_close($h);
        if($ok===false) { throw new ServerRequestFailed(0); }
        $decoded = json_decode($buffer, true);
        if (is_array($decoded)) { \Trademinator\Client\M2\Emergency::receive($this->config->dataDir,$status,$decoded); }
        $balance = \Trademinator\Client\M2\CommercialState::balance(is_array($decoded) ? $decoded : []);
        if ($balance !== null) { \Trademinator\Client\M2\CommercialState::recordBalance($this->config->dataDir, $balance); }
        if($status!==200) {
            $now=(int)floor(microtime(true)*1000);
            $delay=$status===429 || $retryAfter!==null?ServerRequestFailed::retryDelayMs($retryAfter,$now):0;
            if($status===429) { $this->gate->cooldown($delay,$now); }
            throw ServerRequestFailed::fromResponse($status,$delay,$decoded);
        }
        return json_decode($buffer,true,512,JSON_THROW_ON_ERROR);
    }

    public function __debugInfo(): array { return ['server'=>$this->config->serverUrl]; }
}

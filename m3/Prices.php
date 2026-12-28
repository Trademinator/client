<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use Throwable;
use React\Promise\PromiseInterface;
use React\Promise\Deferred;
use React\EventLoop\Loop;

use function React\Async\async;
use function React\Async\await;
use function React\Promise\resolve;

/** Estimated deposit basis, explicitly attributed to a historical source and quote currency. */
final class Prices
{
    private array $providers = [];
    private array $created = [];
    private array $loaded = [];
    private array $rates = [];
    private array $estimates = [];
    private array $prepared=[];
    private int $started = 0;
    private int $finished = 0;
    private ?array $request = null;
    private ?PromiseInterface $pending = null;
    private bool $closed = false;
    private const CACHE_LIMIT = 4096;

    public function __construct(private object $receiving, private array $account, private int $timeoutMs, private ?CoinGeckoMappings $mappings = null, private ?object $browser = null, private ?HistoricalCandles $candles = null, private ?ExecutionRates $executions=null)
    {
        $this->providers[] = $receiving;
    }
    public function estimate(string $currency, string $quote, int $timestamp): PromiseInterface
    {
        return async(function () use ($currency, $quote, $timestamp): ?array {
            if ($this->closed) { return null; }
            $this->mappings?->tick();
            $key = $currency.'/'.$quote.':'.$timestamp.':'.($this->mappings?->revision() ?? 0);
            if (array_key_exists($key, $this->estimates)) { return $this->estimates[$key]; }
            $result = $this->lookup($currency, $quote, $timestamp);
            $this->remember($this->estimates, $key, $result);
            return $result;
        })();
    }
    /** Resolve one bounded group in priority order. No lower tier sees resolved points. */
    public function prime(array $points):void
    {
        $server=$this->mappings?->valuation();
        if (!$server || $this->closed) { return; }
        $exchange=$this->receiving->id??'';
        $pending=[];
        foreach ($points as [$base,$quote,$at]) {
            if ($this->closed) { return; }
            $key=$base.'/'.$quote.':'.$at;
            if ($base===$quote || array_key_exists($key,$this->prepared)) { continue; }
            $direct=$this->direct($this->receiving,$base,$quote,$at);
            if ($direct!==null) { $this->remember($this->prepared,$key,$direct); }
            else { $pending[$key]=[$base,$quote,$at]; }
        }
        if (!$pending || !$exchange) { return; }
        $answers=$server->lookup($exchange,$pending,$this->candles);
        $pending=array_diff_key($pending,$answers);
        foreach ($pending as $key=>[$base,$quote,$at]) {
            if ($this->closed) { return; }
            $legs=$this->bridge($this->receiving,$base,$quote,$at);
            if ($legs!==null) { $answers[$key]=$legs; unset($pending[$key]); }
        }
        foreach ($this->account['public_price_exchanges'] as $name) {
            if (!$pending || $this->closed) { break; }
            if ($name===$exchange) { continue; }
            $extra=$server->lookup($name,$pending,$this->candles);
            $answers+=$extra;
            $pending=array_diff_key($pending,$extra);
        }
        foreach ($answers as $key=>$value) { $this->remember($this->prepared,$key,$value); }
    }

    private function load(object $provider):bool
    {
        $id=spl_object_id($provider);
        if (!array_key_exists($id,$this->loaded)) {
            $this->loaded[$id]=false;
            try {
                $this->read($provider->id??'exchange','load_markets',null,null,null,fn()=>$provider->load_markets());
                $this->loaded[$id]=true;
            } catch (Throwable) { return false; }
        }
        return $this->loaded[$id] && !$this->closed;
    }

    private function direct(object $provider,string $base,string $quote,int $at):?array
    {
        $fill=$provider===$this->receiving ? $this->executions?->rate($base,$quote,$at) : null;
        $price=$fill??($this->load($provider)?$this->rate($provider,$base,$quote,$at):null);
        if ($price===null) { return null; }
        return $price+['source'=>($fill?'execution:':'ccxt:').$provider->id,'quote'=>$quote,
            'at_ms'=>$at,'estimated'=>true,'semantics'=>FinancialSemantics::VERSION];
    }

    private function bridge(object $provider,string $currency,string $quote,int $timestamp):?array
    {
        $local=$provider===$this->receiving?$this->executions:null;
        $loaded=$this->load($provider);
        foreach (['USD','USDT','BTC'] as $bridge) {
            if (in_array($bridge,[$currency,$quote],true)) { continue; }
            $b=$local?->rate($bridge,$quote,$timestamp);
            if (!$b && (!$loaded || (!isset($provider->markets[$bridge.'/'.$quote])
                && !isset($provider->markets[$quote.'/'.$bridge])))) { continue; }
            $a=$local?->rate($currency,$bridge,$timestamp)??($loaded?$this->rate($provider,$currency,$bridge,$timestamp):null);
            if (!$a) { continue; }
            $b??=$this->rate($provider,$bridge,$quote,$timestamp);
            if (!$b) { continue; }
            $price=Numbers::decimal(bcmul($a['price'],$b['price'],24));
            if (bccomp($price,'0',24)<=0) { continue; }
            $execution=$a['method']==='execution_vwap'||$b['method']==='execution_vwap';
            return ['price'=>$price,'legs'=>[$a,$b],'requires_confirmation'=>($a['requires_confirmation']||$b['requires_confirmation']),
                'semantics'=>FinancialSemantics::VERSION,'source'=>($execution?'execution:':'ccxt:').$provider->id,
                'quote'=>$quote,'via'=>$bridge,'at_ms'=>$timestamp,'estimated'=>true];
        }
        return null;
    }

    private function lookup(string $currency, string $quote, int $timestamp): ?array
    {
        if ($this->closed) { return null; }
        if ($currency === $quote) {
            return ['price' => '1','source' => 'quote_currency','quote' => $quote,'at_ms' => $timestamp,'estimated' => true];
        }
        $point=$currency.'/'.$quote.':'.$timestamp;
        if (isset($this->prepared[$point])) { return $this->prepared[$point]; }
        // Keep public clients for this snapshot: load their markets once, not for every deposit.
        foreach ($this->account['public_price_exchanges'] as $name) {
            if ($name===($this->receiving->id??null) || isset($this->created[$name])) { continue; }
            $class = '\\ccxt\\async\\'.$name;
            if (!class_exists($class)) { continue; }
            $client = new $class(['enableRateLimit' => true,'timeout' => $this->timeoutMs,'number' => 'strval']);
            $this->providers[] = $client;
            $this->created[$name] = $client;
        }
        foreach ($this->providers as $provider) {
            if ($this->closed) { return null; }
            $price=$this->direct($provider,$currency,$quote,$timestamp)??$this->bridge($provider,$currency,$quote,$timestamp);
            if ($price!==null) { return $price; }
        }
        if ($this->mappings !== null) { await($this->mappings->ready()); }
        $exchange = $this->receiving->id ?? '';
        $id = $this->mappings?->coinId($exchange, $currency, $quote);
        if (!$this->closed && $id !== null) {
            try {
                $browser = $this->browser ?? (new \React\Http\Browser())->withTimeout($this->timeoutMs / 1000);
                $headers = ['Accept' => 'application/json'];
                if (isset($this->account['coingecko_api_key_env'])) {
                    $key = \Trademinator\Client\M2\Credentials::read($this->account['coingecko_api_key_env'], null);
                    \Trademinator\Client\M1\EventRecord::hideSecret($key);
                    $headers['x-cg-demo-api-key'] = $key;
                }
                $date = gmdate('d-m-Y', intdiv($timestamp, 1000));
                $response = $this->read('coingecko', 'fetch_history', $currency.'/'.$quote, '1d', $timestamp,
                    fn () => $browser->get('https://api.coingecko.com/api/v3/coins/'.$id.'/history?date='.$date.'&localization=false', $headers));
                $data = json_decode((string)$response->getBody(), true, 64, JSON_THROW_ON_ERROR);
                $price = Numbers::decimal($data['market_data']['current_price'][strtolower($quote)] ?? null);
                if (!$this->closed && $this->mappings?->coinId($exchange, $currency, $quote) === $id && bccomp($price, '0', 24) > 0) {
                    return ['price' => $price,'source' => 'coingecko:'.$id,'quote' => $quote,'at_ms' => $timestamp,'date' => $date,'estimated' => true,'requires_confirmation'=>true,'method'=>'daily_history','semantics'=>FinancialSemantics::VERSION];
                }
            } catch (Throwable) { /* Operator basis is the final fallback. */ }
        }
        return null;
    }
    private function rate(object $client, string $base, string $quote, int $timestamp): ?array
    {
        if ($base === $quote) { return ['price'=>'1','requires_confirmation'=>false,'method'=>'identity']; }
        foreach ([[$base.'/'.$quote,false],[$quote.'/'.$base,true]] as [$symbol,$inverse]) {
            if ($this->closed) { return null; }
            if (!isset($client->markets[$symbol]) || !($client->has['fetchOHLCV'] ?? false)) { continue; }
            foreach (['1m' => 60000,'1h' => 3600000,'1d' => 86400000] as $period => $width) {
                if ($this->closed) { return null; }
                if (!isset($client->timeframes[$period])) { continue; }
                $start = intdiv($timestamp, $width) * $width;
                $key = spl_object_id($client).':'.$symbol.':'.$period.':'.$start;
                if (!array_key_exists($key, $this->rates)) {
                    $price = null;
                    try {
                        $scope = $this->candles?->scope($client,$symbol,$period,$start,$width);
                        $bars = $this->candles?->read($scope,$start);
                        if ($bars===null && $this->candles?->outside($scope,$start,$width)) { $bars=[]; }
                        if ($bars === null) {
                            $bars = $this->read($client->id ?? 'exchange', 'fetch_ohlcv', $symbol, $period, $start,
                                fn () => $client->fetch_ohlcv($symbol, $period, $start, 2));
                            if (!$this->closed) { $this->candles?->save($scope,$start,$width,$bars); }
                            if (!$this->closed && is_array($bars) && $bars) { $this->candles?->outside($scope,$start,$width,$bars); }
                        }
                        foreach ($bars as $bar) {
                            if ((int)$bar[0] !== $start) { continue; }
                            $p = Numbers::decimal($bar[1]);
                            if (bccomp($p, '0', 24) > 0) { $price = ['price'=>$p,'period'=>$period,'price_time_ms'=>$start,'method'=>'candle_open','requires_confirmation'=>$period==='1d']; break; }
                        }
                    } catch (Throwable) { /* This historical candle remains unavailable. */ }
                    $this->remember($this->rates, $key, $price);
                }
                $price = $this->rates[$key];
                if ($price !== null) { if($inverse){$price['price']=Numbers::decimal(bcdiv('1',$price['price'],24));}$price['inverse']=$inverse;$price['symbol']=$symbol;return $price; }
            }
        }
        return null;
    }
    private function read(string $provider, string $operation, ?string $symbol, ?string $period, ?int $since, callable $call): mixed
    {
        if ($this->closed) { throw new \RuntimeException('Price reader is closed.'); }
        ++$this->started;
        $this->request = ['provider' => preg_match('/^[a-z][a-z0-9]{0,40}$/D', $provider) ? $provider : 'exchange',
            'operation' => $operation, 'symbol' => $symbol, 'period' => $period, 'since_ms' => $since,
            'started_at_ms' => (int)floor(microtime(true) * 1000), 'in_flight' => true];
        try {
            // Bounds the complete async method, including CCXT throttling/market loading.
            $this->pending = $this->bounded(resolve($call()));
            return await($this->pending);
        } finally {
            ++$this->finished;
            $this->request['in_flight'] = false;
            $this->pending = null;
        }
    }
    /** Always settle cancellation and clear its timer, even for non-cancellable adapters. */
    private function bounded(PromiseInterface $source): PromiseInterface
    {
        $done = false;
        $timer = null;
        $result = null;
        $result = new Deferred(function () use ($source, &$done, &$timer, &$result): void {
            if ($done) { return; }
            $done = true;
            if ($timer !== null) { Loop::cancelTimer($timer); }
            $source->cancel();
            $result->reject(new \RuntimeException('Price request cancelled.'));
        });
        $timer = Loop::addTimer($this->timeoutMs / 1000, function () use ($source, &$done, $result): void {
            if ($done) { return; }
            $done = true;
            $source->cancel();
            $result->reject(new \RuntimeException('Historical price request timed out.'));
        });
        $source->then(function ($value) use (&$done, $timer, $result): void {
            if ($done) { return; }
            $done = true;
            Loop::cancelTimer($timer);
            $result->resolve($value);
        }, function (Throwable $error) use (&$done, $timer, $result): void {
            if ($done) { return; }
            $done = true;
            Loop::cancelTimer($timer);
            $result->reject($error);
        });
        return $result->promise();
    }
    private function remember(array &$cache, string $key, mixed $value): void
    {
        if (count($cache) >= self::CACHE_LIMIT) { array_shift($cache); }
        $cache[$key] = $value;
    }
    public function progress(?int $now = null): array
    {
        $result = ['requests_started' => $this->started, 'requests_finished' => $this->finished];
        if ($this->request !== null) {
            $result['request'] = $this->request;
            $result['request']['elapsed_ms'] = max(0, ($now ?? (int)floor(microtime(true) * 1000)) - $this->request['started_at_ms']);
        }
        return $result;
    }
    public function close(): void
    {
        if ($this->closed) { return; }
        $this->closed = true;
        $this->pending?->cancel();
        foreach ($this->created as $provider) {
            try { $provider->close(); } catch (Throwable) { /* Keep the original sync result. */ }
        }
        $this->created = [];
    }
}

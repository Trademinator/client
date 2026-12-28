<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

use RuntimeException;
use function Trademinator\BcMath\bcconv;
use function React\Async\await;
use function React\Promise\Timer\timeout;

/** Public market data only. No exchange API keys and no order/withdrawal methods. */
final class LiveFeed
{
    private object $rest;
    private ?\Trademinator\Client\M5\ShortHistory $short=null;
    public function backupHistory(array $signal,string $symbol,int $period,int $now,int $next):array
    {
        $this->short??=new \Trademinator\Client\M5\ShortHistory($this->rest);
        return $this->short->enrich($signal,$symbol,$period,$now,$next);
    }
    private ?object $ws=null;
    private string $lastTransport='unknown';
    private int $rulesLoadedAt=0;
    private ?string $lastBookWebsocketFailureClass=null;
    private ?\Trademinator\Client\M5\ExchangeInformation $information=null;
    public function __construct(string $exchange,?\Trademinator\Client\M5\ExchangeInformation $information=null)
    {
        if(!preg_match('/^[a-z][a-z0-9]{1,40}$/D',$exchange)) { throw new RuntimeException('Invalid exchange.'); }
        $class='\\ccxt\\'.$exchange;if(!class_exists($class)) { throw new RuntimeException('Exchange unavailable in installed CCXT.'); }
        if($exchange==='ndax') { $class=NdaxRest::class; }
        if($exchange==='poloniex') { $class=PoloniexSpot::class; }
        if($exchange==='coinbase') { $class=CoinbaseSpot::class; }
        $this->information=$information;
        $this->rest=new $class(['enableRateLimit'=>true,'timeout'=>10000,'number'=>'strval']);
        SpotMarketCatalog::configure($this->rest);
        SpotMarketCatalog::load($this->rest);$this->rulesLoadedAt=(int)floor(microtime(true)*1000);
        $pro='\\ccxt\\pro\\'.$exchange;
        // Other Pro book implementations still perform float arithmetic in their indexes.
        // Use exact REST snapshots until their delta paths are qualified.
        if(class_exists($pro) && in_array($exchange,['binance','ndax'],true)) {
            if($exchange==='binance') { $pro=BinancePro::class; }
            if($exchange==='ndax') { $pro=NdaxPro::class; }
            $this->ws=new $pro(['enableRateLimit'=>true,'timeout'=>5000,'newUpdates'=>true,'number'=>'strval']);
            SpotMarketCatalog::configure($this->ws);
            $this->ws->set_markets_from_exchange($this->rest);
        }
    }
    /** Field-qualified conversion: reject missing data, never invent a price or quantity. */
    public static function decimal(mixed $v, string $field='unspecified'): string
    {
        if(!is_string($v) && !is_int($v) && !is_float($v)) {
            throw new RuntimeException('Invalid public numeric field '.$field.'; type='.get_debug_type($v));
        }
        try { return bcconv($v); }
        catch(\Throwable $error) {
            throw new RuntimeException('Invalid public numeric field '.$field.'; type='.get_debug_type($v),0,$error);
        }
    }
    public function market(string $symbol): array
    {
        $m=$this->rest->market($symbol);
        if(($m['spot']??false)!==true || ($m['active']??true)===false) { throw new RuntimeException('Exact active spot pair unavailable on exchange.'); }
        return $m;
    }
    public function rules(string $symbol): array
    {
        $now=(int)floor(microtime(true)*1000);
        if($now-$this->rulesLoadedAt>=60000){
            // Keep the existing freshness deadline and propagate failures. Old metadata
            // must never authorize an evaluation after a failed refresh.
            SpotMarketCatalog::load($this->rest, true);
            if($this->ws!==null) {
                $this->ws->set_markets_from_exchange($this->rest);
            }
            $this->rulesLoadedAt=$now;
        }
        $market=$this->market($symbol);
        $book=(($market['active']??null)!==true || $this->rest->id==='cryptocom')?$this->book($symbol,30000):null;
        return MarketRules::from($market,$this->rest->precisionMode,$this->rest->fees['trading']??[],$this->rest->id,$book,$this->information);
    }
    public function assertPaperRules(string $symbol,array $recorded):void
    {
        MarketRules::assertCompatible($recorded,$this->rules($symbol));
    }
    public function book(string $symbol, ?int $maxAgeMs=null): array
    {
        $this->lastBookWebsocketFailureClass=null;
        if($this->ws!==null && ($this->ws->has['watchOrderBook']??false)) {
            $this->lastTransport='websocket';
            try {
                $book=self::bookArray(await(timeout($this->ws->watch_order_book($symbol,50),5)));
                // An idle WebSocket may return a buffered update from before the checkpoint.
                if ($maxAgeMs!==null && is_int($book['timestamp']??null) && $book['timestamp']>=0
                    && (int)floor(microtime(true)*1000)-$book['timestamp']>$maxAgeMs) {
                    throw new RuntimeException('Buffered WebSocket book is stale.');
                }
                $book['transport']='websocket';
                return $book;
            }
            catch(\Throwable $error) {
                // WebSocket fallback remains unchanged; preserve the exception type
                // only if the subsequent REST attempt also fails.
                $this->lastBookWebsocketFailureClass=get_class($error);
                $this->close();
            }
        }
        $this->lastTransport='rest';
        $book=self::bookArray($this->rest->fetch_order_book($symbol,50));$book['transport']='rest';return $book;
    }
    /** CCXT Pro returns ArrayObject books with OrderBookSide objects. */
    private static function bookArray(mixed $book): array
    {
        if($book instanceof \ArrayObject) { $book=$book->getArrayCopy(); }
        if(!is_array($book)) { throw new RuntimeException('Invalid public order book container.'); }
        foreach(['bids','asks'] as $name) {
            $side=$book[$name]??null;
            if($side instanceof \JsonSerializable) { $side=$side->jsonSerialize(); }
            elseif($side instanceof \ArrayObject) { $side=$side->getArrayCopy(); }
            if(!is_array($side)) { throw new RuntimeException('Invalid public order book side container.'); }
            $book[$name]=$side;
        }
        return $book;
    }
    public function trades(string $symbol,?int $since): array
    {
        $this->lastTransport='rest';$this->lastBookWebsocketFailureClass=null;
        if(!($this->rest->has['fetchTrades']??false)) { return []; }
        return $this->rest->fetch_trades($symbol,$since,1000);
    }
    public function candles(string $symbol,string $period,int $limit=500): array
    {
        $this->lastTransport='rest';$this->lastBookWebsocketFailureClass=null;
        return $this->rest->fetch_ohlcv($symbol,$period,null,$limit);
    }
    public function conversion(string $currency,string $reporting): ?array
    {
        if($currency===$reporting) { return ['rate'=>'1','observed_at_ms'=>(int)floor(microtime(true)*1000)]; }
        foreach([[$currency.'/'.$reporting,false],[$reporting.'/'.$currency,true]] as [$pair,$inverse]) {
            if(!isset($this->rest->markets[$pair]) || !($this->rest->markets[$pair]['spot']??false)) { continue; }
            try {
                $ticker=$this->rest->fetch_ticker($pair);$price=self::decimal($ticker['last']??$ticker['close']??0);
                if(Decimal::cmp($price,'0')<=0) { continue; }
                return ['rate'=>$inverse?Decimal::div('1',$price):$price,'observed_at_ms'=>$ticker['timestamp']??(int)floor(microtime(true)*1000)];
            } catch(\Throwable) { return null; }
        }
        return null;
    }
    /** Only metadata from the most recent public feed attempt; no request body. */
    public function failureContext(): array
    {
        $details=['transport'=>$this->lastTransport];
        if($this->lastTransport==='rest' && $this->lastBookWebsocketFailureClass!==null) {
            $details['websocket_fallback_exception_class']=$this->lastBookWebsocketFailureClass;
        }
        return $details;
    }
    public function close(): void
    {
        if($this->ws!==null) { try { $this->ws->close(); }catch(\Throwable) {} $this->ws=null; }
    }
}

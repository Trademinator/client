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
    private ?Server $ruleServer=null;
    private array $ruleDefinitions=[];
    public function __construct(string $exchange,?\Trademinator\Client\M5\ExchangeInformation $information=null,?Server $ruleServer=null)
    {
        if(!preg_match('/^[a-z][a-z0-9]{1,40}$/D',$exchange)) { throw new RuntimeException('Invalid exchange.'); }
        $class='\\ccxt\\'.$exchange;if(!class_exists($class)) { throw new RuntimeException('Exchange unavailable in installed CCXT.'); }
        if($exchange==='ndax') { $class=NdaxRest::class; }
        if($exchange==='poloniex') { $class=PoloniexSpot::class; }
        if($exchange==='coinbase') { $class=CoinbaseSpot::class; }
        $this->information=$information;
        $this->ruleServer=$ruleServer;
        $this->rest=new $class(['enableRateLimit'=>true,'timeout'=>10000,'number'=>'strval']);
        // The public feed consumes parsed data only. Avoid retaining Binance's
        // full exchangeInfo response between observations.
        if ($exchange==='binance') { $this->rest->enableLastHttpResponse=false; }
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
        try {
            $decimal=bcconv($v);
            // NDAX pads public amounts beyond ledger scale. Never round significant digits.
            if (str_starts_with($field,'exchange=ndax ') && preg_match('/^\d{1,40}\.\d{25,}$/D',$decimal)) {
                return rtrim(rtrim($decimal,'0'),'.');
            }
            return $decimal;
        }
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
    public function walletCurrencies():array
    {
        $currencies=[];
        foreach ($this->rest->currencies??[] as $code=>$metadata) {
            if (($metadata['active']??true)!==false && preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}$/D',$code)) { $currencies[$code]=true; }
        }
        foreach ($this->rest->markets as $market) {
            if (($market['active']??true)!==false) {
                foreach (['base','quote'] as $role) { $currencies[$market[$role]]=true; }
            }
        }
        $out=array_keys($currencies);sort($out);return $out;
    }
    public function depositRates(string $currency,array $markets,int $time):array
    {
        $prices=new \Trademinator\Client\M3\Prices($this->rest,['public_price_exchanges'=>[]],10000);
        $rates=[];
        try {
            foreach (array_keys($markets) as $symbol) {
                [$base,$quote]=explode('/',$symbol);
                if (!in_array($currency,[$base,$quote],true)) { continue; }
                $rate=await($prices->estimate($currency,$currency===$base?$quote:$base,$time));
                if ($rate===null) { throw new RuntimeException('Deposit-time price unavailable for '.$symbol.'. No money was added.'); }
                $rates[$symbol]=$rate;
            }
            return $rates;
        } finally { $prices->close(); }
    }
    public function rules(string $symbol): array
    {
        $now=(int)floor(microtime(true)*1000);
        if($now-$this->rulesLoadedAt>=60000){
            // Keep the existing freshness deadline and propagate failures. Old metadata
            // must never authorize an evaluation after a failed refresh.
            $this->ruleDefinitions=[];
            SpotMarketCatalog::load($this->rest, true);
            if($this->ws!==null) {
                $this->ws->set_markets_from_exchange($this->rest);
                if ($this->ws instanceof BinancePro) {
                    // Pro memoizes the resolved catalogue separately from its indexes.
                    // The next load will resolve from the freshly shared REST maps.
                    $this->ws->marketsLoading=null;
                }
            }
            $this->rulesLoadedAt=$now;
        }
        $local=$this->market($symbol);
        // Cache only within this feed's 60-second catalogue generation. Always recheck
        // the current CCXT definition, book, fee evidence and any required quote index.
        $prior=$this->ruleDefinitions[$symbol]??null;
        $market=$prior!==null && $prior['local']===$local ? $prior['resolved']
            : \Trademinator\Client\M5\ServerMarketRuleFallback::resolve($local,$this->ruleServer,$this->rest->id,$symbol,$this->rest->precisionMode);
        $book=(($market['active']??null)!==true || $this->rest->id==='cryptocom')?$this->book($symbol,30000):null;
        $index=null;
        if($this->rest->id==='cryptocom' && !str_ends_with($symbol,'/USD')
            && !isset($local['limits']['amount']['min'],$local['limits']['cost']['min'])){
            $instrument=explode('/',$symbol)[1].'USD-INDEX';
            $reply=$this->rest->v1PublicGetPublicGetValuations([
                'instrument_name'=>$instrument,'valuation_type'=>'index_price','count'=>1]);
            $result=$reply['result']??[];
            if(($reply['code']??null)!==0 || ($reply['method']??null)!=='public/get-valuations'
                || ($result['instrument_name']??null)!==$instrument || count($result['data']??[])!==1){
                throw new RuntimeException('Invalid exchange index response.');
            }
            $point=$result['data'][0];
            $index=['instrument'=>$instrument,'at'=>$point['t']??null,'rate'=>$point['v']??null];
        }
        $rules=MarketRules::from($market,$this->rest->precisionMode,$this->rest->fees['trading']??[],$this->rest->id,$book,$this->information,$index);
        if ($this->ruleServer!==null) { $this->ruleDefinitions[$symbol]=['local'=>$local,'resolved'=>$market]; }
        if($index!==null){$rules['quote_index']=$index;}
        return $rules;
    }
    public function assertPaperRules(string $symbol,array $recorded):?array
    {
        $current=$this->rules($symbol);
        if(isset($recorded['index_quote'])){
            if(($current['index_quote']??null)!==$recorded['index_quote'] || !isset($current['quote_index'])
                || $current['minimum_usd']!==$recorded['minimum_usd']){
                throw new RuntimeException('Paper index rule changed.');
            }
            // Compare static CCXT limits independently. The varying index is
            // journaled with each evaluation and enforced at submission.
            $current['minimum_cost']=$current['ccxt_cost_floor'];
        }
        MarketRules::assertCompatible($recorded,$current);
        return $current['quote_index']??null;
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
    /** Public FX for the opening simulation only. Never used to price orders or value live inventory. */
    public function initialCadConversion(): ?array
    {
        if ($this->rest->id !== 'ndax') { return null; }
        $fx = new \ccxt\kraken(['enableRateLimit'=>true, 'timeout'=>10000, 'number'=>'strval']);
        $fx->load_markets();
        $pair = 'USD/CAD';
        $market = $fx->market($pair);
        if (($market['symbol'] ?? null) !== $pair || ($market['active'] ?? null) !== true
            || ($market['spot'] ?? null) !== true) { return null; }
        $trades = $fx->fetch_trades($pair, null, 1);
        $trade = end($trades);
        if (($trade['symbol'] ?? null) !== $pair || !is_int($trade['timestamp'] ?? null)) { return null; }
        return ['rate'=>self::decimal($trade['price'] ?? null), 'observed_at_ms'=>$trade['timestamp']];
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
        $ws=$this->ws;
        $this->ws=null;
        if ($ws===null) { return; }
        try {
            if ($ws instanceof BinancePro) {
                // React callbacks can outlive the socket. Release both snapshots
                // even when a pending subscription still references the client.
                $ws->marketsLoading=null;
                $ws->close(true);
            } else {
                $ws->close();
            }
        } catch (\Throwable) {
            if ($ws instanceof BinancePro) { $ws->clean_rest_data(); }
        }
    }
}

<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\Normalize;
use Trademinator\Client\M3\Numbers;
use Trademinator\Client\M3\Settings;
use Trademinator\Client\M4\Decimal as D;

/** No native endpoints, raw signed requests, generated order IDs, or polling loop. */
final class CcxtExchange implements ExchangePort
{
    private array $cache=[];
    private const TARGETS=['bitso','kraken','ndax','binance','cryptocom'];

    public function __construct(private readonly object $ccxt,private readonly array $account,
        private readonly Authorization $authorization=new Authorization(),
        private readonly Qualification $qualification=new Qualification())
    {
        if (!in_array($account['exchange']??null,self::TARGETS,true) || ($ccxt->id??null)!==$account['exchange']) {
            throw new RuntimeException('Unsupported or mismatched CCXT account.');
        }
    }

    /** This factory is deliberately not connected to bin/client.php or the daemon. */
    public static function create(array $account,int $timeout,Authorization $authorization,Qualification $qualification): self
    {
        $exchange=$account['exchange']??null;
        if (!in_array($exchange,self::TARGETS,true)) { throw new RuntimeException('Unsupported execution exchange.'); }
        $class='\\ccxt\\'.$exchange;
        if (!class_exists($class)) { throw new RuntimeException('CCXT exchange unavailable.'); }
        return new self(new $class(Settings::credentials($account)+[
            'enableRateLimit'=>true,'timeout'=>$timeout,'number'=>'strval',
            'options'=>['defaultType'=>'spot','maxRetriesOnFailure'=>0,'defaultTimeInForce'=>'GTC'],
        ]),$account,$authorization,$qualification);
    }

    private function scope(array $m): array
    {
        $m=Journal::market($m);
        if ($m['account_id']!==($this->account['account_id']??null) || $m['exchange']!==$this->account['exchange']) {
            throw new RuntimeException('CCXT adapter cannot access a different account.');
        }
        return $m;
    }

    private function writeScope(array $m): array
    {
        $m=$this->scope($m);$this->authorization->requireWrite($m);$this->qualification->requireQualified($m);
        return $m;
    }

    public function rules(array $market): array
    {
        $m=$this->scope($market);$symbol=$m['symbol'];$now=time();
        if (isset($this->cache[$symbol]) && $this->cache[$symbol]['until']>$now) { return $this->cache[$symbol]['rules']; }
        foreach (['createOrder','cancelOrder','fetchOpenOrders','fetchOrder','fetchMyTrades','fetchBalance'] as $method) {
            if (($this->ccxt->has[$method]??null)!==true) { throw new RuntimeException('CCXT mandatory capability unavailable: '.$method); }
        }
        $this->ccxt->load_markets(true);
        $definition=$this->ccxt->market($symbol);
        if (($definition['symbol']??null)!==$symbol) { throw new RuntimeException('Exact CCXT market unavailable.'); }
        if (($this->ccxt->has['fetchTradingFee']??false)===true) {
            $fees=$this->ccxt->fetch_trading_fee($symbol);
        } elseif (($this->ccxt->has['fetchTradingFees']??false)===true) {
            $fees=$this->ccxt->fetch_trading_fees()[$symbol]??null;
        } else {
            throw new RuntimeException('CCXT lacks authenticated fee retrieval for this exchange.');
        }
        if (!is_array($fees)) { throw new RuntimeException('Missing account-specific fees.'); }
        // Some CCXT versions publish the fee side at exchange rather than market scope.
        $definition['feeSide']??=$this->ccxt->fees['trading']['feeSide']??null;
        $definition['percentage']??=$this->ccxt->fees['trading']['percentage']??null;
        $rules=Rules::from($definition,$this->ccxt->precisionMode,$fees);
        // No current supported target advertises spot GTD in locked CCXT 4.5.57.
        // A true feature flag alone does not prove the expiry parameter semantics.
        // Enable only a verified unified mapping, rather than retry a rejected order.
        $rules['buy_gtd']=false;
        $rules['gtd_advertised']=$this->ccxt->feature_value($symbol,'createOrder','timeInForce.GTD',false)===true;
        $this->cache[$symbol]=['until'=>$now+300,'rules'=>$rules];
        return $rules;
    }

    public function openOrders(array $market): array
    {
        $m=$this->scope($market);
        // Bitso's CCXT endpoint may be account-wide. Never cancel another pair.
        $rows=$this->ccxt->fetch_open_orders($m['exchange']==='bitso'?null:$m['symbol']);
        if (!is_array($rows) || !array_is_list($rows)) { throw new RuntimeException('Invalid CCXT open-order result.'); }
        $ids=[];
        foreach ($rows as $row) {
            $symbol=Normalize::symbol($row['symbol']??null);
            if ($symbol!==$m['symbol']) { continue; }
            $id=Normalize::id($row['id']??null);
            if (isset($ids[$id])) { throw new RuntimeException('Duplicate exchange order identity.'); }
            $ids[$id]=$id;
        }
        return array_values($ids);
    }

    public function order(array $market,string $exchangeId): array
    {
        $m=$this->scope($market);
        $row=Normalize::order($this->ccxt->fetch_order($exchangeId,$m['symbol']));
        if ($row['id']!==$exchangeId || $row['symbol']!==$m['symbol']) { throw new RuntimeException('CCXT order identity mismatch.'); }
        unset($row['client_order_id']);
        return $row;
    }

    public function cancel(array $market,string $exchangeId): void
    {
        $m=$this->writeScope($market);
        $this->ccxt->cancel_order(Normalize::id($exchangeId),$m['symbol']);
        // Return is not proof of terminal status; Execution verifies through order().
    }

    public function submit(array $market,array $order): array
    {
        $m=$this->writeScope($market);$r=$this->rules($m);
        $symbol=$m['symbol'];$side=$order['side'];$price=D::value($order['price'],true);$qty=D::value($order['quantity'],true);
        if (!Rules::valid($r,$side,$price,$qty)) { throw new RuntimeException('Order does not satisfy current CCXT limits.'); }
        if (($order['time_in_force']??null)!=='GTC') {
            throw new RuntimeException('No verified GTD expiry mapping for this CCXT adapter.');
        }
        // PHP CCXT currently requires floats at create_order(). Verify the EXACT
        // decimal survives this unavoidable transport boundary and CCXT rounding.
        $amount=(float)$qty;$p=(float)$price;
        if (!is_finite($amount) || !is_finite($p)
            || D::cmp(Numbers::decimal($amount),$qty)!==0 || D::cmp(Numbers::decimal($p),$price)!==0
            || D::cmp(Numbers::decimal($this->ccxt->amount_to_precision($symbol,$amount)),$qty)!==0
            || D::cmp(Numbers::decimal($this->ccxt->price_to_precision($symbol,$p)),$price)!==0) {
            throw new RuntimeException('Exact order cannot be represented by the PHP CCXT transport.');
        }
        // Bitso and NDAX use their CCXT default GTC; other current adapters
        // accept the unified timeInForce parameter. Never add clientOrderId.
        $params=in_array($m['exchange'],['bitso','ndax'],true)?[]:['timeInForce'=>'GTC'];
        $ack=$this->ccxt->create_order($symbol,'limit',$side,$amount,$p,$params);
        $id=Normalize::id($ack['id']??null);
        // A successful create response may contain only the ID (e.g. Bitso).
        // Persist the real ID immediately via the coordinator, before verification.
        return ['id'=>$id];
    }

    public function balances(array $market): array
    {
        $this->scope($market);
        return Normalize::balances($this->ccxt->fetch_balance());
    }

    public function __debugInfo(): array { return ['exchange'=>$this->account['exchange'],'account_id'=>$this->account['account_id']??null]; }
}

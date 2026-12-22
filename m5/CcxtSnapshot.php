<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\CcxtAccount;
use Trademinator\Client\M3\BitsoReadClient;
use Trademinator\Client\M3\KrakenReadClient;
use Trademinator\Client\M3\CryptocomReadClient;
use Trademinator\Client\M3\Settings;
use function React\Async\await;

/**
 * Read-only M3 normalized account capture exclusively over CCXT.
 * Bitso reuses the existing CCXT subclass: generated CCXT GET methods,
 * CCXT signing, HTTP and rate limiting; no independent exchange transport.
 * Pricing/transfer preparation remains the responsibility of the provider.
 */
final class CcxtSnapshot
{
    public function __construct(private readonly CcxtAccount $reader,private readonly string $accountId) {}

    public static function create(string $exchange,array $settings,array $account,?string $dataDir=null):self
    {
        if (!in_array($exchange,['bitso','kraken','ndax','binance','cryptocom'],true)
            || ($account['exchange']??$exchange)!==$exchange || !is_string($account['account_id']??null)) {
            throw new RuntimeException('Invalid CCXT snapshot account scope.');
        }
        $class=match($exchange) { 'bitso'=>BitsoReadClient::class,'kraken'=>KrakenReadClient::class,
            'cryptocom'=>CryptocomReadClient::class,default=>'\\ccxt\\async\\'.$exchange };
        if (!class_exists($class)) { throw new RuntimeException('Stock CCXT async adapter unavailable.'); }
        $rest=new $class(Settings::ccxtCredentials($exchange, $account)+['enableRateLimit'=>true,'timeout'=>$settings['timeout_ms'],
            'number'=>'strval','options'=>['defaultType'=>'spot','maxRetriesOnFailure'=>0]]);
        $reader=new CcxtAccount($exchange,$settings,$account,$rest);
        if($dataDir!==null){$reader->historyDirectory($dataDir.'/reconciliation');}
        return new self($reader,$account['account_id']);
    }

    public function __invoke(string $accountId,array $context):array
    {
        if ($accountId!==$this->accountId) { throw new RuntimeException('Wrong snapshot account.'); }
        return await($this->reader->snapshot($context));
    }

    public function acceptCapture(array $batch):void{$this->reader->acceptCapture($batch);}

    public function historyIdentity():string{return $this->reader->historyIdentity();}
    public function canUseTradeOverlap():bool{return $this->reader->supports('fetchOrderTrades');}

    public function readerClass():string { return get_class($this->reader->publicClient()); }

    /** Historical valuation uses the same generated public CCXT reads as M3. */
    public function publicClient():object { return $this->reader->publicClient(); }

    public function progress():array
    {
        $progress=$this->reader->snapshotProgress();
        // No identifiers, request URLs, cursor values or response payloads.
        return array_intersect_key($progress,array_flip(['requests_started','requests_finished']))
            +array_intersect_key($progress['request']??[],array_flip(['operation','phase','page','limit','window',
                'since_ms','until_ms','elapsed_ms','in_flight']));
    }

    public function failureContext(\Throwable $error):array
    {
        return array_intersect_key($this->reader->failureContext($error),
            array_flip(['operation','phase','symbol','page','limit','window','pagination_mode','since_ms','until_ms','cursor_present']));
    }

    public function close():void { $this->reader->close(); }
}

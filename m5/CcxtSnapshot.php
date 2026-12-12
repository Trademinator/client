<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\CcxtAccount;
use Trademinator\Client\M3\Settings;
use function React\Async\await;

/**
 * Read-only M3 normalized account capture over stock CCXT. In particular, do
 * not select M3's historical Bitso native-read workaround for the M5 path.
 * The existing M3 pricing/transfer preparation remains the responsibility
 * of the financial snapshot provider; no second accounting system is added.
 */
final class CcxtSnapshot
{
    public function __construct(private readonly CcxtAccount $reader,private readonly string $accountId) {}

    public static function create(string $exchange,array $settings,array $account):self
    {
        if (!in_array($exchange,['bitso','kraken','ndax','binance','cryptocom'],true)
            || ($account['exchange']??$exchange)!==$exchange || !is_string($account['account_id']??null)) {
            throw new RuntimeException('Invalid CCXT snapshot account scope.');
        }
        $class='\\ccxt\\async\\'.$exchange;
        if (!class_exists($class)) { throw new RuntimeException('Stock CCXT async adapter unavailable.'); }
        $rest=new $class(Settings::credentials($account)+['enableRateLimit'=>true,'timeout'=>$settings['timeout_ms'],
            'number'=>'strval','options'=>['defaultType'=>'spot','maxRetriesOnFailure'=>0]]);
        return new self(new CcxtAccount($exchange,$settings,$account,$rest),$account['account_id']);
    }

    public function __invoke(string $accountId,array $context):array
    {
        if ($accountId!==$this->accountId) { throw new RuntimeException('Wrong snapshot account.'); }
        return await($this->reader->snapshot($context));
    }

    public function close():void { $this->reader->close(); }
}

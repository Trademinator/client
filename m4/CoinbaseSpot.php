<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** Keep CCXT's spot parsing and aliases; omit its separate derivatives request. */
final class CoinbaseSpot extends \ccxt\coinbase
{
    public function request_contract_products($params = array()): array
    {
        return [];
    }
}

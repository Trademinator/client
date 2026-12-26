<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** Public paper feed: the spot endpoint supplies the complete spot catalogue. */
final class PoloniexSpot extends \ccxt\poloniex
{
    public function fetch_markets($params = array()): array
    {
        return $this->fetch_spot_markets($params);
    }
}

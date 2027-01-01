<?php
declare(strict_types=1);
namespace Trademinator\Client\M4;

/** Same-side limits must improve on both actual execution references. */
final class CampaignPrice
{
    public static function allows(?array $campaign,string $side,string $price):bool
    {
        if ($campaign===null || $campaign['side']!==$side) { return true; }
        if (!isset($campaign['last_price'])) { return false; }
        $direction=$side==='buy'?-1:1;
        $scale=2*Decimal::SCALE;
        return Decimal::cmp($price,$campaign['last_price'])===$direction
            && bccomp(bcmul($price,$campaign['quantity'],$scale),$campaign['value'],$scale)===$direction;
    }
}

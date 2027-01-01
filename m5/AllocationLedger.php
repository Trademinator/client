<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use Trademinator\Client\M1\Database;
use Trademinator\Client\M4\Decimal as D;
use Trademinator\Client\M6\MarketDetail;

/**
 * One account/quote read model backed by the same verified realized SELL
 * receipts exposed by Performance. No projected or hypothetical P&L.
 */
final class AllocationLedger
{
    public static function rows(Database $db,array $scope):array
    {
        $statement=$db->pdo()->prepare("SELECT id,account_id,symbol,quote_currency,min_quantity,min_notional,reference_price
            FROM markets WHERE account_id=? AND quote_currency=? AND state='ACTIVE' ORDER BY symbol,id");
        $statement->execute([$scope['account_id'],explode('/',$scope['symbol'],2)[1]]);
        $rows=[];
        foreach ($statement as $market) {
            $minimum='0';
            $minAmount=D::value($market['min_quantity']??'0');
            $minCost=D::value($market['min_notional']??'0');
            $reference=D::value($market['reference_price']??'0');
            if (D::cmp($minCost,'0')>0) { $minimum=$minCost; }
            if (D::cmp($minAmount,'0')>0 && D::cmp($reference,'0')>0) {
                $minimum=D::max($minimum,D::mul($minAmount,$reference));
            }
            // Unverified or absent reference/limits cannot invent a floor.
            $floor=D::cmp($minimum,'0')>0?$minimum:null;
            $sales=MarketDetail::live($db,$market,[],'0',0);
            $rows[$market['symbol']]=['minimum'=>$floor,
                'profit'=>$sales['profit'],'cost'=>$sales['cost'],'held'=>'0'];
        }
        return $rows;
    }
}

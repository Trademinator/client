<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;

/** Reconstruct active carry balances once; permanent archives and decisions remain immutable. */
final class ProfitUpgrade
{
    public static function apply(Database $db, ?string $dataDir, array $settings): bool
    {
        $needed=false;
        foreach ($db->pdo()->query('SELECT hard_t0_json FROM exchange_accounts')->fetchAll() as $row) {
            $baseline=Numbers::decode($row['hard_t0_json']);
            if (in_array($baseline['kind']??null,['HardH0','HardT1'],true) && ($baseline['profit']??null)!=Profit::identity()) {
                $needed=true;break;
            }
        }
        if (!$needed) { return false; }
        if ($dataDir===null) { throw new RuntimeException('Exact profit migration requires the original hard-point archive directory.'); }
        return $db->transaction(function()use($db,$dataDir,$settings):bool {
            $history=new History($db,$dataDir);
            $expanded=$history->expand();
            (new Transfers($expanded,$settings))->upgradeLinked();
            $history->apply($expanded,'profit_'.str_replace('-','_',Profit::identity()['algorithm']));
            if (!$db->integrityCheck()['ok']) { throw new RuntimeException('Profit migration failed ledger integrity verification.'); }
            return true;
        });
    }
}

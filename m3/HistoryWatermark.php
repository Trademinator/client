<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;
use PDO;
use Trademinator\Client\M1\Database;
/** Successful exact reconciliation, never a pagination cursor or readiness grant. */
final class HistoryWatermark
{
    public static function install(PDO $p):void
    {
        $p->exec('CREATE TABLE history_watermarks(account_id TEXT PRIMARY KEY REFERENCES exchange_accounts(id) ON DELETE CASCADE,
            boundary TEXT NOT NULL,through_ms INTEGER NOT NULL,full_at_ms INTEGER NOT NULL)');
    }
    private static function boundary(array $context,array $settings):string
    {
        return hash('sha256',Numbers::json([$context['since_ms'],$context['reader_identity']??null,$settings,Profit::identity(),FinancialSemantics::VERSION]));
    }
    public static function context(Database $db,string $account,array $context,array $settings,bool $recovery,int $overlap):array
    {
        $q=$db->pdo()->prepare('SELECT opening_balances_json,hard_t0_json FROM exchange_accounts WHERE id=?');$q->execute([$account]);
        $boundary=self::boundary($context,[$settings,$q->fetch()]);$base=$context['since_ms'];$now=(int)floor(microtime(true)*1000);
        $q=$db->pdo()->prepare('SELECT * FROM history_watermarks WHERE account_id=?');$q->execute([$account]);$row=$q->fetch();
        $exchange=$db->pdo()->prepare('SELECT exchange FROM exchange_accounts WHERE id=?');$exchange->execute([$account]);$venue=$exchange->fetchColumn();
        $uncertain=$db->pdo()->prepare("SELECT 1 FROM orders WHERE account_id=? AND json_extract(metadata_json,'$.m3.submission')='uncertain' LIMIT 1");$uncertain->execute([$account]);
        // These adapters verify complete per-order fills independently of the account trade cursor.
        // Kraken/Crypto.com retain their full ledger matching requirements; Bitso retains marker coverage.
        $incremental=!$recovery && !$uncertain->fetchColumn() && in_array($venue,['binance','ndax'],true)
            && $row && hash_equals($row['boundary'],$boundary) && $row['through_ms']<=$now && $now-$row['full_at_ms']<604800000;
        $context['history_proof']=['boundary'=>$boundary,'base_ms'=>$base,'full'=>!$incremental];
        if($incremental){$context['since_ms']=max($base,(int)$row['through_ms']-$overlap);}
        // Funding still needs its broad window, including late-settled/old-dated movements.
        $context['transfer_since_ms']=$base;
        return $context;
    }
    public static function remember(Database $db,string $account,array $context,array $batch):void
    {
        if(!isset($context['history_proof']) || ($batch['complete']??false)!==true){return;}
        if(!$db->inTransaction() || !(new \Trademinator\Client\M1\Ledger($db))->accountState($account)['reconciled']){throw new \RuntimeException('History coverage requires an exact reconciled transaction.');}
        $proof=$context['history_proof'];$at=$batch['started_at_ms'];
        $db->pdo()->prepare('INSERT INTO history_watermarks VALUES(?,?,?,?) ON CONFLICT(account_id) DO UPDATE SET
            boundary=excluded.boundary,through_ms=excluded.through_ms,full_at_ms=CASE WHEN excluded.full_at_ms>0 THEN excluded.full_at_ms ELSE history_watermarks.full_at_ms END')
            ->execute([$account,$proof['boundary'],$at,$proof['full']?$at:0]);
    }
}

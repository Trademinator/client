<?php
declare(strict_types=1);
/** Remove only v13 additions before constructing an older-schema migration fixture. */
function dropAccountingSchema13(PDO $p):void
{
    if(!$p->query("SELECT 1 FROM sqlite_master WHERE name='accounting_replay'")->fetchColumn()){return;}
    if (in_array('supplementary_json',array_column($p->query('PRAGMA table_info(exchange_accounts)')->fetchAll(PDO::FETCH_ASSOC),'name'),true)) {
        $p->exec('DROP INDEX IF EXISTS supplementary_fill_id; ALTER TABLE exchange_accounts DROP COLUMN supplementary_json');
    }
    foreach(['orders','operations'] as $table){
        $rows=$p->query("SELECT * FROM $table WHERE json_extract(metadata_json,'$.m3.receipt_storage')=1")->fetchAll(PDO::FETCH_ASSOC);
        foreach(\Trademinator\Client\M3\ReceiptStore::hydrateRows($p,$rows) as $row){$p->prepare("UPDATE $table SET metadata_json=? WHERE id=?")->execute([$row['metadata_json'],$row['id']]);}
    }
    $triggers=$p->query("SELECT name FROM sqlite_master WHERE type='trigger' AND (name LIKE 'accounting_proof_%' OR name LIKE 'receipt_%' OR name LIKE 'transfer_index_%' OR name LIKE 'transfer_dirty_%')")->fetchAll(PDO::FETCH_COLUMN);
    foreach($triggers as $name){$p->exec('DROP TRIGGER "'.$name.'"');}
    foreach(['transfer_match_pairs','transfer_match_policy','transfer_match_dirty','transfer_link_proofs','profit_receipt_uses','profit_receipt_lots','profit_receipts','profit_lot_evidence','accounting_replay','history_watermarks','transfer_match_index'] as $table){$p->exec('DROP TABLE '.$table);}
    $p->exec('DROP INDEX IF EXISTS receipt_legacy_orders; DROP INDEX IF EXISTS receipt_legacy_operations; DELETE FROM schema_migrations WHERE version>=13');
}

<?php

declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger,Paths,Backup};

/** Offline, explicitly reviewed correction. Published hard points remain immutable. */
final class FinancialCorrection
{
    public function __construct(private Database $db, private string $dataDir) {}

    public function audit(): array
    {
        $history=new History($this->db,$this->dataDir);
        $full=$history->expand(false);
        $candidates=[];
        foreach ($full->pdo()->query('SELECT id,account_id,occurred_at,price_basis,metadata_json FROM operations ORDER BY id') as $op) {
            $m=Numbers::decode($op['metadata_json'])['m3']??[];
            $basis=$m['basis']??null;$rates=$m['fx_rates']??[];
            if ($basis!==null || $rates!==[]) {
                // Old estimates lack candle provenance. Require a deliberate retain or replace decision.
                $old=($basis!==null && !in_array($basis['source']??null,['user','quote_currency'],true) && (($basis['semantics']??null)!==FinancialSemantics::VERSION || !empty($basis['requires_confirmation'])));
                foreach ($rates as $rate) { $old=$old || (!in_array($rate['source']??null,['user','quote_currency'],true) && (($rate['semantics']??null)!==FinancialSemantics::VERSION || !empty($rate['requires_confirmation']))); }
                if($old){$candidates[$op['id']]=['account_id'=>$op['account_id'],'occurred_at'=>$op['occurred_at'],'price_basis'=>$op['price_basis'],'basis'=>$basis,'fx_rates'=>$rates];}
            }
        }
        $ties=$full->pdo()->query("SELECT account_id,occurred_at,count(*) AS events FROM (
            SELECT account_id,occurred_at FROM orders WHERE filled_quantity<>'0' UNION ALL SELECT account_id,occurred_at FROM operations
        ) GROUP BY account_id,occurred_at HAVING count(*)>1 ORDER BY account_id,occurred_at")->fetchAll();
        return ['semantics'=>FinancialSemantics::VERSION,'fingerprint'=>$this->fingerprint(),'price_reviews'=>$candidates,
            'timestamp_groups'=>$ties,'before'=>$this->summary($this->db),
            'plan'=>['fingerprint'=>$this->fingerprint(),'reason'=>'','operations'=>[], 'rebates'=>[]]];
    }

    public function prepare(array $plan): array
    {
        $audit=$this->audit();
        if(($plan['fingerprint']??null)!==$audit['fingerprint']){throw new RuntimeException('Financial review is stale; generate a new audit.');}
        if(!is_string($plan['reason']??null)||trim($plan['reason'])===''){throw new RuntimeException('Financial correction requires a review reason.');}
        foreach($audit['price_reviews'] as $id=>$candidate){if(!isset($plan['operations'][$id])){throw new RuntimeException('Historical price decision required for operation '.$id);}}
        $full=(new History($this->db,$this->dataDir))->expand(false);$math=new Accounting($full);
        foreach($plan['operations']??[] as $id=>$decision){
            $op=$math->rows('SELECT * FROM operations WHERE id=?',[$id])[0]??throw new RuntimeException('Unknown correction operation.');
            if(trim((string)($decision['reason']??''))===''){throw new RuntimeException('Every price decision requires its own reason.');}
            $meta=Numbers::decode($op['metadata_json']);$before=['price_basis'=>$op['price_basis'],'basis'=>$meta['m3']['basis']??null,'fx_rates'=>$meta['m3']['fx_rates']??[]];
            if(($decision['action']??null)==='replace'){
                $basis=$decision['basis']??null;
                if(!is_array($basis) || !isset($basis['price'],$basis['quote'],$basis['source'],$basis['at_ms'])){throw new RuntimeException('Replacement requires price, quote, source and at_ms.');}
                $market=$math->rows('SELECT * FROM markets WHERE id=?',[$op['market_id']])[0]??throw new RuntimeException('Operation has no inventory market.');
                if($basis['quote']!==$market['quote_currency'] || $basis['at_ms']!==Numbers::ms($op['occurred_at'])){throw new RuntimeException('Replacement basis scope mismatch.');}
                $basis['price']=Ledger::decimal($basis['price'],true);
                // Exact conversion cost must be reviewed together with its unit basis.
                if(isset($basis['cost_amount'])){
                    $basis['cost_amount']=Numbers::decimal($basis['cost_amount']);
                    $net=Fees::net($op['amount'],Lots::fee($op,$op['currency']));
                    if(bccomp($net,'0',24)<=0 || bccomp(bcmul($basis['price'],$net,48),$basis['cost_amount'],48)<0
                        || bccomp(bcmul(bcsub($basis['price'],'0.000000000000000000000001',24),$net,48),$basis['cost_amount'],48)>=0){throw new RuntimeException('Reviewed total basis and net unit cost disagree.');}
                }
                $meta['m3']['basis']=$basis;$op['price_basis']=$basis['price'];
            }elseif(($decision['action']??null)!=='retain'){throw new RuntimeException('Price action must be retain or replace.');}
            if(array_key_exists('fx_rates',$decision)){
                foreach($decision['fx_rates'] as $quote=>$rate){
                    if(($rate['quote']??null)!==($math->rows('SELECT quote_currency FROM markets WHERE id=?',[$op['market_id']])[0]['quote_currency']??null) || ($rate['at_ms']??null)!==Numbers::ms($op['occurred_at']) || empty($rate['source'])){throw new RuntimeException('Replacement transfer rate scope mismatch.');}
                    Ledger::decimal($rate['price']??null,true);
                }
                $meta['m3']['fx_rates']=$decision['fx_rates'];
            }
            if(isset($meta['m3']['basis'])){
                $meta['m3']['basis']['reviewed_source']=$meta['m3']['basis']['source'];$meta['m3']['basis']['source']='user';$meta['m3']['basis']['confirmed']=true;
                $meta['m3']['basis']['requires_confirmation']=false;$meta['m3']['basis']['semantics']=FinancialSemantics::VERSION;
                // Explicit retain also confirms a previously blocked daily estimate.
                $op['price_basis']??=$meta['m3']['basis']['price']??null;
            }
            foreach($meta['m3']['fx_rates']??[] as $quote=>$rate){$meta['m3']['fx_rates'][$quote]['semantics']=FinancialSemantics::VERSION;$meta['m3']['fx_rates'][$quote]['requires_confirmation']=false;}
            $meta['m3']['financial_reviews'][]=['before'=>$before,'decision'=>$decision,'semantics'=>FinancialSemantics::VERSION];
            $math->execute('UPDATE operations SET price_basis=?,metadata_json=? WHERE id=?',[$op['price_basis'],Numbers::json($meta),$id]);
        }
        foreach($plan['rebates']??[] as $decision){
            $order=$math->rows('SELECT * FROM orders WHERE id=?',[$decision['order_id']??''])[0]??throw new RuntimeException('Unknown rebate order.');
            $meta=Numbers::decode($order['metadata_json']);$found=false;
            foreach($meta['m3']['fills']??[] as $fill){foreach($fill['fees']??[] as $fee){
                if($fill['id']===($decision['trade_id']??null) && $fee['currency']===($decision['currency']??null) && bccomp($fee['cost'],'0',24)<0){$found=true;}
            }}
            if(!$found || trim((string)($decision['reason']??''))===''){throw new RuntimeException('Rebate basis requires matching credit evidence and review reason.');}
            $inventory=$math->rows('SELECT * FROM markets WHERE id=?',[$meta['m3']['rebate_inventory'][$decision['currency']]??''])[0]??throw new RuntimeException('Rebate has no inventory market.');
            if(($decision['quote']??null)!==$inventory['quote_currency']){throw new RuntimeException('Rebate basis quote mismatch.');}
            $decision['price']=Ledger::decimal($decision['price']??null,true);
            $meta['m3']['rebate_basis'][$decision['trade_id']][$decision['currency']]=$decision;
            $math->execute('UPDATE orders SET metadata_json=? WHERE id=?',[Numbers::json($meta),$order['id']]);
        }
        // Refresh linked lots after all account prices are corrected, in dependency order.
        foreach($math->rows('SELECT id,metadata_json FROM operations') as $op){
            $meta=Numbers::decode($op['metadata_json']);
            if(isset($meta['m3']['transfer'])){unset($meta['m3']['transfer']['semantics']);$math->execute('UPDATE operations SET metadata_json=? WHERE id=?',[Numbers::json($meta),$op['id']]);}
        }
        foreach($full->pdo()->query('SELECT id FROM exchange_accounts')->fetchAll(\PDO::FETCH_COLUMN) as $id){$math->rebuild($id);}
        (new Transfers($full,Settings::validate([])))->upgradeLinked();
        foreach($full->pdo()->query('SELECT id FROM exchange_accounts')->fetchAll(\PDO::FETCH_COLUMN) as $id){$math->rebuild($id);}
        return ['database'=>$full,'report'=>['semantics'=>FinancialSemantics::VERSION,'fingerprint'=>$audit['fingerprint'],
            'before'=>$audit['before'],'after'=>$this->summary($full),'plan'=>$plan,'immutable_archives_preserved'=>true]];
    }

    public function apply(array $plan): array
    {
        $prepared=$this->prepare($plan);$report=$prepared['report'];
        $root=$this->dataDir.'/financial-reviews';Backup::ensureDirectory($root);
        $file=$root.'/'.$report['fingerprint'].'-'.hash('sha256',Numbers::json($plan)).'.json';
        if(!is_file($file)){Paths::atomicJson($file,$report);}
        $reference=['file'=>basename($file),'sha256'=>hash_file('sha256',$file),'semantics'=>FinancialSemantics::VERSION,'reason'=>$plan['reason']];
        $this->db->transaction(function()use($prepared,$report,$reference):void{
            if($this->fingerprint()!==$report['fingerprint']){throw new RuntimeException('Financial review changed before commit.');}
            HistoricalCandles::invalidate($this->dataDir);
            (new History($this->db,$this->dataDir))->apply($prepared['database'],$report['plan']['reason'],true);
            $math=new Accounting($this->db);
            foreach($math->rows('SELECT id,hard_t0_json FROM exchange_accounts') as $account){
                $point=Numbers::decode($account['hard_t0_json']);$point['financial_corrections'][]=$reference;
                $math->execute('UPDATE exchange_accounts SET hard_t0_json=?,reconciled_revision=NULL WHERE id=?',[Numbers::json($point),$account['id']]);
            }
        });
        return $report+['applied'=>true,'fresh_reconciliation_required'=>true];
    }

    private function fingerprint():string
    {
        $hash=hash_init('sha256');$ledger=new Ledger($this->db);
        foreach($this->db->pdo()->query('SELECT id FROM exchange_accounts ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN) as $id){hash_update($hash,Numbers::json($ledger->accountSnapshot($id)));}
        return hash_final($hash);
    }
    private function summary(Database $db):array
    {
        $ledger=new Ledger($db);$result=[];
        foreach($db->pdo()->query('SELECT id FROM exchange_accounts ORDER BY id')->fetchAll(\PDO::FETCH_COLUMN) as $id){
            $lots=[];foreach($db->pdo()->query('SELECT id FROM markets WHERE account_id='.$db->pdo()->quote($id).' ORDER BY id') as $market){$lots[$market['id']]=$ledger->marketLots($market['id']);}
            $q=$db->pdo()->prepare('SELECT * FROM buys_vs_sells WHERE account_id=? ORDER BY market_id,sell_order_id,buy_order_id');$q->execute([$id]);
            $result[$id]=['balances'=>$ledger->expectedBalances($id),'lots'=>$lots,'matches'=>$q->fetchAll()];
        }return $result;
    }
}

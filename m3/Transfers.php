<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;

final class Transfers
{
    private Accounting $accounting;
    private ?array $deferredDestinations=null;
    private bool $reuseProjection=false;
    private ?Database $projection=null;
    private ?string $projectionToken=null;
    public function __construct(private Database $db, private array $settings, private ?string $dataDir = null)
    {
        $this->accounting = new Accounting($db);
    }
    private function source(): Database
    {
        if ($this->dataDir!==null && (new History($this->db,$this->dataDir))->hasArchives()) {
            // Matching needs immutable operation evidence, not a new accounting projection.
            $token=$this->cache()->token([$this->dataDir,Profit::identity(),FinancialSemantics::VERSION,'operation-projection']);
            if($this->reuseProjection && $this->projection!==null && $this->projectionToken===$token){return $this->projection;}
            $source=(new History($this->db,$this->dataDir))->operationSource();
            if($this->reuseProjection){$this->projection=$source;$this->projectionToken=$token;}
            return $source;
        }
        return $this->db;
    }
    private function operations(): iterable
    {
        $source=$this->source();
        yield from $source->pdo()->query('SELECT * FROM operations ORDER BY occurred_at,id');
    }
    private function cache():WorkCache
    {
        return new WorkCache($this->db,'transfers',['operations','markets','exchange_accounts']);
    }
    public function candidates(): array
    {
        return $this->db->transaction(function():array {
            $cache=$this->cache();$token=$cache->token([$this->settings,$this->dataDir,Profit::identity()]);
            if (($saved=$cache->get('candidates',$token))!==null) { return $saved; }
            $source=$this->source();$p=$source->pdo();
            $pairs=TransferIndex::candidates($p,$this->settings,$this->score(...));
            $cache->put('candidates',$token,$pairs);
            return $pairs;
        });
    }
    private function score(array $w, array $d): int
    {
        $a = isset($w['metadata_json'])?(Numbers::decode($w['metadata_json'])['m3']['evidence']??[]):$w;
        $b = isset($d['metadata_json'])?(Numbers::decode($d['metadata_json'])['m3']['evidence']??[]):$d;
        $score = 0;
        $strong = false;
        foreach (['txid' => 80,'address' => 60,'network' => 5,'tag' => 5] as $key => $weight) {
            if (empty($a[$key]) || empty($b[$key])) {
                continue;
            }
            if ($a[$key] !== $b[$key]) {
                return 0;
            }
            $score += $weight;
            if (in_array($key, ['txid','address'], true)) {
                $strong = true;
            }
        }
        if (abs(Numbers::ms($w['occurred_at']) - Numbers::ms($d['occurred_at'])) <= $this->settings['transfer_window_ms']) {
            $score += 10;
        } else {
            return 0;
        }
        $difference = bcsub($w['amount'], $d['amount'], 24);
        if (str_starts_with($difference, '-')) {
            $difference = substr($difference, 1);
        }
        if (bccomp($difference, bcmul($w['amount'], $this->settings['transfer_amount_tolerance'], 24), 24) <= 0) {
            $score += 10;
        } else {
            return 0;
        }
        // Amount and time alone must never auto-link a transfer.
        return $strong ? min(100, $score) : min($this->settings['transfer_medium_score'] - 1, $score);
    }
    /**
     * Resolve only withdrawal denominations that would carry acquisition cost.
     * This is a pricing hint, never approval. link() still proves the entire
     * match and the exact lot split inside the final financial transaction.
     */
    public function ratePlan(string $account,array $operations,array $manual=[]):array
    {
        $pairs=[];
        foreach ($this->candidates() as $pair) {
            $pairs[$pair['deposit']][$pair['withdrawal']]=true;
        }
        foreach ($manual as $deposit=>$withdrawal) { $pairs[$deposit][$withdrawal]=true; }
        $incoming=[];
        foreach ($operations as $op) {
            if ($op['kind']!=='deposit' || isset($op['income']) || isset($op['exchange_event'])
                || isset($op['ndax_transfer']) || isset($op['ndax_dust'])
                || (empty($op['txid']) && empty($op['address']))) { continue; }
            $incoming[$op['id']]=$op;
        }
        if (!$pairs && !$incoming) { return []; }
        $source=$this->source();
        $p=$source->pdo();
        $get=$p->prepare('SELECT * FROM operations WHERE id=? AND account_id=? AND kind=\'deposit\'');
        $destinations=[];
        foreach ($pairs as $deposit=>$senders) {
            $get->execute([$deposit,$account]);
            if ($row=$get->fetch()) {
                $destinations[$row['exchange_operation_id']]=[$row,$senders];
            }
            $get->closeCursor();
        }
        // Newly arrived deposits may not be in the committed candidate index yet.
        $find=$p->prepare("SELECT * FROM transfer_match_index WHERE kind='withdrawal' AND eligible=1
            AND account_id<>? AND currency=? AND occurred_at BETWEEN ? AND ? AND (txid=? OR address=?)");
        $existing=$p->prepare("SELECT * FROM operations WHERE account_id=? AND exchange_operation_id=? AND kind='deposit'");
        foreach ($incoming as $key=>$op) {
            $at=$op['timestamp'];$window=$this->settings['transfer_window_ms'];
            $find->execute([$account,$op['currency'],Numbers::iso(max(0,$at-$window-1)),Numbers::iso($at+$window+1),
                $op['txid']??null,$op['address']??null]);
            $d=$op+['occurred_at'=>Numbers::iso($at)];
            while ($w=$find->fetch()) {
                if ($this->score($w,$d)<$this->settings['transfer_medium_score']) { continue; }
                if (!isset($destinations[$key])) {
                    $existing->execute([$account,$key]);
                    $destinations[$key]=[$existing->fetch()?:null,[]];
                    $existing->closeCursor();
                }
                $destinations[$key][1][$w['id']]=true;
            }
            $find->closeCursor();
        }
        if (!$destinations) { return []; }
        // The lightweight archive projection deliberately omits receipts.
        $full=$source===$this->db?$source:(new History($this->db,$this->dataDir))->expand();
        $sql=new Accounting($full);
        $plan=[];
        foreach ($destinations as $key=>[$stored,$senders]) {
            if ($stored) {
                $stored=$sql->rows('SELECT * FROM operations WHERE id=?',[$stored['id']])[0];
                $meta=Numbers::decode($stored['metadata_json'])['m3']??[];
                if (isset($meta['transfer']) || isset($meta['rounding_adjustment']) || isset($meta['evidence']['income'])
                    || isset($meta['evidence']['ndax_dust']) || isset($meta['evidence']['exchange_event'])) { continue; }
                $amount=$stored['amount'];$currency=$stored['currency'];$fee=Lots::fee($stored,$currency);
            } else {
                $op=$incoming[$key];$amount=$op['amount'];$currency=$op['currency'];
                $fee=Lots::fee(['metadata_json'=>Numbers::json(['m3'=>['fees'=>$op['fees']??[]]])],$currency);
            }
            $quotes=$evidence=[];
            foreach ($senders as $withdrawal=>$_) {
                $w=$sql->rows("SELECT * FROM operations WHERE id=? AND kind='withdrawal' AND account_id<>? AND currency=?",
                    [$withdrawal,$account,$currency])[0]??null;
                if (!$w || bccomp($amount,$w['amount'],24)!==0) { continue; }
                $wm=Numbers::decode($w['metadata_json'])['m3']??[];
                $ref=$wm['profit_accounting']['withdrawal:'.$withdrawal]??null;
                if (!$ref || isset($wm['transfer'])) { continue; }
                $receipt=ReceiptStore::read($full->pdo(),$ref);
                $evidence[$withdrawal]=hash('sha256',Numbers::json([$receipt,$w['lot_consumptions_json']]));
                $lots=array_column($receipt['inputs']['lots'],null,'lot_id');
                $left=Numbers::sub($amount,$fee);
                foreach (Numbers::decode($w['lot_consumptions_json']) as $lotId=>$quantity) {
                    if (bccomp($left,'0',24)<=0) { break; }
                    $take=Numbers::min($left,$quantity);
                    if (bccomp($take,'0',24)<=0) { continue; }
                    $lot=$lots[$lotId]??throw new RuntimeException('Missing transfer source basis.');
                    if ($lot['acquisition_cost']!==null) { $quotes[$lot['quote_currency']]=true; }
                    $left=Numbers::sub($left,$take);
                }
            }
            if (!$quotes) { continue; }
            ksort($quotes);
            $archived=$stored && $source!==$this->db && !$this->accounting->rows('SELECT id FROM operations WHERE id=?',[$stored['id']]);
            $plan[$key]=['evidence'=>$evidence,'quotes'=>array_keys($quotes),'stored'=>$stored,'archived'=>$archived];
        }
        return $plan;
    }

    public function autoLink(): array
    {
        $this->reuseProjection=true;
        try{
        $linked = [];
        $this->upgradeLinked();
        foreach ($this->candidates() as $candidate) {
            if ($candidate['confidence'] !== 'high') {
                continue;
            }
            try {
                $linked[] = $this->link($candidate['withdrawal'], $candidate['deposit'], false);
            } catch (RuntimeException $error) {
                $linked[] = $candidate + ['linked' => false,'reason' => $error->getMessage()]
                    + ($error instanceof TransferRateRequired?['rate_account'=>$error->receiver]:[]);
            }
        }
        return $linked;
        }finally{$this->reuseProjection=false;$this->projection=null;$this->projectionToken=null;}
    }
    public function upgradeLinked(): void
    {
        $this->db->transaction(function():void {
            $cache=$this->cache();$context=[$this->dataDir,Profit::identity(),FinancialSemantics::VERSION];$token=$cache->token($context);
            if ($cache->get('upgraded',$token)!==null) { return; }
            $this->refreshLinked();
            $cache->put('upgraded',$cache->token($context),[]);
        });
    }

    private function refreshLinked(?array $accounts=null): void
    {
        $owner=$this->deferredDestinations===null;
        if($owner){$this->deferredDestinations=[];}
        try {
        $pairs=[];$outgoing=[];
        $source=$this->source();
        $q=$source->pdo()->query("SELECT id,account_id,metadata_json FROM operations WHERE kind='withdrawal' AND json_type(metadata_json,'$.m3.transfer')='object' ORDER BY occurred_at,id");
        foreach($q as $op){$link=Numbers::decode($op['metadata_json'])['m3']['transfer'];
            $pairs[$op['id']]=[$op['id'],$link['counterpart'],(bool)$link['approved']];$outgoing[$op['account_id']][]=$op['id'];}
        $pending=$accounts===null?array_fill_keys(array_keys($pairs),true):[];
        foreach($accounts??[] as $account){foreach($outgoing[$account]??[] as $key){$pending[$key]=true;}}
        $visits=[];
        while($pending){
            $key=array_key_first($pending);unset($pending[$key]);
            if(($visits[$key]=($visits[$key]??0)+1)>count($pairs)+1){throw new RuntimeException('Transfer cost provenance contains an unresolved dependency cycle.');}
            [$w,$d,$approved]=$pairs[$key];$result=$this->link($w,$d,$approved,true);
            if($result['idempotent']??false){continue;}
            $account=$this->accounting->rows('SELECT account_id FROM operations WHERE id=?',[$d])[0]['account_id']??null;
            foreach($outgoing[$account]??[] as $next){$pending[$next]=true;}
        }
        if($owner){foreach(array_keys($this->deferredDestinations) as $account){$this->accounting->rebuildIfChanged($account);}}
        } finally {if($owner){$this->deferredDestinations=null;}}
    }
    private function linkKeys(array $w,array $d):array
    {
        $wm=Numbers::decode($w['metadata_json'])['m3']??[];$dm=Numbers::decode($d['metadata_json'])['m3']??[];
        return [hash('sha256',Numbers::json([$w['amount'],$w['currency'],Lots::fees($w),$wm['profit_accounting']['withdrawal:'.$w['id']]??null,Profit::identity(),FinancialSemantics::VERSION])),
            hash('sha256',Numbers::json([$d['amount'],$d['currency'],$d['market_id'],$d['price_basis'],Lots::fees($d),$dm['acquisition_lots']??null,$dm['transfer']??null]))];
    }
    private function linkUnchanged(array $w,array $d):bool
    {
        $q=$this->db->pdo()->prepare('SELECT source_key,destination_key FROM transfer_link_proofs WHERE withdrawal=?');$q->execute([$w['id']]);$row=$q->fetch();
        return $row && array_values($row)===$this->linkKeys($w,$d);
    }
    private function rememberLink(array $w,array $d):void
    {
        $this->db->pdo()->prepare('INSERT OR REPLACE INTO transfer_link_proofs VALUES(?,?,?)')->execute([$w['id'],...$this->linkKeys($w,$d)]);
    }
    public function link(string $withdrawal, string $deposit, bool $approved, bool $refresh = false): array
    {
        if ($this->dataDir !== null && (new History($this->db, $this->dataDir))->hasArchives()) {
            $history = new History($this->db, $this->dataDir);
            $expanded = $history->expand();
            $result = (new self($expanded, $this->settings))->link($withdrawal, $deposit, $approved, $refresh);
            if (!($result['idempotent'] ?? false)) {
                $history->apply($expanded, 'late_transfer:'.$withdrawal.':'.$deposit);
            }
            return $result + ['immutable_archives_preserved' => true];
        }
        return $this->db->transaction(function () use ($withdrawal, $deposit, $approved, $refresh): array {
            $w = $this->accounting->rows('SELECT * FROM operations WHERE id=?', [$withdrawal])[0] ?? throw new RuntimeException('Unknown withdrawal.');
            $d = $this->accounting->rows('SELECT * FROM operations WHERE id=?', [$deposit])[0] ?? throw new RuntimeException('Unknown deposit.');
            if (Conversions::heldSince($this->db,$w['account_id'],$w['currency'],Numbers::ms($w['occurred_at']))) {
                throw new RuntimeException('conversion_cost_required');
            }
            if ($w['kind'] !== 'withdrawal' || $d['kind'] !== 'deposit' || $w['account_id'] === $d['account_id'] || $w['currency'] !== $d['currency']) {
                throw new RuntimeException('Incompatible transfer operations.');
            }
            $wm = Numbers::decode($w['metadata_json']);
            $dm = Numbers::decode($d['metadata_json']);
            if (isset($wm['m3']['evidence']['ndax_dust']) || isset($dm['m3']['evidence']['ndax_dust'])
                || isset($wm['m3']['evidence']['exchange_event']) || isset($dm['m3']['evidence']['exchange_event'])) {
                throw new RuntimeException('Exchange events cannot be linked as wallet transfers.');
            }
            if (isset($dm['m3']['evidence']['income'])) { throw new RuntimeException('Income acquisitions cannot be linked as external transfers.'); }
            if(isset($wm['m3']['rounding_adjustment']) || isset($dm['m3']['rounding_adjustment'])){throw new RuntimeException('Rounding corrections are not transfers.');}
            $alreadyLinked = ($wm['m3']['transfer']['counterpart'] ?? null) === $deposit && ($dm['m3']['transfer']['counterpart'] ?? null) === $withdrawal;
            if ($alreadyLinked) {
                unset($wm['m3']['transfer'],$dm['m3']['transfer']);
            }
            if (isset($wm['m3']['transfer']) || isset($dm['m3']['transfer'])) {
                throw new RuntimeException('An operation is already linked.');
            }
            if (!$approved && !$alreadyLinked) {
                $matches = array_filter($this->candidates(), static fn ($c) => $c['withdrawal'] === $withdrawal && $c['deposit'] === $deposit && $c['confidence'] === 'high');
                if (count($matches) !== 1) {
                    throw new RuntimeException('Ambiguous transfer requires explicit approval.');
                }
            }
            // Canonical amount is principal; same-currency fee is a separate additional debit.
            if (bccomp($w['amount'], $d['amount'], 24) !== 0) {
                throw new RuntimeException('Unexplained transfer amount difference; confirmed fee evidence is required.');
            }
            if ($d['market_id'] === null) {
                throw new RuntimeException('Transfer cost attribution requires registered inventory markets.');
            }
            $targetMarket = $this->accounting->rows('SELECT * FROM markets WHERE id=?', [$d['market_id']])[0];
            $this->accounting->rebuildIfChanged($w['account_id']);
            $w = $this->accounting->rows('SELECT * FROM operations WHERE id=?', [$withdrawal])[0];
            $wm = Numbers::decode($w['metadata_json']);
            if($alreadyLinked && $this->linkUnchanged($w,$d)){return ['linked'=>true,'idempotent'=>true];}
            $sources = [];
            $ledger = new Ledger($this->db);
            // One wallet currency can be held in several markets, including receipts
            // from another market's SELL. Reconstruct every consumed acquisition,
            // even when the withdrawal depleted it completely.
            foreach ($this->accounting->rows('SELECT * FROM markets WHERE account_id=? AND base_currency=? ORDER BY id', [$w['account_id'],$w['currency']]) as $sourceMarket) {
                foreach ($ledger->marketLots($sourceMarket['id'], false) as $lot) {
                    if (isset($sources[$lot['source_key']])) {
                        throw new RuntimeException('Transfer source lot has ambiguous inventory attribution.');
                    }
                    $sources[$lot['source_key']] = array_replace($lot, ['inventory_market_id' => $sourceMarket['id'],'quote_currency' => $sourceMarket['quote_currency']]);
                }
            }
            $withdrawalReceipt=$wm['m3']['profit_accounting']['withdrawal:'.$withdrawal]??null;
            if($withdrawalReceipt!==null){$withdrawalReceipt=ReceiptStore::read($this->db->pdo(),$withdrawalReceipt);}
            if ($withdrawalReceipt===null) { throw new RuntimeException('Transfer requires a rebuilt exact consumption receipt.'); }
            $exact=array_column($withdrawalReceipt['inputs']['lots'],null,'lot_id');
            $left = Numbers::sub($d['amount'], Lots::fee($d, $d['currency']));
            $lots = [];$moved=[];$movedCosts=[];
            foreach (Numbers::decode($w['lot_consumptions_json']) as $key => $quantity) {
                $lot = $sources[$key] ?? throw new RuntimeException('Transfer source lot is missing.');
                $take = Numbers::min($quantity, $left);
                if (bccomp($take, '0', 24) === 0) {
                    continue;
                }
                $rate = null;
                if ($lot['acquisition_cost'] !== null && $lot['quote_currency'] !== $targetMarket['quote_currency']) {
                    $rate = $dm['m3']['fx_rates'][$lot['quote_currency']] ?? null;
                    if ($rate === null || !empty($rate['requires_confirmation']) || ($rate['quote'] ?? null) !== $targetMarket['quote_currency']) {
                        throw new TransferRateRequired($d['account_id']);
                    }
                    $rate['price'] = Ledger::decimal($rate['price'], true);
                }
                $id=hash('sha256',$withdrawal.'|'.$key);
                $split=Profit::calculator()->split(['lot'=>$exact[$key]??throw new RuntimeException('Missing transfer source basis.'),
                    'quantity'=>$take,'destination_lot_id'=>'operation:'.$deposit.':'.$id,'destination_scope_id'=>$d['account_id']]);
                $fragment=$split['destination'];
                $moved[$key]=$take;$movedCosts[$key]=$fragment['remaining_cost'];
                $cost=$fragment['remaining_cost'];$originalCost=$fragment['acquisition_cost'];
                if ($rate!==null && $cost!==null) {
                    $cost=Numbers::decimal(bcmul($cost,$rate['price'],24));
                    $originalCost=Numbers::decimal(bcmul($originalCost,$rate['price'],24));
                }
                // Validate the converted fragment before persisting. A conversion whose
                // rounding cannot represent the original ratio must be reviewed, never guessed.
                Profit::calculator()->consume(['scope_id'=>$d['account_id'],'base_currency'=>$d['currency'],
                    'quote_currency'=>$targetMarket['quote_currency'],'base_debit'=>'0','lots'=>[array_replace($fragment,[
                        'quote_currency'=>$targetMarket['quote_currency'],'remaining_cost'=>$cost,'acquisition_cost'=>$originalCost])]]);
                $lots[] = ['id'=>$id,'quantity'=>$take,
                    'unit_cost'=>$originalCost===null?null:Numbers::decimal(bcdiv($originalCost,$fragment['acquisition_quantity'],24)),
                    'cost_amount'=>$cost,'acquisition_quantity'=>$fragment['acquisition_quantity'],'acquisition_cost'=>$originalCost,
                    'lifo_key'=>$fragment['lifo_key'],'basis_id'=>$fragment['basis_id'],'profit_transfer'=>$split,
                    'acquired_at'=>$lot['acquired_at'],'origin'=>['kind'=>'transfer','source_account'=>$w['account_id'],'source_key'=>$key,
                        'withdrawal_id'=>$withdrawal,'inventory_market_id'=>$lot['inventory_market_id'],'quote_currency'=>$lot['quote_currency'],
                        'original_unit_cost'=>$lot['unit_cost'],'conversion'=>$rate,'acquisition'=>$lot['origin']??[]]];
                $left = Numbers::sub($left, $take);
                if (bccomp($left, '0', 24) === 0) {
                    break;
                }
            }
            if (bccomp($left, '0', 24) !== 0) {
                throw new RuntimeException('Transfer inventory is incomplete.');
            }
            $feeLots=[];$feeQuantity='0';
            foreach($withdrawalReceipt['matches'] as $match){
                $key=$match['lot_id'];$quantity=Numbers::sub($match['quantity'],$moved[$key]??'0');
                if($quantity==='0'){continue;}$feeQuantity=Numbers::add($feeQuantity,$quantity);
                $cost=$match['cost']===null || ($movedCosts[$key]??'0')===null?null:Numbers::sub($match['cost'],$movedCosts[$key]??'0');
                $feeLots[]=['source_key'=>$key,'quantity'=>$quantity,'cost'=>$cost,'quote_currency'=>$match['quote_currency']];
            }
            $expectedFees=Numbers::add(Lots::fee($w,$w['currency']),Lots::fee($d,$d['currency']));
            if(bccomp($feeQuantity,$expectedFees,24)!==0){throw new RuntimeException('Transfer fee consumption does not conserve inventory.');}
            if ((Numbers::decode($w['metadata_json'])['m3']['transfer']['fee_consumptions']??null)===$feeLots && $alreadyLinked && ($dm['m3']['acquisition_lots'] ?? null) === $lots
                && (Numbers::decode($d['metadata_json'])['m3']['transfer']['profit']??null)==Profit::identity() && (Numbers::decode($d['metadata_json'])['m3']['transfer']['semantics']??null)===FinancialSemantics::VERSION) {
                $this->rememberLink($w,$d);
                return ['linked' => true,'idempotent' => true];
            }
            $transferId = hash('sha256', $withdrawal.'|'.$deposit);
            $at = gmdate('c');
            $wm['m3']['transfer'] = ['id' => $transferId,'counterpart' => $deposit,'approved' => $approved,'at' => $at,'profit'=>Profit::identity(),'semantics'=>FinancialSemantics::VERSION];
            $dm['m3']['transfer'] = ['id' => $transferId,'counterpart' => $withdrawal,'approved' => $approved,'at' => $at,'profit'=>Profit::identity(),'semantics'=>FinancialSemantics::VERSION];
            $wm['m3']['transfer']['fee_consumptions']=$feeLots;
            $dm['m3']['basis_audit'][] = ['at' => $at,'previous_basis' => $d['price_basis'],'previous_lots' => $dm['m3']['acquisition_lots'] ?? null,'reason' => 'linked_transfer'];
            $dm['m3']['acquisition_lots'] = $lots;
            foreach ([[$w,$wm],[$d,$dm]] as [$row,$meta]) {
                $this->accounting->execute('UPDATE operations SET metadata_json=? WHERE id=?', [Numbers::json($meta),$row['id']]);
                $this->accounting->touch($row['account_id'], $row['market_id']);
            }
            (new AccountingReplay($this->db))->rememberRebuild($w['account_id']);
            if($this->deferredDestinations!==null){$this->deferredDestinations[$d['account_id']]=true;}else{$this->accounting->rebuildIfChanged($d['account_id']);}
            $this->rememberLink($this->accounting->rows('SELECT * FROM operations WHERE id=?',[$withdrawal])[0],$this->accounting->rows('SELECT * FROM operations WHERE id=?',[$deposit])[0]);
            if (!$refresh) {
                $this->refreshLinked([$d['account_id']]);
            }
            return ['linked' => true,'transfer_id' => $transferId,'withdrawal' => $withdrawal,'deposit' => $deposit,'lots' => count($lots)];
        });
    }
}

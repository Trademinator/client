<?php

declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;
use Trademinator\Client\M1\Ledger;

final class Transfers
{
    private Accounting $accounting;
    public function __construct(private Database $db, private array $settings, private ?string $dataDir = null)
    {
        $this->accounting = new Accounting($db);
    }
    private function source(): Database
    {
        if ($this->dataDir!==null && (new History($this->db,$this->dataDir))->hasArchives()) {
            // Matching needs immutable operation evidence, not a new accounting projection.
            return (new History($this->db,$this->dataDir))->expand(false);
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
            $p->exec('CREATE INDEX IF NOT EXISTS transfer_candidate_window ON operations(kind,currency,occurred_at,id)');
            $withdrawals=$p->query("SELECT * FROM operations WHERE kind='withdrawal' ORDER BY occurred_at,id");
            $deposits=$p->prepare("SELECT * FROM operations WHERE kind='deposit' AND currency=? AND occurred_at>=? AND occurred_at<=? ORDER BY occurred_at,id");
            $pairs=[];$counts=[];
            foreach ($withdrawals as $w) {
                $wm=Numbers::decode($w['metadata_json'])['m3']??[];
                if (isset($wm['rounding_adjustment']) || isset($wm['transfer']) || isset($wm['evidence']['ndax_dust']) || isset($wm['evidence']['ndax_transfer']) || isset($wm['evidence']['exchange_event'])) { continue; }
                $at=Numbers::ms($w['occurred_at']);$window=$this->settings['transfer_window_ms'];
                $deposits->execute([$w['currency'],Numbers::iso(max(0,$at-$window-1)),Numbers::iso($at+$window+1)]);
                foreach ($deposits as $d) {
                    $dm=Numbers::decode($d['metadata_json'])['m3']??[];$e=$dm['evidence']??[];
                    if ($d['account_id']===$w['account_id'] || isset($dm['rounding_adjustment']) || isset($dm['transfer']) || isset($e['ndax_dust']) || isset($e['ndax_transfer']) || isset($e['income']) || isset($e['exchange_event'])) { continue; }
                    $score=$this->score($w,$d);
                    if ($score<$this->settings['transfer_medium_score']) { continue; }
                    $pairs[]=['withdrawal'=>$w['id'],'deposit'=>$d['id'],'score'=>$score];
                    $counts[$w['id']]=($counts[$w['id']]??0)+1;$counts[$d['id']]=($counts[$d['id']]??0)+1;
                }
                $deposits->closeCursor();
            }
            foreach ($pairs as &$pair) {
                $pair['confidence']=$pair['score']>=$this->settings['transfer_high_score'] && $counts[$pair['withdrawal']]===1 && $counts[$pair['deposit']]===1?'high':'medium';
            }unset($pair);
            $cache->put('candidates',$token,$pairs);
            return $pairs;
        });
    }
    private function score(array $w, array $d): int
    {
        $a = Numbers::decode($w['metadata_json'])['m3']['evidence'] ?? [];
        $b = Numbers::decode($d['metadata_json'])['m3']['evidence'] ?? [];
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
    public function autoLink(): array
    {
        $linked = [];
        $this->upgradeLinked();
        foreach ($this->candidates() as $candidate) {
            if ($candidate['confidence'] !== 'high') {
                continue;
            }
            try {
                $linked[] = $this->link($candidate['withdrawal'], $candidate['deposit'], false);
            } catch (RuntimeException $error) {
                $linked[] = $candidate + ['linked' => false,'reason' => $error->getMessage()];
            }
        }
        return $linked;
    }
    public function upgradeLinked(): void
    {
        $this->db->transaction(function():void {
            $cache=$this->cache();$context=[$this->dataDir,Profit::identity(),FinancialSemantics::VERSION];$token=$cache->token($context);
            if ($cache->get('upgraded',$token)!==null) { return; }
            foreach ($this->operations() as $operation) {
                $m=Numbers::decode($operation['metadata_json'])['m3']??[];
                if (isset($m['transfer']) && (($m['transfer']['profit']??null)!=Profit::identity() || ($m['transfer']['semantics']??null)!==FinancialSemantics::VERSION)) { $this->refreshLinked();break; }
            }
            $cache->put('upgraded',$cache->token($context),[]);
        });
    }

    private function refreshLinked(): void
    {
        $pairs = [];
        foreach ($this->operations() as $op) {
            if ($op['kind']!=='withdrawal') { continue; }
            $link = Numbers::decode($op['metadata_json'])['m3']['transfer'] ?? null;
            if ($link !== null) {
                $pairs[] = [$op['id'],$link['counterpart'],(bool)$link['approved']];
            }
        }
        for ($pass = 0;$pass <= count($pairs);$pass++) {
            $changed = false;
            foreach ($pairs as [$withdrawal,$deposit,$approved]) {
                $result = $this->link($withdrawal, $deposit, $approved, true);
                $changed = $changed || !($result['idempotent'] ?? false);
            }
            if (!$changed) {
                return;
            }
        }
        throw new RuntimeException('Transfer cost provenance contains an unresolved dependency cycle.');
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
            if ($alreadyLinked && !$refresh && ($dm['m3']['transfer']['profit']??null)==Profit::identity() && ($dm['m3']['transfer']['semantics']??null)===FinancialSemantics::VERSION) {
                return ['linked' => true,'idempotent' => true];
            }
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
            $this->accounting->rebuild($w['account_id']);
            $w = $this->accounting->rows('SELECT * FROM operations WHERE id=?', [$withdrawal])[0];
            $wm = Numbers::decode($w['metadata_json']);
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
                        throw new RuntimeException('Transfer quote currencies differ; an audited historical conversion is required.');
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
            $this->accounting->rebuild($d['account_id']);
            if (!$refresh) {
                $this->refreshLinked();
            }
            return ['linked' => true,'transfer_id' => $transferId,'withdrawal' => $withdrawal,'deposit' => $deposit,'lots' => count($lots)];
        });
    }
}

<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\Database;

/**
 * A decision is bound to one verified set of immutable postings. Keep the same
 * audit on every leg so incomplete pairs cannot survive import or restoration.
 */
final class MovementDecisions
{
    private Accounting $sql;

    public function __construct(private Database $db)
    {
        $this->sql=new Accounting($db);
    }

    private function account(string $account): array
    {
        return $this->sql->rows('SELECT exchange,hard_t0_json,revision FROM exchange_accounts WHERE id=?',[$account])[0]
            ?? throw new RuntimeException('Unknown exchange account.');
    }

    private static function requireValid(bool $ok): void
    {
        if (!$ok) { throw new RuntimeException('Movement decision conflicts with ledger evidence.'); }
    }

    private function records(string $account,string $exchange): array
    {
        $cache=new WorkCache($this->db,'movement_decisions',['movement_reviews']);
        $token=$cache->token([$account,$exchange]);
        if (($saved=$cache->get($account,$token))!==null) { return $saved; }
        $records=$seen=[];
        foreach ($this->sql->rows("SELECT * FROM movement_reviews WHERE account_id=?
            AND source_kind='ledger_movement' AND evidence_json LIKE '%\"exchange_event\"%'",[$account]) as $row) {
            $record=Numbers::decode($row['evidence_json'])['exchange_event']??null;
            $event=$record['proposal']??null;
            $id=$record['id']??null;
            self::requireValid(is_array($event) && ($event['account']??null)===$account
                && ($event['exchange']??null)===$exchange && ($event['version']??null)===1
                && hash('sha256',Numbers::json($event))===$id && !empty($record['audit'])
                && is_array($record['audit']) && array_is_list($record['audit'])
                && (!isset($records[$id]) || $records[$id]===$record));
            $last=null;
            foreach ($record['audit'] as $entry) {
                self::requireValid(in_array($entry['actor']??null,['local_cli','local_web'],true) && is_string($entry['at']??null)
                    && is_string($entry['reason']??null) && trim($entry['reason'])!==''
                    && ($last===null || ($last['status']==='rejected' && $entry['status']==='confirmed')));
                $last=$entry;
            }
            self::requireValid(in_array($last['status']??null,['confirmed','rejected'],true)
                && $last['status']===$row['status'] && !isset($seen[$row['source_ref']]));
            $records[$id]=$record;
            $seen[$row['source_ref']]=[$id,$row['currency'],$row['direction'],$row['amount'],$row['at']];
        }
        foreach ($records as $id=>$record) {
            foreach ($record['proposal']['postings'] as $leg) {
                self::requireValid(($seen[$leg['source_ref']]??null)===[$id,$leg['currency'],$leg['direction'],
                    $leg['amount'],Numbers::iso($leg['timestamp'])]);
                unset($seen[$leg['source_ref']]);
            }
        }
        self::requireValid(!$seen);
        $cache->put($account,$token,$records);
        return $records;
    }

    private function proposals(string $account,array $batch): array
    {
        $scope=$this->account($account);
        $proposals=MovementProposals::discover($account,$scope['exchange'],$batch);
        $saved=$this->records($account,$scope['exchange']);
        $cutoff=Numbers::decode($scope['hard_t0_json'])['cutoff_ms']??-1;
        foreach ($saved as $id=>$record) {
            // A promoted Hard H0 owns the complete prefix, never half a pair.
            if (max(array_column($record['proposal']['postings'],'timestamp'))<=$cutoff) {
                self::requireValid(!isset($proposals[$id]));
                continue;
            }
            self::requireValid(($proposals[$id]??null)===$record['proposal']);
        }
        $result=[];
        foreach ($proposals as $id=>$event) {
            $result[$id]=$saved[$id]??['id'=>$id,'proposal'=>$event,'audit'=>[]];
        }
        return $result;
    }

    private static function status(array $record): string
    {
        return $record['audit'][array_key_last($record['audit'])]['status']??'pending';
    }

    private static function token(array $record,string $action): string
    {
        return hash('sha256',Numbers::json(['movement-decision-v1',$action,$record]));
    }

    private static function project(array $record,bool $private,bool $actions): array
    {
        $event=$record['proposal'];
        $status=self::status($record);
        $item=['ref'=>substr($record['id'],0,16),'kind'=>$event['kind'],'rule'=>$event['rule'],
            'status'=>$status,'facts'=>$event['facts'],'postings'=>[]];
        foreach ($event['postings'] as $leg) {
            $item['postings'][]=['ref'=>substr($leg['source_ref'],0,16),'currency'=>$leg['currency'],
                'direction'=>$leg['direction'],'date'=>gmdate('Y-m-d',intdiv($leg['timestamp'],1000))]
                +($private?['amount'=>$leg['amount'],'at'=>Numbers::iso($leg['timestamp'])]:[]);
        }
        if ($private && $actions && $status!=='confirmed') {
            $item['confirm_token']=self::token($record,'confirm');
            if ($status==='pending') { $item['reject_token']=self::token($record,'reject'); }
        }
        if (!$actions) {
            $item['audit']=array_map(static fn($entry)=>$private?$entry:array_intersect_key($entry,
                array_flip(['at','status','actor'])),$record['audit']);
        }
        return $item;
    }

    public function history(string $account,bool $private=false): array
    {
        $records=$this->records($account,$this->account($account)['exchange']);
        return array_map(static fn($record)=>self::project($record,$private,false),array_values($records));
    }

    public function decide(string $account,array $batch,string $action,string $token,string $reason,string $actor='local_cli'): array
    {
        return $this->decideMany($account,$batch,$action,[$token],$reason,$actor)[0];
    }

    /** Validate the entire selection against one snapshot and advance the revision once. */
    public function decideMany(string $account,array $batch,string $action,array $tokens,string $reason,string $actor):array
    {
        $reason=trim($reason);
        if (!in_array($actor,['local_cli','local_web'],true) || !in_array($action,['confirm','reject'],true)
            || !array_is_list($tokens) || !$tokens || count($tokens)>100
            || (count($tokens)>1 && ($action!=='confirm' || $actor!=='local_web'))
            || $reason==='' || strlen($reason)>512 || preg_match('/[[:cntrl:]]/u',$reason)!==0) {
            throw new RuntimeException('Supply the exact movement action token and a short audit reason.');
        }
        foreach ($tokens as $token) {
            self::requireValid(is_string($token) && preg_match('/^[a-f0-9]{64}$/D',$token)===1);
        }
        return $this->db->transaction(function () use ($account,$batch,$action,$tokens,$reason,$actor): array {
            $selected=[];
            foreach ($this->proposals($account,$batch) as $record) {
                $expected=self::token($record,$action);
                foreach ($tokens as $token) {
                    if (hash_equals($expected,$token)) { $selected[]=$record; break; }
                }
            }
            if (count($selected)!==count($tokens)) {
                throw new RuntimeException('Movement approval is stale, unavailable or for a different action. Review again.');
            }
            $result=[];
            foreach ($selected as $record) {
                $before=self::status($record);
                self::requireValid($before!=='confirmed' && ($action==='confirm' || $before==='pending'));
                $legs=$record['proposal']['postings'];
                // Materialize only the affected review rows. No financial imports.
                (new MovementReviews($this->db))->observeLedgerMovements($account,[
                    'complete'=>true,'unclassified_movements'=>$legs]);
                $state=$action==='confirm'?'confirmed':'rejected';
                $now=gmdate('c');
                $record['audit'][]=['status'=>$state,'at'=>$now,'actor'=>$actor,'reason'=>$reason];
                foreach ($legs as $leg) {
                    $prior=$this->sql->rows("SELECT * FROM movement_reviews WHERE account_id=? AND source_kind='ledger_movement'
                        AND source_ref=?",[$account,$leg['source_ref']]);
                    self::requireValid(count($prior)===1 && $prior[0]['currency']===$leg['currency']
                        && in_array($prior[0]['status'],['pending_confirmation','rejected'],true));
                    $evidence=Numbers::decode($prior[0]['evidence_json']);
                    $evidence['exchange_event']=$record;
                    $this->sql->execute("UPDATE movement_reviews SET status=?,evidence_json=?,updated_at=? WHERE id=?",
                        [$state,Numbers::json($evidence),$now,$prior[0]['id']]);
                }
                $result[]=self::project($record,false,false);
            }
            $this->sql->touch($account);
            return $result;
        });
    }

    /**
     * Recompute from current evidence on each replay, including on disposable
     * qualification copies. The private original enables a second validation
     * at ingestion after asynchronous pricing. No operation is released if
     * even one observed movement is unresolved.
     */
    public function prepare(string $account,array $batch,bool $private=false): array
    {
        $input=$batch['movement_input']??null;
        $existing=[];
        foreach ($batch['operations']??[] as $op) {
            if (isset($op['exchange_event']) || preg_match('/^(deposit|withdrawal):exchange-event:/D',$op['id']??'')) {
                self::requireValid($input!==null && !isset($existing[$op['id']]));
                $existing[$op['id']]=$op;
            }
        }
        if ($input!==null) {
            $batch['unclassified_movements']=$input;
            if (isset($batch['kraken_ledger_review_count'])) { $batch['kraken_ledger_review_count']=count($input); }
        }
        $records=$this->proposals($account,$batch);
        if (!$records) {
            self::requireValid(!$existing && $input===null);
            return $batch;
        }
        $review=$resolved=$ops=[];
        foreach ($records as $id=>$record) {
            $review[]=self::project($record,$private,true);
            if (self::status($record)!=='confirmed') { continue; }
            foreach ($record['proposal']['postings'] as $leg) { $resolved[$leg['source_ref']]=true; }
            $ops+=MovementProposals::operations($id,$record['proposal']);
        }
        $batch['movement_input']=$batch['unclassified_movements'];
        $remaining=array_values(array_filter($batch['movement_input'],
            static fn($r)=>!isset($resolved[$r['source_ref']])));
        $batch['unclassified_movements']=$remaining;
        $batch['movement_proposals']=$review;
        $batch['operator_confirmed_postings']=count($resolved);
        if (isset($batch['kraken_ledger_review_count'])) {
            $batch['kraken_ledger_review_count']=count($remaining);
            $batch['kraken_ledger_reviews']=array_map(KrakenMovements::project(...),array_slice($remaining,0,100));
        }
        if ($remaining) { $ops=[]; }
        if ($input!==null) {
            self::requireValid($existing===$ops);
        } else {
            foreach ($ops as $op) { $batch['operations'][]=$op; }
        }
        return $batch;
    }
}

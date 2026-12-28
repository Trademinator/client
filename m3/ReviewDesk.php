<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Database,Ledger};

/** Only the daemon retains private decision tokens. A request is consumed by one fresh M3 capture. */
final class ReviewDesk
{
    private array $proposals=[],$queued=[],$deferred=[],$outcome=[];
    private readonly string $secret;
    private array $receipts=[];
    private const RECEIPT_TTL_NS=3600_000_000_000;
    public function __construct(private readonly Database $db)
    {
        $this->secret=random_bytes(32);
    }

    private function ticket(string $id,string $action,string $token):string
    {
        return hash_hmac('sha256',Numbers::json([$id,$this->db->revision($id),$action,$token]),$this->secret);
    }

    private function transfers(string $id):array
    {
        $pending=(new TransferReviews($this->db))->pending($id,1000);
        foreach ($pending['items'] as &$item) {
            if ($item['reason']==='ndax_transfer_reference' && $item['kind']==='deposit') {
                $item['acknowledge']=$this->ticket($id,'acknowledge',$item['ref']);
            }
        }
        return $pending;
    }

    public function view(string $id,array $state,int $page):array
    {
        $items=[];$covered=[];
        foreach ($this->proposals[$id]??[] as $p) {
            if ($p['status']==='confirmed') { continue; }
            foreach ($p['postings'] as $leg) { $covered[$leg['ref']]=true; }
            foreach (['confirm','reject'] as $action) {
                if (isset($p[$action.'_token'])) { $p[$action]=$this->ticket($id,$action,$p[$action.'_token']); }
                unset($p[$action.'_token']);
            }
            $items[]=['type'=>'proposal']+$p;
        }
        $pending=(new MovementReviews($this->db))->pending($id,1000);
        foreach ($pending['items'] as $row) {
            if ($row['source_kind']==='inventory_shortfall') {
                $items[]=['type'=>'gap','currency'=>$row['currency'],'amount'=>$row['minimum_unexplained_amount'],
                    'at'=>$row['required_by'],'ref'=>substr($row['ref'],0,16)];
            } elseif (!isset($covered[substr($row['source_ref'],0,16)])) {
                $items[]=['type'=>'movement','ref'=>substr($row['ref'],0,16)]+array_intersect_key($row,
                    array_flip(['currency','amount','occurred_at','direction','reason','status','movement_kind']));
            }
        }
        $transfers=$this->transfers($id);
        foreach ($transfers['items'] as $row) {
            $items[]=['type'=>'transfer','ref'=>substr($row['ref'],0,16)]+array_intersect_key($row,
                array_flip(['currency','amount','occurred_at','kind','reason','acknowledge']));
        }
        foreach ($state['discrepancies']??[] as $currency=>$diff) {
            $items[]=['type'=>'balance','currency'=>$currency,'expected'=>$diff['expected'],'actual'=>$diff['actual']];
        }
        $pendingCount=count($items);
        foreach ((new MovementDecisions($this->db))->history($id,true) as $record) {
            $record['audit']=array_map(static fn($entry)=>array_intersect_key($entry,
                array_flip(['status','at','actor'])),$record['audit']);
            $items[]=['type'=>'history']+$record;
        }
        $last=$state['last_error']??$state['auth_error']??[];
        $weekly=$state['weekly_review']??[];
        [$docs,$exchange]=(new Conversions($this->db))->account($id);
        $conversions=[];
        foreach (Supplement::events($docs,$exchange) as $key=>$e) {
            if (!empty($e['retired'])) { continue; }
            $pendingCost=isset($e['inferred']) && empty($e['superseded']) && !isset($e['confirmed_ms']);
            $row=array_intersect_key($e,array_flip(['from','to','out','in','at','start','confirmed_ms']));
            $row['source']=!empty($e['superseded'])?'API':(isset($e['inferred'])?'balance_inference':'CSV');
            if ($pendingCost) { ++$pendingCount; $row['confirm_cost']=$this->ticket($id,'confirm_cost',$key); }
            $conversions[]=$row;
        }
        usort($conversions,static fn($a,$b)=>[isset($b['confirm_cost']),$b['at']]<=>[isset($a['confirm_cost']),$a['at']]);
        return ['conversions'=>array_slice($conversions,20*$page,20),'conversion_count'=>count($conversions),'account'=>$id,'state'=>$state['state'],'warning'=>$state['warning']??null,
            'error'=>array_intersect_key($last,array_flip(['stage','reason'])),
            'weekly'=>array_intersect_key($weekly,array_flip(['due_ms','last_success_ms','in_progress','blocked_symbols'])),
            'sync'=>array_intersect_key($state['sync']??[],array_flip(['in_progress','stage','requests_finished','elapsed_ms'])),
            'revision'=>$this->db->revision($id),'outcome'=>$this->outcome[$id]??null,'pending'=>$pendingCount,'page'=>$page,'total'=>count($items),
            'truncated'=>$pending['truncated']||$transfers['truncated'],'items'=>array_slice($items,20*$page,20)];
    }

    public function waiting(string $id):bool
    {
        return isset($this->receipts[$id]) || isset($this->queued[$id]) || isset($this->deferred[$id]);
    }

    /** A receipt belongs only to the sync during which it was submitted. */
    public function finishReceipt(string $id,?array $batch=null):void
    {
        $intent=$this->receipts[$id]??null;
        if (!$intent) { return; }
        unset($this->receipts[$id]);
        $this->outcome[$id]='review_failed';
        if (($batch['complete']??false)!==true || ($batch['movement_scope']['account']??null)!==$id
            || ($batch['movement_scope']['exchange']??null)!=='ndax') { return; }
        try {
            $this->db->transaction(function()use($id,$intent,$batch):void {
                $this->outcome[$id]='review_stale';
                if (hrtime(true)>=$intent['expires']) { return; }
                foreach ($batch['transfer_labels']??[] as $key=>$label) {
                    if (($label['reason']??null)!=='ndax_transfer_reference'
                        || ($label['status']??null)!=='pending_confirmation'
                        || hash('sha256',Numbers::json([$id,$key]))!==$intent['ref']) { continue; }
                    // Recompute the account/revision ticket and repeat all pending-row checks.
                    $this->request($id,'acknowledge',$intent['ticket'],'');
                    return;
                }
            });
        } catch (Throwable $error) {
            $this->outcome[$id]=$error->getMessage()==='review_stale'?'review_stale':'review_failed';
        }
    }

    /** Never consume a new confirmation in a capture already in flight. */
    public function resume(string $id,bool $blocked):bool
    {
        // An abandoned capture must never carry a receipt into another sync.
        $this->finishReceipt($id);
        if (!$this->waiting($id)) { return false; }
        $deferred=isset($this->deferred[$id]);
        $intent=$this->deferred[$id]??$this->queued[$id];
        unset($this->deferred[$id]);
        if ($blocked || hrtime(true)>=$intent['expires'] || $this->db->revision($id)!==$intent['revision']) {
            unset($this->queued[$id]);
            $this->outcome[$id]=$blocked?'review_failed':'review_stale';
            return false;
        }
        $this->queued[$id]=$intent;
        return $deferred;
    }

    public function failed(string $id):void
    {
        $this->finishReceipt($id);
        if (!isset($this->queued[$id])) { return; }
        unset($this->queued[$id]);
        $this->outcome[$id]='review_failed';
    }

    public function request(string $id,string $action,string|array $ticket,string $reason,bool $defer=false):array
    {
        if ($this->waiting($id)) { throw new RuntimeException('review_busy'); }
        if (is_array($ticket) && ($action!=='confirm' || !array_is_list($ticket) || !$ticket || count($ticket)>100)) {
            throw new RuntimeException('invalid_arguments');
        }
        if ($action==='confirm_cost') {
            return $this->db->transaction(function()use($id,$ticket):array {
                $store=new Conversions($this->db);
                [$docs]=$store->account($id);
                foreach ($docs as $digest=>$raw) {
                    if (!str_starts_with($digest,'@') || !hash_equals($this->ticket($id,'confirm_cost',substr($digest,1)),$ticket)) { continue; }
                    $e=Numbers::decode($raw);
                    if (isset($e['confirmed_ms']) || !empty($e['superseded'])) { break; }
                    $e['confirmed_ms']=(int)floor(microtime(true)*1000);
                    $docs[$digest]=Numbers::json($e);
                    (new Reconciler($this->db))->invalidate($id);
                    $store->save($id,$docs);
                    return ['outcome'=>$this->outcome[$id]='cost_confirmed'];
                }
                throw new RuntimeException('review_stale');
            });
        }
        if ($action==='acknowledge') {
            foreach ($this->transfers($id)['items'] as $item) {
                if (isset($item['acknowledge']) && hash_equals($item['acknowledge'],$ticket)) {
                    if ($defer) {
                        $this->receipts[$id]=['ticket'=>$ticket,'ref'=>$item['ref'],
                            'expires'=>hrtime(true)+self::RECEIPT_TTL_NS];
                        return ['outcome'=>$this->outcome[$id]='review_queued'];
                    }
                    (new TransferReviews($this->db))->acknowledgeNdax($id,$item['ref']);
                    return ['outcome'=>$this->outcome[$id]='review_acknowledged'];
                }
            }
            throw new RuntimeException('review_stale');
        }
        if ($action!=='refresh') {
            if (!in_array($action,['confirm','reject'],true) || trim($reason)==='' || strlen($reason)>512
                || preg_match('/[[:cntrl:]]/u',$reason)!==0) { throw new RuntimeException('invalid_arguments'); }
            $tickets=is_array($ticket)?$ticket:[$ticket];
            $chosen=[];
            foreach ($this->proposals[$id]??[] as $p) {
                $token=$p[$action.'_token']??null;
                if (!$token) { continue; }
                $expected=$this->ticket($id,$action,$token);
                foreach ($tickets as $value) {
                    if (is_string($value) && hash_equals($expected,$value)) { $chosen[]=$token; break; }
                }
            }
            if (count($chosen)!==count($tickets)) { throw new RuntimeException('review_stale'); }
        }
        $intent=compact('action','reason')+['tokens'=>$chosen??[],'revision'=>$this->db->revision($id),
            'expires'=>hrtime(true)+300000000000];
        if ($defer) { $this->deferred[$id]=$intent; }
        else { $this->queued[$id]=$intent; }
        return ['outcome'=>$this->outcome[$id]='review_queued'];
    }

    /** Called after generation checks while the ordinary financial lease is held. */
    public function capture(string $id,string $exchange,array $policy,array $batch):?int
    {
        $intent=$this->queued[$id]??null;
        unset($this->queued[$id],$this->proposals[$id]);
        if (!$intent && empty($batch['unclassified_movements'])) { return null; }
        $scope=$batch['movement_scope']??[];
        $context=(new Reconciler($this->db))->context($id,$policy);
        if (($batch['complete']??null)!==true || ($scope['account']??null)!==$id
            || ($scope['exchange']??null)!==$exchange || ($scope['since_ms']??null)!==$context['since_ms']
            || ($batch['since_ms']??null)!==$context['since_ms']) {
            if ($intent) { $this->outcome[$id]='review_failed'; }
            return null;
        }
        $annotated=null;
        $decisions=new MovementDecisions($this->db);
        try {
            if ($intent && $intent['action']!=='refresh') {
                $this->outcome[$id]='review_stale';
                if ($this->db->revision($id)===$intent['revision'] && hrtime(true)<$intent['expires']) {
                    $this->commit($id,$batch,$policy,$intent);
                    $annotated=$intent['revision'];
                    $this->outcome[$id]=$intent['action']==='confirm'?'review_confirmed':'review_rejected';
                }
            } elseif ($intent) { $this->outcome[$id]='review_refreshed'; }
            $this->proposals[$id]=$decisions->prepare($id,$batch,true)['movement_proposals']??[];
        } catch (Throwable) {
            if ($intent && !in_array($this->outcome[$id],['review_confirmed','review_rejected'],true)) {
                $this->outcome[$id]='review_failed';
            }
        }
        // MovementDecisions only writes review rows and advances the revision once.
        return $annotated;
    }

    private function commit(string $id,array $batch,array $policy,array $intent):void
    {
        $copy=new Database(':memory:');
        $ledger=new Ledger($copy);
        $ledger->restoreAccountSnapshot((new Ledger($this->db))->accountSnapshot($id,true));
        $preview=new MovementDecisions($copy);
        $args=[$id,$batch,$intent['action'],$intent['tokens'],$intent['reason'],'local_web'];
        $preview->decideMany(...$args);
        $prepared=$preview->prepare($id,$batch);
        if ($intent['action']==='confirm' && empty($prepared['unclassified_movements'])) {
            $reconciler=new Reconciler($copy);
            $reconciler->validateInventory($id,$prepared,$policy);
            $result=$reconciler->apply($id,$prepared,$policy);
            $state=$ledger->accountState($id);
            if (!$result['reconciled'] || !$state['inventory_balanced'] || !$state['reconciled']) {
                throw new RuntimeException('review_failed');
            }
        }
        $this->db->transaction(function()use($id,$intent,$args):void {
            if ($this->db->revision($id)!==$intent['revision'] || hrtime(true)>=$intent['expires']) {
                throw new RuntimeException('review_stale');
            }
            (new MovementDecisions($this->db))->decideMany(...$args);
        });
    }
}

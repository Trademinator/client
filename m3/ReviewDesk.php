<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Database,Ledger};

/** Only the daemon retains private decision tokens. A request is consumed by one fresh M3 capture. */
final class ReviewDesk
{
    private array $proposals=[],$queued=[],$outcome=[];
    private readonly string $secret;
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
        return ['account'=>$id,'state'=>$state['state'],'warning'=>$state['warning']??null,
            'error'=>array_intersect_key($last,array_flip(['stage','reason'])),
            'weekly'=>array_intersect_key($weekly,array_flip(['due_ms','last_success_ms','in_progress','blocked_symbols'])),
            'sync'=>array_intersect_key($state['sync']??[],array_flip(['in_progress','stage','requests_finished','elapsed_ms'])),
            'outcome'=>$this->outcome[$id]??null,'pending'=>$pendingCount,'page'=>$page,'total'=>count($items),
            'truncated'=>$pending['truncated']||$transfers['truncated'],'items'=>array_slice($items,20*$page,20)];
    }

    public function waiting(string $id):bool
    {
        return isset($this->queued[$id]);
    }

    public function failed(string $id):void
    {
        if (!$this->waiting($id)) { return; }
        unset($this->queued[$id]);
        $this->outcome[$id]='review_failed';
    }

    public function request(string $id,string $action,string $ticket,string $reason):array
    {
        if ($this->waiting($id)) { throw new RuntimeException('review_busy'); }
        if ($action==='acknowledge') {
            foreach ($this->transfers($id)['items'] as $item) {
                if (isset($item['acknowledge']) && hash_equals($item['acknowledge'],$ticket)) {
                    (new TransferReviews($this->db))->acknowledgeNdax($id,$item['ref']);
                    return ['outcome'=>$this->outcome[$id]='review_acknowledged'];
                }
            }
            throw new RuntimeException('review_stale');
        }
        if ($action!=='refresh') {
            if (!in_array($action,['confirm','reject'],true) || trim($reason)==='' || strlen($reason)>512
                || preg_match('/[[:cntrl:]]/u',$reason)!==0) { throw new RuntimeException('invalid_arguments'); }
            foreach ($this->proposals[$id]??[] as $p) {
                $token=$p[$action.'_token']??null;
                if ($token && hash_equals($this->ticket($id,$action,$token),$ticket)) {
                    $chosen=$token;
                    break;
                }
            }
            if (!isset($chosen)) { throw new RuntimeException('review_stale'); }
        }
        $this->queued[$id]=compact('action','reason')+['token'=>$chosen??null,'revision'=>$this->db->revision($id),
            'expires'=>hrtime(true)+300000000000];
        return ['outcome'=>$this->outcome[$id]='review_queued'];
    }

    /** Called after generation checks while the ordinary financial lease is held. */
    public function capture(string $id,string $exchange,array $policy,array $batch):void
    {
        $intent=$this->queued[$id]??null;
        unset($this->queued[$id],$this->proposals[$id]);
        if (!$intent && empty($batch['unclassified_movements'])) { return; }
        $scope=$batch['movement_scope']??[];
        $context=(new Reconciler($this->db))->context($id,$policy);
        if (($batch['complete']??null)!==true || ($scope['account']??null)!==$id
            || ($scope['exchange']??null)!==$exchange || ($scope['since_ms']??null)!==$context['since_ms']
            || ($batch['since_ms']??null)!==$context['since_ms']) {
            if ($intent) { $this->outcome[$id]='review_failed'; }
            return;
        }
        $decisions=new MovementDecisions($this->db);
        try {
            if ($intent && $intent['action']!=='refresh') {
                $this->outcome[$id]='review_stale';
                if ($this->db->revision($id)===$intent['revision'] && hrtime(true)<$intent['expires']) {
                    $this->commit($id,$batch,$policy,$intent);
                    $this->outcome[$id]=$intent['action']==='confirm'?'review_confirmed':'review_rejected';
                }
            } elseif ($intent) { $this->outcome[$id]='review_refreshed'; }
            $this->proposals[$id]=$decisions->prepare($id,$batch,true)['movement_proposals']??[];
        } catch (Throwable) {
            if ($intent && !in_array($this->outcome[$id],['review_confirmed','review_rejected'],true)) {
                $this->outcome[$id]='review_failed';
            }
        }
    }

    private function commit(string $id,array $batch,array $policy,array $intent):void
    {
        $copy=new Database(':memory:');
        $ledger=new Ledger($copy);
        $ledger->restoreAccountSnapshot((new Ledger($this->db))->accountSnapshot($id,true));
        $preview=new MovementDecisions($copy);
        $args=[$id,$batch,$intent['action'],$intent['token'],$intent['reason'],'local_web'];
        $preview->decide(...$args);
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
            (new MovementDecisions($this->db))->decide(...$args);
        });
    }
}

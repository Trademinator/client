<?php
declare(strict_types=1);

namespace Trademinator\Client\M3;

use Closure;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Config,Database,Ledger,Paths};
use Trademinator\Client\M5\{CcxtSnapshot,QualificationLedger};

/** Operator CLI. A decision changes review annotations only. Exchange access is read-only. */
final class MovementCommand
{
    public static function run(Config $config,string $command,array $options,?Closure $capture=null): array
    {
        $action=match ($command) {
            'movement-confirm'=>'confirm','movement-reject'=>'reject',
            'movement-review','movement-history'=>null,
            default=>throw new RuntimeException('Invalid movement command.'),
        };
        $exchange=$options['exchange']??'';
        $allowed=['exchange','account','config','data-dir',...($action===null?['details']:['approve','reason'])];
        if (array_diff(array_keys($options),$allowed) || !preg_match('/^[a-z][a-z0-9]{1,40}$/D',$exchange)
            || (isset($options['details']) && $options['details']!=='yes')) {
            throw new RuntimeException('Supply --exchange=ID and valid movement options. See help.');
        }
        if ($action!==null && (!preg_match('/^[a-f0-9]{64}$/D',$options['approve']??'') || trim($options['reason']??'')==='')) {
            throw new RuntimeException('Use the matching private action token and a nonempty --reason.');
        }
        $private=isset($options['details']);
        $report=['exchange'=>$exchange,'exchange_read_only'=>true,'private_details'=>$private,
            'source_financial_operations_written'=>0,'live_execution_qualified'=>false,
            'exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0];
        $path=$config->dataDir.'/client.sqlite';
        $lock=$copy=$reader=null;
        try {
            if ($action!==null) { $lock=(new Paths($config))->acquireLock(); }
            $copy=new QualificationLedger($path);
            $db=$copy->database();
            $decisions=new MovementDecisions($db);
            if ($command==='movement-history') {
                $accounts=(new Accounting($db))->rows('SELECT id FROM exchange_accounts WHERE exchange=?',[$exchange]);
                $ids=array_column($accounts,'id');
                $id=$options['account']??(count($ids)===1?$ids[0]:null);
                if (!in_array($id,$ids,true)) { throw new RuntimeException('Select one existing account with --account.'); }
                return $report+['history'=>$decisions->history($id,$private),'source_ledger_modified'=>false];
            }
            [$settings,$policy]=$copy->resolveAccount($config,$exchange,$options['account']??null);
            $id=$policy['account_id'];
            $reconciler=new Reconciler($db);
            $context=$reconciler->context($id,$policy);
            $context['transfer_since_ms']=$context['since_ms'];
            $revision=$db->revision($id);
            try {
                $capture??=($reader=CcxtSnapshot::create($exchange,$settings,$policy));
                $batch=$capture($id,$context);
            } catch (Throwable $error) {
                $safe=SyncDiagnostics::describe($error,$exchange);
                throw new RuntimeException('Movement snapshot unavailable ('.$safe['reason'].'). No decision saved.');
            } finally { $reader?->close(); }
            if (($batch['complete']??false)!==true || ($batch['movement_scope']['account']??null)!==$id
                || ($batch['movement_scope']['exchange']??null)!==$exchange
                || ($batch['movement_scope']['since_ms']??null)!==$context['since_ms']) {
                throw new RuntimeException('Incomplete or incorrectly scoped movement snapshot.');
            }
            if ($action!==null) {
                // Revalidate the action against the fresh capture before opening the real ledger for writes.
                $decisions->decide($id,$batch,$action,$options['approve'],$options['reason']);
            }
            $prepared=$decisions->prepare($id,$batch,$private);
            $remaining=count($prepared['unclassified_movements']??[]);
            $report+=['history_boundary_ms'=>$context['since_ms'],'unresolved_postings'=>$remaining,
                'status'=>$remaining>0?'needs_review':'no_unresolved_postings',
                'proposal_count'=>count($prepared['movement_proposals']??[]),
                'proposals'=>$prepared['movement_proposals']??[],'operator_confirmed_postings'=>$prepared['operator_confirmed_postings']??0];
            if ($action===null) { return $report+['source_ledger_modified'=>false]; }
            if ($remaining===0 && $action==='confirm') {
                // Run the real inventory and Comptability algorithms on a consistent private copy.
                // Failures roll back this proposed final decision before any source write.
                try {
                    $reconciler->validateInventory($id,$prepared,$policy);
                    $result=$reconciler->apply($id,$prepared,$policy);
                    $state=(new Ledger($db))->accountState($id);
                    if (!$result['reconciled'] || !$state['inventory_balanced'] || !$state['reconciled']) {
                        throw new RuntimeException('Reviewed movements do not reconcile the wallet.');
                    }
                    $report+=['financial_replay'=>'isolated_reconciled','markets_with_unknown_cost'=>
                        count(array_filter($state['markets'],static fn($s)=>!$s['acquisition_cost_known']))];
                } catch (Throwable $e) {
                    throw new RuntimeException('Isolated replay failed ('.SyncDiagnostics::describe($e,$exchange)['reason'].'). No decision saved.');
                }
            } else { $report['financial_replay']='not_run_unresolved_movements'; }
            $live=new Database($path);
            $decision=$live->transaction(static function () use ($live,$id,$revision,$batch,$action,$options): array {
                if ($live->revision($id)!==$revision) { throw new RuntimeException('Account changed. Review movements again.'); }
                return (new MovementDecisions($live))->decide($id,$batch,$action,$options['approve'],$options['reason']);
            });
            return $report+['decision'=>$decision,'source_ledger_modified'=>true,'reconciliation_required'=>true];
        } finally {
            unset($db,$reconciler,$decisions);
            $copy?->close();
            if (is_resource($lock)) { flock($lock,LOCK_UN);fclose($lock); }
        }
    }
}

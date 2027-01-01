<?php
declare(strict_types=1);
namespace Trademinator\Client\M5;

use RuntimeException;
use Trademinator\Client\M3\Profit;
use Trademinator\Client\M4\Decimal as D;

/**
 * Versioned, transport-free decision projection against prepared M3 accounting.
 * This is not the frozen M4 fill simulator and cannot qualify exchange execution.
 */
final class PaperDecision
{
    public const VERSION='m5-paper-decisions-v2';
    public const LEGACY_ENGINE_VERSION='m4-paper-v1';

    public function __construct(private readonly AccountingPort $accounting,private readonly ?StrategyLedger $ledger=null) {}

    /**
     * Reproduce a captured decision only with its original strategy contract and
     * exact input digest. The caller still supplies current prepared accounting;
     * a capture is not an archived financial ledger or an execution permission.
     */
    public function replay(array $capture):array
    {
        $this->assertLedgerScope();
        Profit::assertIdentity($capture['profit']??null);
        if (($capture['strategy_version']??null)!==Strategy::VERSION
            || !is_string($capture['input_sha256']??null)
            || !preg_match('/^[a-f0-9]{64}$/D',$capture['input_sha256'])) {
            throw new RuntimeException('Unsupported or incomplete strategy decision capture.');
        }
        $input=['profit'=>Profit::identity(),'strategy_version'=>Strategy::VERSION];
        foreach (['market','signal','rules','balances','evidence','context'] as $field) {
            if (!is_array($capture[$field]??null)) { throw new RuntimeException('Strategy decision capture is incomplete.'); }
            $input[$field]=$capture[$field];
        }
        $m=Journal::market($input['market']);
        if (array_diff_key($input['market'],$m)!==[]) { throw new RuntimeException('Strategy decision market scope is invalid.'); }
        if (!hash_equals($capture['input_sha256'],self::digest($input))) {
            throw new RuntimeException('Strategy decision input digest does not match.');
        }
        $subscription=$capture['subscription']??null;
        if (!is_string($subscription) || $subscription===''
            || $subscription!==($input['signal']['evidence']['detail']['market']['subscription_id']??null)
            || !array_key_exists('campaign',$input['evidence'])) {
            throw new RuntimeException('Strategy decision capture lacks bound local provenance.');
        }
        $local=['fingerprint'=>$input['evidence']['local_fingerprint']??null,
            'quote_markets'=>$input['evidence']['quote_markets']??null,
            'campaign'=>$input['evidence']['campaign'],'subscription_id'=>$subscription];
        $this->accounting->assertCurrent($m);
        $this->ledger->assertCurrent($m,$local);
        $report=$this->plan($input['market'],$input['signal'],$input['rules'],$input['balances'],$input['evidence'],$input['context']);
        $this->ledger->assertCurrent($m,$local);
        $this->accounting->assertCurrent($m);
        return $report+['capture_ledger_verified'=>true];
    }

    /**
     * The caller retains ownership of the prepared accounting snapshot. No
     * reconciliation, invalidation, exchange I/O or financial writes occur here.
     * Backup is projected only under the stated Main-acceptance assumption.
     */
    public function plan(array $market,array $signal,array $rules,array $balances,array $evidence,array $context):array
    {
        if ($this->ledger!==null) { $this->assertLedgerScope(); }
        $m=Journal::market($market);
        if (isset($evidence['version']) || isset($evidence['state']) || isset($evidence['fills'])
            || isset($evidence['lots']) || isset($evidence['orders'])) {
            throw new RuntimeException('Supply current strategy evidence, not a saved paper engine state.');
        }
        $this->accounting->assertCurrent($m);
        $candidates=Strategy::candidates($m,$signal,$rules,$evidence,$context);
        $side=$signal['action']??null;
        if ($side==='hodl') { $side='hold'; }
        if (!in_array($side,['buy','sell','hold'],true)) { throw new RuntimeException('Invalid paper decision signal.'); }
        $expires=$context['next_evaluation_ms']??null;
        if (!is_int($expires)) { throw new RuntimeException('Paper decision requires the authoritative evaluation deadline.'); }
        $free=[];
        foreach ($balances as $currency=>$row) {
            $free[$currency]=D::value($row['free']??null);
        }
        $orders=[];$reservedBase='0';$mainPrice=null;
        [$base]=explode('/',$m['symbol']);
        $pairRemaining=null;
        foreach (['main','backup'] as $role) {
            if ($role==='backup' && ($evidence['policy']??'two_order')==='two_order') {
                $main=$candidates['main'];
                $signalData=$signal['evidence']['detail']['market']['signal']??[];
                $eligible=fn(string $price)=>Planner::make($m,$rules,['price'=>$price]+$main,$side,'backup',
                    $expires,$free,$this->accounting,$reservedBase,$pairRemaining)!==null;
                $price=(new BackupSession())->choose($signalData,$side,$mainPrice,$rules['tick_size'],
                    $evidence['book'][$side==='buy'?'bids':'asks'],$context['now_ms'],$expires,$eligible);
                if ($price===null) { break; }
                $candidates['backup']=['price'=>$price]+$main;
            }
            if ($side==='hold' || !isset($candidates[$role])) { break; }
            $this->accounting->assertCurrent($m);
            $order=Planner::make($m,$rules,$candidates[$role],$side,$role,$expires,$free,$this->accounting,$reservedBase,$pairRemaining);
            if ($order===null) { break; }
            if ($role==='backup' && ($side==='buy'?D::cmp($order['price'],$mainPrice)>=0:D::cmp($order['price'],$mainPrice)<=0)) { break; }
            $orders[]=$order;
            if ($role==='main' && $side==='buy') {
                $main=$candidates['main'];
                $cap=TwoOrder::budget($free[$order['reserve_currency']],'0',$main['quote_markets'],$main['risk_factor'],$main['allocation_share']??null)['cap'];
                $pairRemaining=D::max('0',D::sub($cap,$order['reserve_amount']));
            }
            $free[$order['reserve_currency']]=D::sub($free[$order['reserve_currency']],$order['reserve_amount']);
            if ($order['reserve_currency']===$base) { $reservedBase=D::add($reservedBase,$order['reserve_amount']); }
            $mainPrice??=$order['price'];
            if ($order['dedusted']??false) { break; }
        }
        $this->accounting->assertCurrent($m);
        $input=['profit'=>Profit::identity(),'strategy_version'=>Strategy::VERSION,'market'=>$m,
            'signal'=>$signal,'rules'=>$rules,'balances'=>$balances,'evidence'=>$evidence,'context'=>$context];
        return ['version'=>self::VERSION,'profit'=>Profit::identity(),'strategy_version'=>Strategy::VERSION,'scope'=>'decision_planning',
            'input_sha256'=>self::digest($input),
            'market'=>$m,'slot_ms'=>$context['slot_ms']??null,'next_evaluation_ms'=>$expires,
            'status'=>$side==='hold'?'hold':($orders===[]?'no_order':'decision_planned'),'orders'=>$orders,
            'backup_prerequisite'=>'verified_main_acceptance',
            'main_acceptance_assumed'=>count($orders)>1,
            'projection_assumptions'=>['matching_main_acceptance','unchanged_wallet_rules_and_financial_evidence'],
            'legacy_engine_version'=>self::LEGACY_ENGINE_VERSION,'legacy_equivalence'=>false,
            'legacy_differences'=>['backup_after_main_acceptance_instead_of_main_fill','main_buy_price_down_sell_price_up'],
            'fills_simulated'=>false,'profit_simulated'=>false,'live_execution_qualified'=>false,
            'controlled_live'=>'not_run','exchange_orders_submitted'=>0,'exchange_orders_cancelled'=>0];
    }

    private function assertLedgerScope():void
    {
        if ($this->ledger===null || !($this->accounting instanceof StrategyAccountingPort)) {
            throw new RuntimeException('Decision replay requires accounting bound to the current strategy ledger.');
        }
        $this->accounting->assertStrategyScope($this->ledger);
    }

    private static function digest(array $input):string
    {
        return hash('sha256',json_encode(self::canonical($input),JSON_THROW_ON_ERROR));
    }

    private static function canonical(array $value):array
    {
        if (!array_is_list($value)) { ksort($value); }
        foreach ($value as &$item) { if (is_array($item)) { $item=self::canonical($item); } } unset($item);
        return $value;
    }
}

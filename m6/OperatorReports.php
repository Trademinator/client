<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use Closure;
use RuntimeException;
use Throwable;

/** Read-only facade shared by WebUI and future authenticated transports. No exchange access. */
final class OperatorReports
{
    public function __construct(private Operators $operators,private Closure $read,private array $instance) {}
    private static function fields(array $data,string $fields):array
    {
        return array_filter(array_intersect_key($data,array_flip(explode(' ',$fields))),static fn($v)=>is_scalar($v)||$v===null);
    }
    private static function rows(array $data,string $fields):array
    {
        return array_map(static fn($r)=>self::fields(is_array($r)?$r:[],$fields),array_slice($data,0,1000));
    }
    private function call(string $command,array $args=[]):array
    {
        $result=($this->read)($command,$args);
        if (!is_array($result)) { throw new RuntimeException('report_unavailable'); }
        return $result;
    }
    public function targets(string $identity,int $version):array
    {
        $op=$this->operators->get($identity);
        if ($op['version']!==$version) { throw new RuntimeException('operator_denied'); }
        $snapshot=$this->snapshot($op,$this->call('operations.snapshot'));
        $snapshot['accounts']=array_map(static fn($a)=>self::fields($a,'id label exchange mode simulation')
            +['markets'=>self::rows($a['markets'],'id symbol period period_ms')],$snapshot['accounts']);
        return $snapshot;
    }
    private function snapshot(array $operator,array $raw):array
    {
        $accounts=[];
        foreach ($raw['accounts']??[] as $account) {
            if (!is_array($account)||!Operators::account($operator,$account)) { continue; }
            $a=self::fields($account,'id label exchange mode simulation state at sampled');
            $a['markets']=[];
            foreach ($account['markets']??[] as $market) {
                if (!is_string($market['symbol']??null)||!Operators::includes($operator['scope']['symbols'],$market['symbol'])) { continue; }
                $m=self::fields($market,'id symbol state period period_ms at next current');
                if (!empty($market['warning'])) { $m['warning']='Market requires attention'; }
                if (in_array('orders',$operator['grants'],true)) {
                    $m['orders']=self::rows($market['orders']??[],'id role parent side status price quantity filled remaining reserved reserve_currency eta');
                }
                $a['markets'][]=$m;
            }
            if (in_array('wallets',$operator['grants'],true)&&in_array('*',$operator['scope']['symbols'],true)) {
                $a['wallet']=self::rows($account['wallet']??[],'currency total free used');
            }
            if (in_array('reviews',$operator['grants'],true)&&in_array('*',$operator['scope']['symbols'],true)) {
                $a+=self::fields($account,'reviews transfer_reviews movement_reviews discrepancies');
            }
            if ($a['markets']||in_array('*',$operator['scope']['symbols'],true)) { $accounts[]=$a; }
        }
        return ['time'=>$raw['time']??null,'accounts'=>$accounts,'partial'=>!empty($raw['warnings']),
            'warnings'=>empty($raw['warnings'])?[]:['Source reported incomplete coverage']];
    }
    private function target(array $op,array $filters,array $snapshot):array
    {
        if (!isset($filters['account'],$filters['mode'])) { throw new RuntimeException('invalid_arguments'); }
        $matches=array_values(array_filter($snapshot['accounts'],static fn($a)=>$a['id']===$filters['account']&&$a['mode']===$filters['mode']));
        if (count($matches)!==1) { throw new RuntimeException('operator_denied'); }
        $a=$matches[0];
        if (isset($filters['exchange'])&&$filters['exchange']!==$a['exchange']) { throw new RuntimeException('operator_denied'); }
        if ($a['mode']==='paper'&&($filters['simulation']??null)!==($a['simulation']??null)) { throw new RuntimeException('operator_denied'); }
        if ($a['mode']==='live'&&isset($filters['simulation'])) { throw new RuntimeException('invalid_arguments'); }
        if (isset($filters['symbol'])) {
            if (!Operators::includes($op['scope']['symbols'],$filters['symbol'])
                ||!in_array($filters['symbol'],array_column($a['markets'],'symbol'),true)) { throw new RuntimeException('operator_denied'); }
        } elseif (!in_array('*',$op['scope']['symbols'],true)) { throw new RuntimeException('operator_denied'); }
        return $a;
    }
    private static function orders(array $data,array $scope):array
    {
        $orders=[];
        foreach ($data['orders']??[] as $order) {
            foreach (['account','mode','simulation','symbol'] as $key) {
                if (isset($scope[$key])&&($order[$key]??null)!==$scope[$key]) { throw new RuntimeException('report_unavailable'); }
            }
            $o=self::fields($order,'account mode simulation exchange symbol id role parent side type status price quantity filled remaining reserve_currency reserved archive fills_incomplete created_ms updated_ms');
            $o['decision']=self::fields($order['decision']??[],'action confidence');
            $o['fills']=[];
            foreach ($order['fills']??[] as $fill) {
                $f=self::fields($fill,'id time_ms price quantity lot_id unit_cost remaining_inventory cost profit');
                $f['fees']=self::rows($fill['fees']??[],'amount currency');
                $f['matches']=self::rows($fill['matches']??[],'lot_id quantity price cost profit remaining');
                $o['fills'][]=$f;
            }
            $o['events']=self::rows($order['events']??[],'type origin quantity price fill_id time_ms');
            $orders[]=$o;
        }
        return ['orders'=>$orders,'more'=>(bool)($data['more']??false),'page'=>$data['page']??0];
    }
    private static function performance(array $data):array
    {
        $out=self::fields($data,'currency timezone mode accounts');
        $summary='roundingExpenses tradingFeeCharges tradingRebates transferFeeBasis expenses flat excluded incomplete orders filled cancelled partial expired rejected contributions reserved free traded fxEffect firstSample lastSample weighted fillRate turnover gain peak realized unrealized total fees gain loss net gross value initial final deposits withdrawals invested returned income cost proceeds capital pnl profit count wins losses winRate return twr xirr drawdown volatility sharpe sortino feeShare feeShareBasis profitFactor averageGain averageLoss mean median best worst holdDays seconds etaError';
        $out['period']=['summary'=>self::fields($data['period']['summary']??[],$summary)];
        foreach (['series','portfolio','markets','exchanges','native','transactions','assets','inventory'] as $section) {
            $out['period'][$section]=self::rows($data['period'][$section]??[],
                'venue kind converted direction units open high low close oldest mark liquidation breakEven marketGain netGain key sales cumulative time at date day timestamp account mode simulation exchange symbol currency asset base quote role type side quantity amount value total free reserved cost basis profit realized unrealized fees rate percent return balance flow twr xirr drawdown count complete missing coverage');
        }
        if (isset($data['comparison'])) { $out['comparison']=self::fields($data['comparison'],$summary); }
        $out['warnings']=array_values(array_filter($data['warnings']??[],static fn($v)=>is_string($v)&&preg_match('/^[a-z_]{1,64}$/D',$v)));
        return $out;
    }
    public function read(string $identity,int $version,string $report,array $filters=[]):array
    {
        try {
            // Reject all writes, even if a template records a future protected grant.
            if (!in_array($report,Operators::READS,true)) { throw new RuntimeException('operator_denied'); }
            $op=$this->operators->authorize($identity,$report,$version);
            $commands=['overview'=>null,'wallets'=>null,'activity'=>null,'orders'=>'orders.history','charts'=>'chart.read','performance'=>'performance.read','reviews'=>'reviews.account'];
            $command=$commands[$report];
            $allowed=match($report) {
                'overview','wallets'=>['account','mode','symbol','simulation'],
                'activity'=>[],
                'reviews'=>['account','mode','simulation','page'],
                'charts'=>[...array_diff(Registry::describe()['chart.read']['parameters'],['part']),'simulation'],
                default=>Registry::describe()[$command]['parameters'],
            };
            if (array_diff(array_keys($filters),$allowed)||isset($filters['model'])) { throw new RuntimeException('invalid_arguments'); }
            foreach ($filters as $key=>$value) {
                if (in_array($key,['page','before','count'],true)) {
                    if (!is_int($value)||$value<0) { throw new RuntimeException('invalid_arguments'); }
                } elseif (!is_string($value)||strlen($value)>128) { throw new RuntimeException('invalid_arguments'); }
            }
            if ($command!==null&&$report!=='reviews') {
                $validated=$filters;
                if ($report==='charts') { unset($validated['simulation']); }
                Registry::validate($command,$validated,'web');
            }
            $snapshot=$this->snapshot($op,$this->call('operations.snapshot'));
            if ($report==='activity') { $data=['events'=>$this->operators->history($identity)]; }
            elseif (in_array($report,['overview','wallets'],true)) {
                $data=$snapshot;
                $data['accounts']=array_values(array_filter($data['accounts'],static function($a)use($filters):bool {
                    foreach (['account'=>'id','mode'=>'mode','simulation'=>'simulation'] as $key=>$field) {
                        if (isset($filters[$key])&&($a[$field]??null)!==$filters[$key]) { return false; }
                    }
                    return true;
                }));
                foreach ($data['accounts'] as &$a) {
                    if (isset($filters['symbol'])) { $a['markets']=array_values(array_filter($a['markets'],static fn($m)=>$m['symbol']===$filters['symbol'])); }
                    if ($report==='wallets') { unset($a['markets']); }
                }
                unset($a);
                if ($report==='wallets'&&!in_array('*',$op['scope']['symbols'],true)) { throw new RuntimeException('operator_denied'); }
            } else {
                $a=$this->target($op,$filters,$snapshot);
                if (in_array($report,['reviews','performance'],true)&&!in_array('*',$op['scope']['symbols'],true)) { throw new RuntimeException('operator_denied'); }
                if ($report==='charts'&&!isset($filters['symbol'])) { throw new RuntimeException('invalid_arguments'); }
                if ($report==='reviews'&&$a['mode']!=='live') { throw new RuntimeException('invalid_arguments'); }
                $args=$filters;
                if ($report==='reviews') { unset($args['mode'],$args['simulation']); }
                if ($report==='charts') { unset($args['simulation']); }
                if ($report==='performance') { unset($args['exchange']);$args['account']=$a['id']; }
                $raw=$this->call($command,$args);
                if (!empty($raw['pending_read'])) { return ['pending_read'=>true]; }
                $data=match($report) {
                    'orders'=>self::orders($raw,$filters),
                    'performance'=>self::performance(Visibility::publicView($raw)),
                    'reviews'=>self::fields($raw,'account state revision outcome pending page total truncated conversion_count')
                        +['items'=>self::rows($raw['items']??[],'type status currency amount quantity price at timestamp direction classification'),
                          'conversions'=>self::rows($raw['conversions']??[],'from to out in at start confirmed_ms source'),
                          'sync'=>self::fields($raw['sync']??[],'in_progress stage requests_finished elapsed_ms')],
                    'charts'=>self::fields($raw,'period period_ms observed_at_ms stale incomplete source waiting')
                        +['candles'=>array_values(array_filter(array_slice($raw['candles']??[],0,300),static fn($c)=>is_array($c)&&count($c)===6&&!array_filter($c,static fn($n)=>!is_numeric($n))))],
                };
            }
            // A result/cached job can never outlive a permission change or revocation.
            $this->operators->authorize($identity,$report,$version);
            $this->operators->record($identity,$identity,'report','completed');
            return ['instance'=>self::fields($this->instance,'id name'),'operator'=>$identity,'permission_version'=>$version,
                'generated_at'=>time(),'report'=>$report,'scope'=>$filters,'data'=>$data,
                'partial'=>(bool)($data['partial']??$data['incomplete']??!empty($data['warnings'])),
                'formats'=>in_array($report,['charts'],true)?['text','csv','json','pdf','png']:['text','csv','json','pdf']];
        } catch (Throwable $e) {
            $this->operators->record($identity,$identity,'report',$e->getMessage()==='operator_denied'?'denied':'failed');
            if (in_array($e->getMessage(),['operator_denied','invalid_arguments','report_unavailable','visual_busy'],true)) { throw $e; }
            throw new RuntimeException('report_unavailable');
        }
    }
    public function context(string $identity,int $version,?array $context=null):array
    {
        $op=$this->operators->get($identity);
        if ($context!==null&&$context!==[]) {
            if (array_diff(array_keys($context),['account','mode','simulation','symbol','timeframe','format'])) { throw new RuntimeException('invalid_arguments'); }
            $this->target($op,$context,$this->targets($identity,$version));
            if (isset($context['format'])&&!in_array($context['format'],['auto','text','csv','json','pdf','png'],true)) { throw new RuntimeException('invalid_arguments'); }
            if (isset($context['timeframe'])&&!preg_match('/^[1-9][0-9]{0,3}[mhdw]$/D',$context['timeframe'])) { throw new RuntimeException('invalid_arguments'); }
        }
        return ['context'=>$this->operators->context($identity,$version,$context)];
    }
}

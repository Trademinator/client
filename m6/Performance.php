<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;
use Trademinator\Client\M3\Numbers;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
use Throwable;
use Trademinator\Client\M1\{Database,Ledger,Paths};
use Trademinator\Client\M4\Decimal as D;

/** A read model. Money stays decimal until ratios and graph coordinates are displayed. */
final class Performance
{
    private const DAY=86400000;
    private const STEP=900000;
    private array $warnings=[];
    private array $fx=[];
    private ?PDO $bars=null;
    private ?PDO $store=null;
    private string $scope='';
    private string $currency;
    private DateTimeZone $zone;

    private static function database(string $path,bool $write=false):?PDO
    {
        if (is_link(dirname($path)) || (!$write && !is_file($path))) { return null; }
        foreach (['','-wal','-shm','-journal'] as $suffix) {
            if (is_link($path.$suffix)) { return null; }
        }
        $db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
            PDO::SQLITE_ATTR_OPEN_FLAGS=>$write?(PDO::SQLITE_OPEN_READWRITE|PDO::SQLITE_OPEN_CREATE):PDO::SQLITE_OPEN_READONLY]);
        $db->exec('PRAGMA busy_timeout=0; PRAGMA trusted_schema=OFF');
        if ($write) {
            @chmod($path,0600);
            $db->exec('PRAGMA journal_mode=WAL;
                CREATE TABLE IF NOT EXISTS valuations(scope TEXT,ms INTEGER,digest TEXT,event INTEGER,usd REAL,payload TEXT,
                PRIMARY KEY(scope,ms)) WITHOUT ROWID;
                CREATE INDEX IF NOT EXISTS valuation_rollup ON valuations(event,ms);
                CREATE TABLE IF NOT EXISTS current(scope TEXT PRIMARY KEY,ms INTEGER,digest TEXT,payload TEXT) WITHOUT ROWID');
            \Trademinator\Client\M1\SqliteMaintenance::configure($db);
            ValuationArchive::install($db);
        }
        return $db;
    }

    private static function scope(array $account):string
    {
        return json_encode([$account['mode'],$account['id'],$account['simulation']??''],JSON_THROW_ON_ERROR);
    }

    /** Pricing evidence is separate from the disposable candle cache and contains no intelligence. */
    public static function observe(string $dir,array $operations):bool
    {
        if (empty($operations['accounts']) || in_array('snapshot_truncated',$operations['warnings']??[],true)) { return true; }
        $now=$operations['time'];
        try {
            $store=self::database($dir.'/valuations.sqlite',true);
            if (!$store) { return false; }
            $read=$store->prepare('SELECT * FROM current WHERE scope=?');
            $latest=$store->prepare('INSERT OR REPLACE INTO current VALUES(?,?,?,?)');
            $store->beginTransaction();
            foreach ($operations['accounts'] as $a) {
                if (empty($a['wallet'])) { continue; }
                $scope=self::scope($a);
                $wallet=$markets=[];
                foreach ($a['wallet'] as $w) { $wallet[$w['currency']]=array_intersect_key($w,array_flip(['total','free','used'])); }
                ksort($wallet);
                foreach ($a['markets'] as $m) {
                    if (!isset($m['current'],$m['at']) || !is_numeric($m['current']) || (float)$m['current']<=0) { continue; }
                    $period=$m['period_ms']??self::period($m['period']??'');
                    $markets[$m['symbol']]=[(string)$m['current'],(int)($m['observed_at_ms']??$m['at']),max(5000,(int)ceil($period/24))];
                }
                $digest=hash('sha256',json_encode($wallet,JSON_THROW_ON_ERROR));
                $payload=json_encode(compact('wallet','markets'),JSON_THROW_ON_ERROR);
                $read->execute([$scope]);
                $prev=$read->fetch();
                $read->closeCursor();
                if ($prev && $prev['ms']>=$now) { continue; }
                $event=$prev && $prev['digest']!==$digest;
                $due=!$prev || intdiv((int)$prev['ms'],self::STEP)!==intdiv($now,self::STEP);
                if (!$event && !$due && $prev['payload']===$payload) { continue; }
                if ($event) {
                    // Preserve the last observation before a wallet change, even inside one 15-minute bucket.
                    $old=self::value(json_decode($prev['payload'],true,32,JSON_THROW_ON_ERROR),'USD',(int)$prev['ms']);
                    ValuationArchive::write($store,[$scope,$prev['ms'],$prev['digest'],1,$old['total'],$prev['payload']]);
                }
                if ($due || $event) {
                    $v=self::value(compact('wallet','markets'),'USD',$now);
                    ValuationArchive::write($store,[$scope,$now,$digest,(int)$event,$v['total'],$payload]);
                }
                $latest->execute([$scope,$now,$digest,$payload]);
            }
            $store->commit();return true;
        } catch (Throwable) {
            if (isset($store) && $store->inTransaction()) { $store->rollBack(); }
            // Keep queued captures until a durable write succeeds.
            return false;
        }
    }

    /** One bounded lossless pass in the existing background valuation worker. */
    public static function compact(string $dir,int $now):array
    {
        if (!is_file($dir.'/valuations.sqlite')) { return ['archived'=>0,'scanned'=>0]; }
        $db=self::database($dir.'/valuations.sqlite',true);
        return $db?ValuationArchive::compact($db,$now):['archived'=>0,'scanned'=>0];
    }

    private static function period(string $period):int
    {
        if (!preg_match('/^(\d+)([smhdw])$/D',$period,$match)) { return 0; }
        return (int)$match[1]*['s'=>1000,'m'=>60000,'h'=>3600000,'d'=>86400000,'w'=>604800000][$match[2]];
    }

    private static function rate(array $prices,string $from,string $to,int $ms):?string
    {
        if ($from===$to) { return '1'; }
        $graph=[];
        foreach ($prices as $pair=>[$price,$at,$ttl]) {
            if ($at>$ms || $ms-$at>$ttl || D::cmp($price,'0')<=0 || !str_contains($pair,'/')) { continue; }
            [$a,$b]=explode('/',$pair,2);
            $graph[$a][$b]=$price;
            $graph[$b][$a]=D::div('1',$price);
        }
        if (isset($graph[$from][$to])) { return $graph[$from][$to]; }
        foreach ($graph[$from]??[] as $bridge=>$price) {
            if (isset($graph[$bridge][$to])) { return D::mul($price,$graph[$bridge][$to]); }
        }
        return null;
    }

    public static function value(array $snapshot,string $currency,int $ms):array
    {
        $total=$free=$reserved='0';$missing=[];$assets=[];$known=true;
        foreach ($snapshot['wallet'] as $asset=>$wallet) {
            $units=$wallet['total']??null;
            if ($units!==null && D::cmp((string)$units,'0')===0) { continue; }
            $rate=self::rate($snapshot['markets'],(string)$asset,$currency,$ms);
            $amount=$rate!==null && $units!==null?D::mul((string)$units,$rate):null;
            $assets[]=['asset'=>(string)$asset,'units'=>$units,'value'=>$amount,'rate'=>$rate];
            if ($amount===null) { $missing[]=$asset;continue; }
            $total=D::add($total,$amount);
            if (!isset($wallet['free'],$wallet['used'])) { $known=false;continue; }
            $free=D::add($free,D::mul((string)$wallet['free'],$rate));
            $reserved=D::add($reserved,D::mul((string)$wallet['used'],$rate));
        }
        if (!$known || $missing) { $free=$reserved=null; }
        return ['total'=>$missing?null:$total]+compact('assets','free','reserved','missing');
    }

    /** Use only completed historical candles, never a later close or inferred stablecoin parity. */
    private function convert(string $venue,string $asset,int $ms,?array $evidence=null):?string
    {
        if ($asset===$this->currency) { return '1'; }
        if (($evidence['reporting_currency']??null)===$this->currency && isset($evidence['conversion']['rate'])
            && ($evidence['conversion']['observed_at_ms']??PHP_INT_MAX)<=$ms) {
            return (string)$evidence['conversion']['rate'];
        }
        $key=$this->scope.'|'.$venue.'|'.$asset.'|'.$ms;
        if (array_key_exists($key,$this->fx)) { return $this->fx[$key]; }
        if (count($this->fx)>4096) { $this->fx=[]; }
        if ($this->store!==null) {
            $record=ValuationArchive::latest($this->store,$this->scope,$ms-self::DAY,$ms)['payload']??null;
            if (is_string($record)) {
                $r=self::rate(json_decode($record,true,32,JSON_THROW_ON_ERROR)['markets'],$asset,$this->currency,$ms);
                if ($r!==null) { return $this->fx[$key]=$r; }
            }
        }
        if ($this->bars) {
            $q=$this->bars->prepare('SELECT symbol,period,ms,close FROM bars WHERE exchange=? AND symbol IN (?,?) AND ms BETWEEN ? AND ? ORDER BY ms DESC LIMIT 2048');
            $q->execute([$venue,$asset.'/'.$this->currency,$this->currency.'/'.$asset,$ms-2*self::DAY,$ms]);
            foreach ($q as $bar) {
                $period=self::period((string)$bar['period']);
                if ($period<=0 || $bar['ms']+$period>$ms || $bar['ms']+2*$period<$ms) { continue; }
                $r=self::rate([$bar['symbol']=>[(string)$bar['close'],$bar['ms'],$period*2]],$asset,$this->currency,$ms);
                if ($r!==null) { $this->warnings['historical_fx_estimate']=true;return $this->fx[$key]=$r; }
            }
        }
        $this->warnings['missing_fx']=true;
        return $this->fx[$key]=null;
    }

    /** Positive flows are contributions to the portfolio. Ratios use end-of-interval flows. */
    public static function returns(array $points,array $flows):array
    {
        $empty=['twr'=>null,'xirr'=>null,'drawdown'=>null,'gain'=>null,'peak'=>null];
        if (count($points)<2) { return $empty; }
        ksort($points,SORT_NUMERIC);ksort($flows,SORT_NUMERIC);
        $start=array_key_first($points);$end=array_key_last($points);
        $previous=$points[$start];
        if ((float)$previous<=0) { return $empty; }
        $cash=[$start=>-(float)$previous];
        $cum=$peak=1.0;$drawdown=0.0;$high=(float)$previous;$net='0';
        foreach ($points as $at=>$value) {
            if ($at===$start) { continue; }
            if ($value===null || (float)$previous<=0) { return $empty; }
            $flow='0';
            while ($flows && array_key_first($flows)<=$at) {
                $date=array_key_first($flows);$v=$flows[$date];unset($flows[$date]);
                if ($date<=$start) { continue; }
                $flow=D::add($flow,$v);
                $cash[$date]=($cash[$date]??0)-(float)$v;
            }
            $net=D::add($net,$flow);
            $cum*=(float)D::sub($value,$flow)/(float)$previous;
            if (!is_finite($cum) || $cum<0) { return $empty; }
            $high=max($high,(float)$value);$peak=max($peak,$cum);
            $drawdown=max($drawdown,1-$cum/$peak);
            $previous=$value;
        }
        $cash[$end]=($cash[$end]??0)+(float)$previous;
        $xirr=null;
        $npv=static function(float $x)use($cash,$start):float {
            $n=0.0;
            foreach ($cash as $at=>$amount) { $n+=$amount*exp(-$x*(($at-$start)/(365*self::DAY))); }
            return $n;
        };
        $lo=-14.;$hi=14.;
        $changes=0;$last=0;
        foreach ($cash as $n) {
            if ($n==0) { continue; }
            $sign=$n<=>0;
            if ($last && $sign!==$last) { ++$changes; }
            $last=$sign;
        }
        // Multiple sign changes can give ambiguous roots.
        if ($changes===1 && $npv($lo)>=0 && $npv($hi)<=0) {
            for ($i=0;$i<70;$i++) {
                $mid=($lo+$hi)/2;
                if ($npv($mid)>0) { $lo=$mid; } else { $hi=$mid; }
            }
            $xirr=100*expm1(($lo+$hi)/2);
        }
        return ['twr'=>100*($cum-1),'xirr'=>$xirr,'drawdown'=>100*$drawdown,
            'gain'=>D::sub(D::sub($previous,$points[$start]),$net),'peak'=>$high];
    }

    private static function ms(string $date):int
    {
        return (int)(new DateTimeImmutable($date))->format('Uv');
    }

    private function range(string $from,string $to):array
    {
        $day=function(string $s):DateTimeImmutable {
            $d=DateTimeImmutable::createFromFormat('!Y-m-d',$s,$this->zone);
            if (!$d || $d->format('Y-m-d')!==$s) { throw new InvalidArgumentException('invalid_arguments'); }
            return $d;
        };
        $start=$from===''?0:$day($from)->getTimestamp()*1000;
        $end=$day($to)->modify('+1 day')->getTimestamp()*1000;
        if ($end<=$start || $start<0) { throw new InvalidArgumentException('invalid_arguments'); }
        return [$start,$end];
    }

    private static function matches(array $filters,array $fields):bool
    {
        foreach ($fields as $key=>$value) {
            if (($filters[$key]??'')!=='' && $filters[$key]!==$value) { return false; }
        }
        return true;
    }

    public static function report(PDO $db,string $dir,array $args,bool $owner):array
    {
        $mode=$args['mode']??'';
        if (!in_array($mode,['live','paper'],true) || (!$owner && !empty($args['model']))
            || !preg_match('/^[A-Z0-9][A-Z0-9._-]{0,31}$/D',$args['currency']??'USD')) {
            throw new InvalidArgumentException('invalid_arguments');
        }
        $p=new self();
        $p->zone=new DateTimeZone($args['timezone']??'UTC');
        $p->currency=$args['currency']??'USD';
        $p->bars=self::database($dir.'/chart-cache.sqlite');
        $dates=$p->range($args['from']??'',$args['to']??'');
        $scopes=$mode==='live'?$db->query('SELECT id,exchange FROM exchange_accounts')->fetchAll(PDO::FETCH_ASSOC)
            :OrderHistory::runs($dir);
        $accounts=[];
        foreach ($scopes as $a) {
            if (self::matches($args,['exchange'=>$a['exchange'],'account'=>$a['id'],'simulation'=>$a['simulation']??''])) {
                $accounts[]=['mode'=>$mode]+$a;
            }
        }
        if ($mode==='paper' && count($accounts)>1) {
            throw new InvalidArgumentException('invalid_arguments');
        }
        $store=$p->store=self::database($dir.'/valuations.sqlite');
        $response=['currency'=>$p->currency,'timezone'=>$p->zone->getName(),'mode'=>$mode,'accounts'=>count($accounts)];
        $response['period']=$p->calculate($db,$dir,$store,$accounts,$args,$owner,...$dates);
        if (!empty($args['compareTo'])) {
            $compare=$p->range($args['compareFrom']??'',$args['compareTo']);
            $response['comparison']=$p->calculate($db,$dir,$store,$accounts,$args,$owner,...$compare)['summary'];
        }
        $response['warnings']=array_keys($p->warnings);
        // The WebSocket deliberately has a bounded response frame.
        foreach (['transactions','portfolio','series','markets','assets','inventory','native','exchanges'] as $section) {
            if (strlen(json_encode($response,JSON_THROW_ON_ERROR))<390000) { break; }
            $response['period'][$section]=array_slice($response['period'][$section],0,35);
            $response['warnings'][]='shortened';
        }
        return $response;
    }

    private function calculate(PDO $db,string $dir,?PDO $store,array $accounts,array $args,bool $owner,int $from,int $to):array
    {
        $archiveSession=new ArchiveSession();
        $orders=$filled=$partial=$cancelled=$expired=$rejected=$incomplete=$wins=$losses=$flat=$excluded=0;
        $profit=$cost=$fees=$expenses=$contributions=$gains=$lost=$traded='0';$roundingExpenses='0';$roundingComplete=true;$tradingFeeCharges=$tradingRebates='0';$transferFeeBasis='0';$transferFeeBasisComplete=true;
        $executionComplete=$expenseComplete=$feeComplete=$flowComplete=$ratesComplete=$tradeComplete=true;
        $fxEffect='0';
        $ratios=$series=$markets=$exchanges=$transactions=$flows=$native=$values=$inventory=$assets=$ages=$delays=$errors=[];
        $free=$reserved=$balance='0';$capital=(bool)$accounts;
        $resolution=match($args['resolution']??'day') {
            'week'=>'o-\WW','month'=>'Y-m','year'=>'Y',default=>'Y-m-d'
        };
        $bucket=function(int $at)use($resolution):string {
            return (new DateTimeImmutable('@'.intdiv($at,1000)))->setTimezone($this->zone)->format($resolution);
        };
        $group=static function(array &$rows,string $label,string $basis,string $gain):void {
            $rows[$label]??=['key'=>$label,'cost'=>'0','profit'=>'0','sales'=>0];
            $rows[$label]['cost']=D::add($rows[$label]['cost'],$basis);
            $rows[$label]['profit']=D::add($rows[$label]['profit'],$gain);
            ++$rows[$label]['sales'];
        };
        $tradeFilter=!empty($args['role']) || !empty($args['model']);
        $narrow=$tradeFilter || !empty($args['symbol']) || !empty($args['asset']) || !empty($args['base']) || !empty($args['quote']);
        foreach ($accounts as $a) {
            if(($a['mode']??null)==='paper' && ($a['comparable_to_live']??false)!==true){$this->warnings['legacy_paper_not_comparable']=true;}
            $venue=$a['exchange'];$id=$a['id'];
            $this->scope=self::scope($a);
            $profitByQuote=[];
            $query=['mode'=>$a['mode'],'account'=>$id,'symbol'=>$args['symbol']??'','_cycles'=>false,'_range'=>[$from,$to],'_archive_session'=>$archiveSession];
            if (isset($a['simulation'])) { $query['simulation']=$a['simulation']; }
            $lots=[];$matches=[];
            foreach (OrderHistory::stream($db,$dir,$query,$owner) as $o) {
                [$base,$quote]=explode('/',$o['symbol'],2);
                foreach ($o['fills'] as $f) {
                    if (isset($f['lot_id'])) { $lots[$f['lot_id']]=$f['time_ms']; }
                }
                if (!self::matches($args,['base'=>$base,'quote'=>$quote,'role'=>$o['role']??'','model'=>$o['decision']['model_id']??''])
                    || (!empty($args['asset']) && !in_array($args['asset'],[$base,$quote],true))) { continue; }
                if(!empty($o['fills_incomplete'])){$executionComplete=false;}
                if ($o['created_ms']>=$from && $o['created_ms']<$to) {
                    ++$orders;
                    $status=$o['status'];
                    $filled+=(int)($status==='filled');
                    $partial+=(int)((float)($o['filled']??0)>0 && (float)($o['remaining']??0)>0);
                    $cancelled+=(int)($status==='cancelled');
                    $expired+=(int)($status==='expired');
                    $rejected+=(int)($status==='rejected');
                    if ($status==='filled' && !empty($o['fills'])) {
                        $done=max(array_column($o['fills'],'time_ms'));
                        if ($done>=$o['created_ms']) { $delays[]=($done-$o['created_ms'])/1000; }
                        if (isset($o['queue']['original_eta'])) { $errors[]=abs($o['queue']['original_eta']-$done)/1000; }
                    }
                }
                foreach ($o['fills'] as $f) {
                    $at=$f['time_ms'];
                    if ($at<$from || $at>=$to) { continue; }
                    $day=$bucket($at);
                    $series[$day]??=['date'=>$day,'profit'=>'0','fees'=>'0'];
                    $r=$this->convert($venue,$quote,$at,$f);
                    foreach ($f['fees']??[] as $fee) {
                        $amount=(string)($fee['amount']??$fee['cost']??'0');
                        if (D::cmp($amount,'0')===0) { continue; }
                        $feeRate=match($fee['currency']) {
                            $quote=>$r,
                            $base=>$r!==null && isset($f['price'])?D::mul($r,(string)$f['price']):null,
                            default=>$this->convert($venue,$fee['currency'],$at)
                        };
                        if ($feeRate===null) { $feeComplete=false;continue; }
                        $charge=D::mul($amount,$feeRate);
                        $fees=D::add($fees,$charge);
                        if(D::cmp($charge,'0')>=0){$tradingFeeCharges=D::add($tradingFeeCharges,$charge);}else{$tradingRebates=D::sub($tradingRebates,$charge);}
                        $series[$day]['fees']=D::add($series[$day]['fees'],$charge);
                    }
                    if ($r!==null && isset($f['price'],$f['quantity'])) {
                        $traded=D::add($traded,D::mul($f['notional']??D::mul($f['price'],$f['quantity']),$r));
                    }
                    else { $tradeComplete=false; }
                    if (strtolower($o['side'])!=='sell') { continue; }
                    if (!isset($f['cost'],$f['profit'])) { ++$excluded;continue; }
                    $group($native,$quote,$f['cost'],$f['profit']);
                    if ($r===null) { ++$incomplete;continue; }
                    $basis=D::mul($f['cost'],$r);$gain=D::mul($f['profit'],$r);
                    $profit=D::add($profit,$gain);$cost=D::add($cost,$basis);
                    $profitByQuote[$quote]['native']=D::add($profitByQuote[$quote]['native']??'0',$f['profit']);
                    $profitByQuote[$quote]['converted']=D::add($profitByQuote[$quote]['converted']??'0',$gain);
                    $series[$day]['profit']=D::add($series[$day]['profit'],$gain);
                    $group($markets,$o['symbol'],$basis,$gain);
                    $group($exchanges,$venue,$basis,$gain);
                    if (D::cmp($basis,'0')>0) { $ratios[]=(float)D::div($gain,$basis)*100; }
                    $sign=D::cmp($gain,'0');
                    if ($sign>0) { ++$wins;$gains=D::add($gains,$gain); }
                    elseif ($sign<0) { ++$losses;$lost=D::sub($lost,$gain); }
                    else { ++$flat; }
                    foreach ($f['matches']??[] as $m) { $matches[]=[$m['lot_id'],$at]; }
                }
            }
            foreach ($matches as [$lot,$sold]) {
                if (!array_key_exists($lot,$lots)) { $lots[$lot]=OrderHistory::acquiredAt($db,$dir,$a,$lot,$archiveSession); }
                if (isset($lots[$lot]) && $lots[$lot]<=$sold) { $ages[]=($sold-$lots[$lot])/86400000; }
            }
            if ($a['mode']==='live' && !$tradeFilter) {
                foreach (self::movements($db,$dir,$id,$from,$to,$archiveSession) as $row) {
                    $asset=$row['currency'];$at=$row['ms'];
                    if (!self::matches($args,['asset'=>$asset]) || (!empty($args['symbol']) && !in_array($asset,explode('/',$args['symbol']),true))
                        || (!empty($args['base']) && $asset!==$args['base']) || (!empty($args['quote']) && $asset!==$args['quote'])) { continue; }
                    $meta=json_decode($row['metadata_json'],true)['m3']??[];
                    $internal=isset($meta['transfer']);
                    foreach($meta['transfer']['fee_consumptions']??[] as $feeLot){
                        $basisRate=$this->convert($venue,$feeLot['quote_currency'],$at);
                        if($feeLot['cost']===null || $basisRate===null){$transferFeeBasisComplete=false;}else{$transferFeeBasis=D::add($transferFeeBasis,D::mul($feeLot['cost'],$basisRate));}
                    }
                    $rounding=isset($meta['rounding_adjustment']);
                    $event=$rounding || isset($meta['evidence']['exchange_event']) || isset($meta['evidence']['income']) || isset($meta['evidence']['ndax_dust']);
                    $kind=$rounding?'rounding correction':($internal?'transfer':($event?'exchange event':$row['kind']));
                    $rate=$this->convert($venue,$asset,$at);
                    $amount=$row['amount'];
                    $converted=$rate!==null?D::mul($amount,$rate):null;
                    if($rounding){if($converted===null){$roundingComplete=false;}else{$roundingExpenses=$row['kind']==='withdrawal'?D::add($roundingExpenses,$converted):D::sub($roundingExpenses,$converted);}}
                    if (!$internal && !$event) {
                        if ($converted===null) { $flowComplete=false; }
                        else {
                            $net=$row['kind']==='deposit'?$converted:D::sub('0',$converted);
                            $flows[$at]=D::add($flows[$at]??'0',$net);
                            $contributions=D::add($contributions,$net);
                        }
                    }
                    foreach (\Trademinator\Client\M3\Lots::fees($row) as $fee) {
                        if (D::cmp($fee['cost'],'0')===0) { continue; }
                        $feeRate=$this->convert($venue,$fee['currency'],$at);
                        if ($feeRate===null) { $expenseComplete=false; }
                        else { $expenses=D::add($expenses,D::mul($fee['cost'],$feeRate)); }
                    }
                    $transactions[]=compact('at','venue','kind','asset','amount','converted')+['direction'=>$row['kind']];
                }
            }
            if ($a['mode']==='paper' && !$tradeFilter) {
                $paper=self::database($dir.'/paper/paper.sqlite');
                if ($paper && $paper->query("SELECT 1 FROM sqlite_master WHERE name='paper_wallet_flows'")->fetchColumn()) {
                    $q=$paper->prepare('SELECT f.time_ms,f.currency,f.amount,f.rates FROM paper_wallet_flows f JOIN runs r ON r.id=f.run_id WHERE f.run_id=? AND r.simulation_uuid=? AND f.time_ms>=? AND f.time_ms<? ORDER BY f.time_ms,f.event_id');
                    $q->execute([$a['id'],$a['simulation'],$from,$to]);
                    foreach ($q as $row) {
                        $at=(int)$row['time_ms'];$asset=$row['currency'];$amount=$row['amount'];$kind='deposit';
                        if (!self::matches($args,['asset'=>$asset]) || (!empty($args['symbol']) && !in_array($asset,explode('/',$args['symbol']),true))
                            || (!empty($args['base']) && $asset!==$args['base']) || (!empty($args['quote']) && $asset!==$args['quote'])) { continue; }
                        $rate=$asset===$this->currency?'1':null;
                        $rates=json_decode($row['rates'],true,64,JSON_THROW_ON_ERROR);
                        foreach ($rates as $symbol=>$evidence) {
                            [$base,$quote]=explode('/',$symbol);
                            if (($base===$asset && $quote===$this->currency) || ($quote===$asset && $base===$this->currency)) { $rate=$evidence['price'];break; }
                        }
                        $rate??=$this->convert($venue,$asset,$at);
                        $converted=$rate===null?null:D::mul($amount,$rate);
                        if ($converted===null) { $flowComplete=false; }
                        else { $flows[$at]=D::add($flows[$at]??'0',$converted);$contributions=D::add($contributions,$converted); }
                        $transactions[]=compact('at','venue','kind','asset','amount','converted')+['direction'=>'deposit'];
                    }
                }
            }
            $sample=$this->samples($store,$a,$from,$to);
            $values[]=$sample['points'];
            $last=$sample['last'];
            foreach ($profitByQuote as $quote=>$amounts) {
                $rate=self::rate($last['markets']??[],(string)$quote,$this->currency,$last['ms']??$to);
                if ($rate===null) { $ratesComplete=false;continue; }
                $fxEffect=D::add($fxEffect,D::sub(D::mul($amounts['native'],$rate),$amounts['converted']));
            }
            if (!$last || $last['total']===null) { $capital=false;$this->warnings['incomplete_valuation']=true; }
            if ($last) {
                if ($last['total']!==null) { $balance=D::add($balance,$last['total']); }
                $free=$free===null || $last['free']===null?null:D::add($free,$last['free']);
                $reserved=$reserved===null || $last['reserved']===null?null:D::add($reserved,$last['reserved']);
                foreach ($last['assets'] as $item) { $assets[]=$item+compact('venue'); }
            }
            if (!$tradeFilter && $from<=(int)(microtime(true)*1000) && $to>=(int)(microtime(true)*1000)) {
                foreach ($this->inventory($dir,$a,$last??[],$args) as $row) { $inventory[]=$row; }
            }
        }
        if ($narrow) {
            $capital=false;$values=[];$flowComplete=false;
            $assets=array_values(array_filter($assets,static fn($item)=>
                self::matches($args,['asset'=>$item['asset']]) && (empty($args['symbol']) || in_array($item['asset'],explode('/',$args['symbol']),true))
            ));
            $this->warnings['scope']=true;
        }
        $points=self::consolidate($values);
        $firstSample=array_key_first($points);$lastSample=array_key_last($points);
        $historyComplete=$capital && $flowComplete && count($points)>1;
        foreach ($values as $set) {
            if (in_array(null,$set,true)) { $historyComplete=false; }
        }
        foreach ($flows as $ms=>$flow) {
            if ($ms<=$firstSample || $ms>$lastSample) { $historyComplete=false; }
        }
        if (!$narrow && !$historyComplete) { $this->warnings['incomplete_returns']=true; }
        $metrics=self::returns($historyComplete?$points:[],$flows);
        if ($metrics['twr']!==null) { $this->warnings['estimate']=true; }
        if ($metrics['twr']!==null && $flows) { $this->warnings['flow_estimate']=true; }
        $portfolio=[];
        foreach ($points as $ms=>$v) {
            $key=$bucket($ms);
            $portfolio[$key]??=['date'=>$key,'open'=>$v,'high'=>$v,'low'=>$v];
            $portfolio[$key]['close']=$v;
            $portfolio[$key]['high']=D::max($portfolio[$key]['high'],$v);
            $portfolio[$key]['low']=D::min($portfolio[$key]['low'],$v);
        }
        ksort($series);$cumulative='0';
        foreach ($series as $key=>$item) {
            $cumulative=D::add($cumulative,$item['profit']);
            $series[$key]['cumulative']=$cumulative;
            $series[$key]['fees']=$feeComplete?$item['fees']:null;
        }
        usort($transactions,static fn($a,$b)=>$b['at']<=>$a['at']);
        $count=$wins+$losses+$flat;
        if ($excluded) { $this->warnings['unverified']=true; }
        if (!$feeComplete) { $fees=$tradingFeeCharges=$tradingRebates=null; }
        if (!$expenseComplete) { $expenses=null; }
        if (!$capital) { $balance=$reserved=$free=null; }
        if (!$flowComplete) { $contributions=null; }
        if (!$ratesComplete || $incomplete>0) { $fxEffect=null; }
        if (!$tradeComplete || !$executionComplete) { $traded=null; }
        if (!$executionComplete) { $fees=$tradingFeeCharges=$tradingRebates=null;$this->warnings['incomplete_trading_costs']=true; }
        if (!$count && ($incomplete || $excluded)) { $profit=$cost=null; }
        sort($ratios,SORT_NUMERIC);$n=count($ratios);
        $pct=static fn($a,$b)=>(float)$b>0?100*(float)$a/(float)$b:null;
        $avg=static fn($list)=>$list?array_sum($list)/count($list):null;
        $transferFeeBasis=$transferFeeBasisComplete?$transferFeeBasis:null;
        if(!$roundingComplete){$roundingExpenses=null;}
        $summary=compact('roundingExpenses','tradingFeeCharges','tradingRebates','transferFeeBasis','profit','cost','fees','expenses','count','wins','losses','flat','excluded','incomplete',
            'orders','filled','cancelled','partial','expired','rejected','contributions','balance','reserved','free','traded','fxEffect','firstSample','lastSample')
            +$metrics+['weighted'=>$pct($profit,$cost),'winRate'=>$pct($wins,$count),'fillRate'=>$pct($filled,$orders),
                'turnover'=>$traded!==null && $historyComplete?$pct($traded,$avg($points)):null,
                'feeShare'=>self::feeShare($fees,$traded,$executionComplete),'feeShareBasis'=>'net_trading_fees_over_traded_notional','profitFactor'=>(float)$lost>0?D::div($gains,$lost):null,
                'averageGain'=>$wins?D::div($gains,(string)$wins):null,'averageLoss'=>$losses?D::div(D::sub('0',$lost),(string)$losses):null,
                'mean'=>$avg($ratios),'median'=>$n?($ratios[intdiv($n,2)]+$ratios[intdiv($n-1,2)])/2:null,
                'best'=>$n?max($ratios):null,'worst'=>$n?min($ratios):null,'holdDays'=>$avg($ages),'seconds'=>$avg($delays),'etaError'=>$avg($errors)];
        $out=['summary'=>$summary];
        foreach (compact('series','portfolio','markets','exchanges','native','transactions','assets','inventory') as $k=>$items) {
            $max=in_array($k,['series','portfolio'],true)?366:100;
            if (count($items)>$max) { $this->warnings['shortened']=true; }
            $out[$k]=array_values(array_slice($items,$k==='transactions'?0:-$max,$max));
        }
        return $out;
    }

    /** Net cost of executed notional, independent of realized profit. */
    public static function feeShare(?string $fees,?string $traded,bool $complete=true):?float
    {
        if(!$complete || $fees===null || $traded===null || D::cmp($traded,'0')<=0){return null;}
        return (float)D::mul(D::div($fees,$traded),'100');
    }

    /** Return only the latest version of each operation across the active archive chain. */
    private static function movements(PDO $db,string $dir,string $account,int $from,int $to,ArchiveSession $session):iterable
    {
        $sources=static function()use($db,$dir,$account,$session):iterable {
            yield $db;yield from OrderHistory::archives($dir,$account,$session);
        };
        $versions=new OperationVersions();$newer=[];
        try {
            foreach ($sources() as $source) {
                $query=$source->prepare('SELECT * FROM operations WHERE account_id=? AND occurred_at>=? AND occurred_at<? ORDER BY occurred_at,id');
                $query->execute([$account,Numbers::iso($from),Numbers::iso($to)]);$batch=[];$bytes=0;
                while($row=$query->fetch(PDO::FETCH_ASSOC)) {
                    $row=\Trademinator\Client\M3\HistoricalCorrections::row($newer,'operations',$row);
                    $batch[]=$row;$bytes+=strlen(json_encode($row,JSON_THROW_ON_ERROR));
                    if(count($batch)>=128 || $bytes>=1048576){
                        foreach($versions->unseen($batch) as $item){yield $item+['ms'=>self::ms($item['occurred_at'])];}$batch=[];$bytes=0;
                    }
                }
                $query->closeCursor();
                foreach($versions->unseen($batch) as $item){yield $item+['ms'=>self::ms($item['occurred_at'])];}
                $versions->remember($source,$account);$newer[]=$source;unset($query,$source,$batch);
            }
        } finally {unset($versions);}
    }

    private function samples(?PDO $store,array $account,int $start,int $end):array
    {
        $points=[];$last=null;
        if ($store) {
            $scope=self::scope($account);
            $rows=ValuationArchive::range($store,$scope,$start,$end,true);
            $now=(int)(microtime(true)*1000);
            foreach ($rows as $row) {
                $at=(int)$row['ms'];
                $s=json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR);
                $last=self::value($s,$this->currency,$at)+['ms'=>$at,'markets'=>$s['markets']];
                $points[$at]=$last['total'];
            }
            if ($last && ($end>$now && ($now-$last['ms']>self::STEP*2 ||
                self::value($s,$this->currency,$now)['total']===null))) {
                $this->warnings['stale']=true;
                $last=null;
            }
        }
        if (in_array(null,$points,true)) { $this->warnings['incomplete_valuation']=true; }
        return compact('points','last');
    }

    /** Combine observations only when every requested account has a valuation in the interval. */
    private static function consolidate(array $values):array
    {
        if (count($values)===1) { return array_filter($values[0],static fn($v)=>$v!==null); }
        $merged=[];
        foreach ($values as $i=>$set) {
            foreach ($set as $at=>$v) { $merged[intdiv($at,self::STEP)][$i]=[$v,$at]; }
        }
        $points=[];
        foreach ($merged as $rows) {
            if (count($rows)!==count($values)) { continue; }
            $sum='0';$date=0;
            foreach ($rows as [$value,$ms]) {
                if ($value===null) { continue 2; }
                $sum=D::add($sum,$value);$date=max($date,$ms);
            }
            $points[$date]=$sum;
        }
        ksort($points,SORT_NUMERIC);
        return $points;
    }

    private static function bookFile(string $dir,string $account,string $exchange,string $symbol):string
    {
        return $dir.'/live/depth-'.hash('sha256',json_encode([$account,$exchange,$symbol],JSON_THROW_ON_ERROR)).'.json';
    }

    /** One bounded file per live market. No query for fresh evidence and no private strategy data. */
    public static function recordDepth(string $dir,array $data):void
    {
        $m=$data['market'];$rules=$data['rules'];
        $at=$data['at'];$until=$data['valid_until'];
        if (!is_dir($dir.'/live') || is_link($dir.'/live')) { return; }
        $path=self::bookFile($dir,$m['account_id'],$m['exchange'],$m['symbol']);
        if (is_link($path)) { return; }
        $now=(int)(microtime(true)*1000);
        if (!is_int($at) || !is_int($until) || $now<$at || $now>=$until || empty($data['bids'])
            || ($rules['live_fee_policy_ready']??true)!==true || !isset($rules['highest_fee'],$rules['tick_size'])
            || !in_array($rules['fee_asset']??null,['base','quote','give','get'],true)) { return; }
        $fee=D::value($rules['highest_fee']);$step=D::value($rules['tick_size'],true);
        if (D::cmp($fee,'1')>=0) { return; }
        $bids=[];$previous=null;
        foreach (array_slice($data['bids'],0,32) as [$price,$qty]) {
            $p=D::value($price,true);$q=D::value($qty,true);
            if ($previous!==null && D::cmp($previous,$p)<=0) { return; }
            $previous=$p;
            $bids[]=[$p,$q];
        }
        Paths::atomicStatusJson($path,['time_ms'=>$at,'until'=>$until,'bids'=>$bids,
            'rule'=>['fee_asset'=>$rules['fee_asset'],'taker_fee'=>$fee,'tick_size'=>$step]
                +array_intersect_key($rules,array_flip(['amount_step','minimum_profit']))]);
    }

    /** Insufficient depth cannot provide a full-position liquidation estimate. */
    public static function liquidation(string $quantity,array $bids,string $fee,bool $baseFee):?string
    {
        if (D::cmp($quantity,'0')<=0 || D::cmp($fee,'0')<0 || D::cmp($fee,'1')>=0) { return null; }
        $remaining=$baseFee?D::div($quantity,D::add('1',$fee)):$quantity;
        $proceeds='0';
        foreach ($bids as [$price,$units]) {
            if (D::cmp((string)$price,'0')<=0 || D::cmp((string)$units,'0')<=0) { return null; }
            $take=D::min((string)$units,$remaining);
            $proceeds=D::add($proceeds,D::mul($take,(string)$price));
            $remaining=D::sub($remaining,$take);
            if (D::cmp($remaining,'0')===0) {
                return $baseFee?$proceeds:D::mul($proceeds,D::sub('1',$fee));
            }
        }
        return null;
    }

    /** Positions use remaining inventory, never add reserved units a second time. */
    private function inventory(string $dir,array $account,array $valuation,array $filters):iterable
    {
        $venue=$account['exchange'];$lots=$books=$config=[];
        if ($account['mode']==='paper') {
            $db=self::database($dir.'/paper/paper.sqlite');
            if (!$db) { return; }
            $run=\Trademinator\Client\M4\Archive::read($db,$account['id'],false);
            if (!$run || $run['simulation_uuid']!==$account['simulation']) { return; }
            $state=$run['state'];
            $config=$run['config']['markets'];
            $books=$state['books']??[];
            foreach ($state['lots'] as $lot) {
                if (D::cmp($lot['remaining'],'0')<=0) { continue; }
                $price=$lot['unit_cost']??null;
                $cost=$lot['remaining_cost']??($price===null?null:D::mul($price,$lot['remaining']));
                $at=$lot['acquired_at_ms']??null;
                if (preg_match('/^fill-(\d+)$/D',$lot['id'],$m)) {
                    $index=(int)$m[1]-1;$at=$state['fills'][$index]['time_ms']??null;
                    if ($at===null && isset($state['_history'])) {
                        $q=$db->prepare("SELECT payload,digest FROM archived_state WHERE run_id=? AND kind='fills' AND item_key=?");$q->execute([$account['id'],(string)$index]);$fill=$q->fetch(PDO::FETCH_ASSOC);$q->closeCursor();
                        if ($fill) { $at=json_decode(\Trademinator\Client\M4\Archive::unpack($fill['payload'],$fill['digest']),true,512,JSON_THROW_ON_ERROR)['time_ms']; }
                    }
                }
                $lots[$lot['symbol']][]=[$lot['remaining'],$cost,$at];
            }
        } else {
            if (!is_file($dir.'/client.sqlite')) { return; }
            $db=new Database($dir.'/client.sqlite',true);
            $ledger=new Ledger($db);
            $q=$db->pdo()->prepare('SELECT id,symbol FROM markets WHERE account_id=?');
            $q->execute([$account['id']]);
            foreach ($q as $m) {
                $path=self::bookFile($dir,$account['id'],$venue,$m['symbol']);
                if (is_file($path) && !is_link($path) && !is_link(dirname($path)) && filesize($path)<=16384) {
                    $evidence=json_decode((string)file_get_contents($path),true,8);
                    $now=(int)(microtime(true)*1000);
                    if (isset($evidence['time_ms'],$evidence['until'],$evidence['bids'],$evidence['rule'])
                        && $evidence['time_ms']<=$now && $evidence['until']>$now) {
                        $books[$m['symbol']]=$evidence;
                        $config[$m['symbol']]=$evidence['rule'];
                    }
                }
                foreach ($ledger->marketLots($m['id']) as $lot) {
                    if (D::cmp($lot['quantity'],'0')<=0) { continue; }
                    $origin=$lot['origin']??[];
                    while (isset($origin['acquisition'])) { $origin=$origin['acquisition']; }
                    $known=empty($origin['estimated']) || ($origin['basis']['source']??null)==='user';
                    $lots[$m['symbol']][]=[$lot['quantity'],$known?$lot['cost_amount']:null,self::ms($lot['acquired_at'])];
                }
            }
        }
        foreach ($lots as $symbol=>$positions) {
            [$base,$quote]=explode('/',$symbol);
            if (!self::matches($filters,compact('symbol','base','quote'))
                || (!empty($filters['asset']) && !in_array($filters['asset'],[$base,$quote],true))) { continue; }
            $quantity=$cost='0';$oldest=null;
            foreach ($positions as [$units,$basis,$at]) {
                $quantity=D::add($quantity,$units);
                $cost=$basis===null || $cost===null?null:D::add($cost,$basis);
                if ($at!==null) { $oldest=min($at,$oldest??$at); }
            }
            $m=$valuation['markets'][$symbol]??null;
            $now=(int)(microtime(true)*1000);
            $mark=$m && $m[1]<=$now && $now-$m[1]<=$m[2]?D::mul($quantity,$m[0]):null;
            $liquidation=$breakEven=null;
            if (isset($config[$symbol]['taker_fee'])) {
                $rule=$config[$symbol];
                $fee=$rule['taker_fee'];
                $baseFee=in_array($rule['fee_asset'],['base','give'],true);
                $proceedsFactor=$baseFee?D::div('1',D::add('1',$fee)):D::sub('1',$fee);
                if ($cost!==null && D::cmp(D::mul($quantity,$proceedsFactor),'0')>0) {
                    $breakEven=D::step(D::div($cost,D::mul($quantity,$proceedsFactor)),$rule['tick_size'],true);
                }
                if (isset($books[$symbol]['time_ms']) && $books[$symbol]['time_ms']<=$now &&
                    ($account['mode']==='live' || ($mark!==null && $now-$books[$symbol]['time_ms']<=$m[2]))) {
                    $liquidation=self::liquidation($quantity,$books[$symbol]['bids']??[],$fee,$baseFee);
                }
            }
            $marketGain=$cost!==null && $mark!==null?D::sub($mark,$cost):null;
            $netGain=$cost!==null && $liquidation!==null?D::sub($liquidation,$cost):null;
            yield compact('venue','symbol','quantity','cost','oldest','mark','liquidation','breakEven','marketGain','netGain');
        }
    }
}

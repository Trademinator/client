<?php
declare(strict_types=1);
namespace Trademinator\Client\M3;

use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger,HistoryIndex};

/** Net conversion receipts. Original documents stay separate from exchange observations. */
final class Supplement
{
    private const REQUIRED=['timestamp','from_currency','from_amount','to_currency','to_amount'];
    private const OPTIONAL=['conversion_id','price','price_currency','datetime','exchange'];

    public function __construct(private Database $db) {}

    public static function parse(string $csv,string $exchange):array
    {
        if (strlen($csv)>12000 || !preg_match('//u',$csv) || preg_match('/[\x00-\x09\x0b\x0c\x0e-\x1f]/',$csv)) {
            throw new RuntimeException('csv_invalid');
        }
        $lines=preg_split('/\r\n?|\n/',rtrim(preg_replace('/^\xef\xbb\xbf/','',$csv),"\r\n"));
        $fields=static function(string $line):array {
            if (!preg_match('/^(?:"[^"]*"|[^",]*)(?:,(?:"[^"]*"|[^",]*))*$/D',$line)) {
                throw new RuntimeException('csv_invalid');
            }
            return array_map('trim',str_getcsv($line,',','"',''));
        };
        $head=$fields(array_shift($lines));
        $native=(bool)array_diff(self::REQUIRED,$head);
        if (!$lines || count($lines)>100 || count(array_unique($head))!==count($head)
            || (!$native && (array_diff($head,self::REQUIRED,self::OPTIONAL)
            || (in_array('datetime',$head,true) && $exchange!=='bitso')))) {
            throw new RuntimeException('csv_invalid');
        }
        $rows=$events=[];
        foreach ($lines as $line) {
            $values=$fields($line);
            if (count($values)!==count($head)) { throw new RuntimeException('csv_invalid'); }
            $rows[]=array_combine($head,$values);
        }
        if ($native) { $rows=NativeCsv::normalize($head,$rows,$exchange); }
        foreach ($rows as $r) {
            $from=Normalize::currency(strtoupper($r['from_currency']));
            $to=Normalize::currency(strtoupper($r['to_currency']));
            if ($from===$to || ($r['exchange']??$exchange)!==$exchange
                || !preg_match('/^[1-9]\d{9}(?:\d{3})?$/D',$r['timestamp'])
                || !preg_match('/^[A-Za-z0-9._:-]{0,100}$/D',$r['conversion_id']??'')) {
                throw new RuntimeException('csv_invalid');
            }
            $seconds=strlen($r['timestamp'])===10;
            $ms=(int)$r['timestamp']*($seconds?1000:1);
            $e=['from'=>$from,'to'=>$to,'at'=>$ms,'seconds'=>$seconds,
                'native'=>$native,'out'=>Ledger::decimal($r['from_amount'],true),'in'=>Ledger::decimal($r['to_amount'],true)];
            if (isset($r['execution'])) { $e['execution']=$r['execution']; }
            if (($r['conversion_id']??'')!=='') { $e['ref']=$r['conversion_id']; }
            if (($r['price']??'')!=='' || ($r['price_currency']??'')!=='') {
                $e['rate']=Ledger::decimal($r['price']??'',true);
                $e['unit']=strtoupper($r['price_currency']??'');
                if (!in_array($e['unit'],[$from,$to],true)) { throw new RuntimeException('csv_invalid'); }
            }
            // Without unique execution IDs two conversions in this bucket are ambiguous.
            $key=hash('sha256',Numbers::json([intdiv($ms,1000),$from,$to]));
            if (isset($events[$key]) && $events[$key]!==$e) { throw new RuntimeException('csv_conflict'); }
            $events[$key]=$e;
        }
        return $events;
    }

    /** Prefer finer time, explicit identity and quoted rate. Never guess between inconsistent legs. */
    public static function events(array $docs,string $exchange):array
    {
        ksort($docs);
        $all=$refs=[];
        foreach ($docs as $digest=>$csv) {
            if (str_starts_with($digest,'-') || str_starts_with($digest,'@')) { continue; }
            if (hash('sha256',$csv)!==$digest) { throw new RuntimeException('csv_invalid'); }
            foreach (self::parse($csv,$exchange) as $key=>$e) {
                if (isset($e['ref'])) {
                    if (($refs[$e['ref']]??$key)!==$key) { throw new RuntimeException('csv_conflict'); }
                    $refs[$e['ref']]=$key;
                }
                if (isset($all[$key])) {
                    $old=$all[$key];
                    if ((isset($old['execution'],$e['execution']) && $old['execution']!==$e['execution'])
                        || $old['out']!==$e['out'] || $old['in']!==$e['in']
                        || (isset($old['ref'],$e['ref']) && $old['ref']!==$e['ref'])
                        || (!$old['seconds'] && !$e['seconds'] && $old['at']!==$e['at']
                            && !($exchange==='ndax' && $old['native'] && $e['native'] && isset($old['ref'])!==isset($e['ref'])))) {
                        throw new RuntimeException('csv_conflict');
                    }
                    if (!$old['seconds'] && ($e['seconds'] || isset($old['ref']) || !isset($e['ref']))) { $e['seconds']=false; $e['at']=$old['at']; }
                    if (isset($old['rate']) && (!isset($e['rate']) || strlen($old['rate'])>strlen($e['rate']))) {
                        $e['rate']=$old['rate']; $e['unit']=$old['unit'];
                    }
                    $e+=$old;
                }
                $all[$key]=$e;
            }
        }
        return Conversions::merge($docs,$all);
    }

    public function upload(string $id,string $csv,int $since,bool $save,bool $remove=false):array
    {
        $work=function()use($id,$csv,$since,$save,$remove):array {
            $a=new Accounting($this->db);
            $row=$a->rows('SELECT exchange,hard_t0_json,supplementary_json FROM exchange_accounts WHERE id=?',[$id])[0];
            $docs=Numbers::decode($row['supplementary_json']);
            $digest=hash('sha256',$csv);
            $known=isset($docs[$digest]);
            if ($remove && !$known) { throw new RuntimeException('review_stale'); }
            unset($docs['-'.$digest]);
            $docs[$digest]=$csv;
            if (array_sum(array_map('strlen',array_filter($docs,static fn($k)=>!str_starts_with($k,'@'),ARRAY_FILTER_USE_KEY)))>262144) { throw new RuntimeException('csv_invalid'); }
            try {
                $events=self::events($docs,$row['exchange']);
                $incoming=self::parse($csv,$row['exchange']);
            } catch (\Throwable $ex) {
                throw new RuntimeException($ex->getMessage()==='csv_conflict'?'csv_conflict':'csv_invalid');
            }
            $floor=max($since,(Numbers::decode($row['hard_t0_json'])['cutoff_ms']??-1)+1);
            $summary=[];
            foreach ($incoming as $key=>$e) {
                if ($e['at']<$floor || $e['at']>(int)(microtime(true)*1000)) { throw new RuntimeException('csv_range'); }
                $e=$events[$key];
                $match=!$known && $this->match($id,$e);
                $summary[]=Numbers::iso($e['at']).'  '.$e['out'].' '.$e['from'].' → '.$e['in'].' '.$e['to']
                    .(isset($e['execution']['fees'][0])?' · fee '.$e['execution']['fees'][0]['cost'].' '.$e['execution']['fees'][0]['currency']:'')
                    .($match?' (API)':' (CSV)').(isset($e['ref'])?' #'.$e['ref']:'')
                    .(isset($e['rate'])?' · '.$e['rate'].' '.$e['unit']:'');
            }
            if ($save && (!$known || $remove)) {
                if ($remove) {
                    unset($docs[$digest]);
                    $docs['-'.$digest]=$csv;
                }
                (new Reconciler($this->db))->invalidate($id);
                $a->execute('UPDATE exchange_accounts SET supplementary_json=? WHERE id=?',[Numbers::json($docs),$id]);
                $a->execute('DELETE FROM history_watermarks WHERE account_id=?',[$id]);
                $a->touch($id);
            }
            return ['summary'=>$summary,'known'=>$known && !$remove,'digest'=>$digest];
        };
        // A preview is advisory. Only the final validation needs BEGIN IMMEDIATE.
        return $save?$this->db->transaction($work):$work();
    }

    /** Compare net currency movements, independently of book orientation. */
    private function match(string $id,array $e):bool
    {
        if (isset($e['window'])) { $e=$e['window']; }
        $p=$this->db->pdo();
        $start=$e['start']??intdiv($e['at'],1000)*1000;
        $end=isset($e['start'])?$e['at']+1:$start+1000;
        $sql='SELECT o.exchange_order_id,o.metadata_json FROM orders o WHERE o.id IN (
            SELECT order_id FROM order_history_fills WHERE account_id=? AND at_ms BETWEEN ? AND ?
            UNION SELECT order_id FROM order_history_fills WHERE account_id=? AND position=?
            UNION SELECT id FROM orders WHERE account_id=? AND exchange_order_id=?';
        $params=[$id,$start,$end-1,$id,$e['ref']??null,$id,$e['native']?null:($e['ref']??null)];
        // During an old database upgrade, include orders the background index has not reached.
        if (!HistoryIndex::ready($p)) {
            $sql.=' UNION SELECT u.id FROM orders u WHERE u.account_id=? AND NOT EXISTS
                (SELECT 1 FROM order_history_index i WHERE i.order_id=u.id)';
            $params[]=$id;
        }
        $q=$p->prepare($sql.') AND o.account_id=?');
        $q->execute([...$params,$id]);
        $out=$in='0'; $found=false;
        // An approved paired ledger movement is already financial evidence.
        // Never identify an ordinary deposit or withdrawal as a conversion by amount alone.
        $ops=$p->prepare("SELECT metadata_json FROM operations WHERE account_id=? AND occurred_at>=? AND occurred_at<?
            AND kind='deposit' AND currency=?");
        $ops->execute([$id,Numbers::iso($start),Numbers::iso($end),$e['to']]);
        foreach ($ops as $op) {
            $credit=Numbers::decode($op['metadata_json'])['m3']['evidence']??[];
            $debit=$credit['exchange_event']['debit']??null;
            if (($debit['currency']??null)!==$e['from']) { continue; }
            $found=true;
            $out=Numbers::add($out,$debit['amount']);
            $in=Numbers::add($in,$credit['amount']);
        }
        foreach ($q as $row) {
            $meta=Numbers::decode($row['metadata_json'])['m3']??[];
            if (in_array($meta['origin']??null,['supplementary_csv','balance_inference'],true)) { continue; }
            foreach ($meta['fills']??[] as $f) {
                $shared=isset($e['ref']) && ($f['id']===$e['ref'] || (!$e['native'] && $row['exchange_order_id']===$e['ref']));
                if (!$shared && ($f['timestamp']<$start || $f['timestamp']>=$end)) { continue; }
                [$base,$quote]=explode('/',$f['symbol']);
                $sell=$f['side']==='SELL';
                if (($sell?$base:$quote)!==$e['from'] || ($sell?$quote:$base)!==$e['to']) {
                    if ($shared) { throw new RuntimeException('csv_conflict'); }
                    continue;
                }
                $found=true;
                $out=Numbers::add($out,$sell?$f['amount']:$f['cost']);
                $in=Numbers::add($in,$sell?$f['cost']:$f['amount']);
                foreach ($f['fees'] as $fee) {
                    if ($fee['currency']===$e['from']) { $out=bcadd($out,$fee['cost'],24); }
                    if ($fee['currency']===$e['to']) { $in=bcsub($in,$fee['cost'],24); }
                }
            }
        }
        if ($found && (bccomp($out,$e['out'],24)!==0 || bccomp($in,$e['in'],24)!==0)) {
            throw new RuntimeException('csv_conflict');
        }
        return $found;
    }

    public static function fill(string $key,array $e,bool $buy):array
    {
        $amount=$buy?$e['in']:$e['out'];
        $cost=$buy?$e['out']:$e['in'];
        if (isset($e['execution'])) {
            $x=$e['execution'];
            return Normalize::trade($x+['id'=>'csv:'.$key,'order'=>'csv:'.$key,'timestamp'=>$e['at'],
                'price'=>bcdiv($x['cost'],$x['amount'],24)]);
        }
        return Normalize::trade(['id'=>'csv:'.$key,'order'=>'csv:'.$key,
            'symbol'=>$buy?$e['to'].'/'.$e['from']:$e['from'].'/'.$e['to'],
            'side'=>$buy?'BUY':'SELL','timestamp'=>$e['at'],'amount'=>$amount,
            'cost'=>$cost,'price'=>bcdiv($cost,$amount,24),'fees'=>[]]);
    }

    /** Validate the independent document source before comparing API-only history. */
    public static function documented(array $account,array $order):bool
    {
        $m=Numbers::decode($order['metadata_json'])['m3']??[];
        if (!in_array($m['origin']??null,['supplementary_csv','balance_inference'],true)) { return false; }
        $key=substr($order['exchange_order_id'],4);
        static $last=null,$events=[];
        $signature=hash('sha256',$account['exchange']."\0".$account['supplementary_json']);
        if ($last!==$signature) {
            $events=self::events(Numbers::decode($account['supplementary_json']),$account['exchange']);
            $last=$signature;
        }
        $f=self::fill($key,$events[$key]??throw new RuntimeException('csv_invalid'),$order['side']==='BUY');
        $origin=isset($events[$key]['inferred'])?'balance_inference':'supplementary_csv';
        if ($m['origin']!==$origin || ($m['history_evidence']['source']??null)!==$origin
            || ($m['history_evidence']['event']??null)!==$key || $order['side']!==$f['side']
            || $m['fills']!==[$f['id']=>$f] || $order['filled_quantity']!==$f['amount'] || $order['cost_amount']!==$f['cost']
            || $order['exchange_order_id']!==$f['order'] || $m['fees']!==$f['fees']) { throw new RuntimeException('csv_conflict'); }
        return true;
    }

    /** Called after true API fills are persisted, before the ordinary lot replay. */
    public function apply(string $id,array $batch,array $settings):void
    {
        $a=new Accounting($this->db);
        $account=$a->rows("SELECT exchange,supplementary_json,hard_t0_json FROM exchange_accounts
            WHERE id=? AND supplementary_json<>'{}'",[$id])[0]??null;
        if (!$account) { return; }
        $docs=Numbers::decode($account['supplementary_json']);
        $events=self::events($docs,$account['exchange']);
        foreach ($docs as $digest=>$csv) {
            if (str_starts_with($digest,'-')) {
                foreach (self::parse($csv,$account['exchange']) as $key=>$e) {
                    $events[$key]??=$e+['retired'=>true];
                }
            }
        }
        $cutoff=Numbers::decode($account['hard_t0_json'])['cutoff_ms']??-1;
        $ledger=new Ledger($this->db);
        foreach ($events as $key=>$e) {
            if (isset($e['inferred']) && $e['account']!==$id) { throw new RuntimeException('conversion_invalid'); }
            if ($e['at']<=$cutoff) { continue; }
            if ($e['at']>($batch['at_ms']??0)) { throw new RuntimeException('csv_range'); }
            $old=$a->rows('SELECT * FROM orders WHERE account_id=? AND exchange_order_id=?',[$id,'csv:'.$key])[0]??null;
            $api=isset($e['retired']) || $this->match($id,$e);
            $origin=isset($e['inferred'])?'balance_inference':'supplementary_csv';
            if (isset($e['inferred']) && $api!==($e['superseded']??false)) {
                unset($e['retired']);
                $e['superseded']=$api;
                $docs['@'.$key]=Numbers::json($e);
                (new Conversions($this->db))->save($id,$docs);
            }
            $buy=$e['from']===$settings['valuation_quote'] || ($settings['currency_markets'][$e['to']]??null)===$e['to'].'/'.$e['from'];
            $f=self::fill($key,$e,$old?$old['side']==='BUY':$buy);
            if ($old) {
                $meta=Numbers::decode($old['metadata_json'])['m3']??[];
                if (!in_array($meta['origin']??null,['supplementary_csv','balance_inference'],true)) { throw new RuntimeException('csv_conflict'); }
                if (!$api && $meta['fills']===[$f['id']=>$f]) { continue; }
                // Only derived CSV projections can be retired. The signed-off document remains.
                $a->execute('DELETE FROM buys_vs_sells WHERE account_id=? AND (buy_order_id=? OR sell_order_id=?)',
                    [$id,$old['id'],$old['id']]);
                $a->execute('DELETE FROM orders WHERE account_id=? AND id=?',[$id,$old['id']]);
                $a->touch($id,$old['market_id']);
            }
            if ($api) { continue; }
            $market=$a->market($id,$f['symbol']);
            $ledger->recordOrder(['account_id'=>$id,'market_id'=>$market['id'],'exchange_order_id'=>$f['order'],
                'side'=>$f['side'],'order_type'=>'UNKNOWN','status'=>'history_only','quantity'=>null,
                'filled_quantity'=>$f['amount'],'price'=>$f['price'],'average_price'=>$f['price'],'cost_amount'=>$f['cost'],
                'occurred_at'=>Numbers::iso($f['timestamp']),'updated_at'=>Numbers::iso($batch['at_ms']),
                'metadata'=>['m3'=>['origin'=>$origin,'kind'=>'CONVERSION','submission'=>'confirmed','client_order_id'=>null,
                    'history_evidence'=>['source'=>$origin,'event'=>$key],'fills'=>[$f['id']=>$f],'fees'=>$f['fees']]]]);
        }
    }
}

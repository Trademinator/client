<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use PDO;
use RuntimeException;
use Trademinator\Client\M1\{Database,Ledger};
use Trademinator\Client\M3\{Lots,Numbers};
use Trademinator\Client\M4\{Decimal as D,Engine,FillEstimate};
use Trademinator\Client\M5\{CycleArchive,ManagedArchive};

/**
 * Read-only, account-scoped projections for the reporting worker.
 * Archive and report reads must never promote a checkpoint or invoke migrations.
 */
final class OrderHistory
{
    private static function reader(string $file):?PDO
    {
        if (!is_file($file)) { return null; }
        foreach (['','-shm','-wal','-journal'] as $suffix) {
            if (is_link($file.$suffix)) { throw new RuntimeException('history_unavailable'); }
        }
        if (is_link(dirname($file))) { throw new RuntimeException('history_unavailable'); }
        $db=new PDO('sqlite:'.$file,null,null,[PDO::SQLITE_ATTR_OPEN_FLAGS=>PDO::SQLITE_OPEN_READONLY,
            PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
        $db->exec('PRAGMA busy_timeout=0; PRAGMA query_only=ON; PRAGMA trusted_schema=OFF');
        return $db;
    }

    private static function safeJson(string $file):array
    {
        if (is_link($file) || !is_file($file)) { throw new RuntimeException('history_unavailable'); }
        return json_decode(file_get_contents($file),true,512,JSON_THROW_ON_ERROR);
    }

    /** Only active ancestors are authoritative. Exclude rolled-back and orphaned checkpoints. */
    public static function archives(string $dir,string $account,?ArchiveSession $session=null):iterable
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$account)) { throw new RuntimeException('invalid_arguments'); }
        $root=$dir.'/hard-points/'.$account;
        if (is_link(dirname($root)) || is_link($root)) { throw new RuntimeException('history_unavailable'); }
        if (!is_file($root.'/active.json')) { return; }
        $active=self::safeJson($root.'/active.json');
        if (($active['account_id']??null)!==$account) { throw new RuntimeException('history_unavailable'); }
        $id=$active['id']??'';
        $seen=[];
        while ($id!==null) {
            if (!is_string($id) || !preg_match('/^[0-9]{10,18}$/D',$id) || isset($seen[$id])) {
                throw new RuntimeException('history_unavailable');
            }
            $seen[$id]=true;
            $path=$root.'/'.$id;
            if (is_link($path)) { throw new RuntimeException('history_unavailable'); }
            $manifest=self::safeJson($path.'/manifest.json');
            $file=$path.'/archive.sqlite';
            $verified=$session?->get($file,$manifest['archive']['sha256']??'',$manifest['hard_json_sha256']??'');
            if (($manifest['account_id']??null)!==$account || ($manifest['id']??null)!==$id
                || is_link($file) || !is_file($file) || (is_file($file.'-wal') && filesize($file.'-wal')>0) || is_link($path.'/hard.json')
                || !is_file($path.'/hard.json')
                || ($verified===null && !hash_equals($manifest['archive']['sha256']??'',hash_file('sha256',$file)))
                || ($verified===null && !hash_equals($manifest['hard_json_sha256']??'',hash_file('sha256',$path.'/hard.json')))) {
                throw new RuntimeException('history_unavailable');
            }
            // Both hard-point writers serialize the identity and parent before state.
            // Keep large embedded ledger snapshots out of memory when traversing ancestry.
            if ($verified!==null) {
                $parent=$session->parent($file,$manifest['archive']['sha256'],$manifest['hard_json_sha256']);
            } else {
                $header=file_get_contents($path.'/hard.json',false,null,0,4096);
                $hard=preg_match('/,\s*"state"\s*:/',$header,$delimiter,PREG_OFFSET_CAPTURE)
                    ? Numbers::decode(substr($header,0,$delimiter[0][1]).'}')
                    : self::safeJson($path.'/hard.json');
                if (($hard['account_id']??null)!==$account || ($hard['id']??null)!==$id) {
                    throw new RuntimeException('history_unavailable');
                }
                $parent=$hard['parent_hardpoint']??null;
                unset($hard);
            }
            $reader=$verified??self::reader($file);
            if (!$reader || Database::schemaVersion($reader)<1) { throw new RuntimeException('history_unavailable'); }
            if ($verified===null && $session) { $reader=$session->keep($file,$manifest['archive']['sha256'],$reader,$parent,$manifest['hard_json_sha256']); }
            yield $id=>$reader;
            $id=$parent;
        }
    }

    /** Presentation-only activity. Incomplete indexes fail visibly rather than hiding a wallet. */
    public static function walletActivity(PDO $db,string $dir,array $args,?int $now=null):array
    {
        $now??=(int)floor(microtime(true)*1000);
        $since=$now-7*86400000;
        $account=$args['account']??'';$mode=$args['mode']??'';$currencies=[];
        if (!is_string($account) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$account)
            || !in_array($mode,['paper','live'],true)) { throw new RuntimeException('invalid_arguments'); }
        $add=static function(string $symbol)use(&$currencies):void {
            foreach (explode('/',$symbol) as $currency) { if ($currency!=='') { $currencies[$currency]=true; } }
        };
        if ($mode==='paper') {
            $paper=self::reader($dir.'/paper/paper.sqlite');
            if (!$paper || str_starts_with($account,'damaged-')) { throw new RuntimeException('history_unavailable'); }
            $paper->beginTransaction();
            try {
                $run=\Trademinator\Client\M4\Archive::read($paper,$account,false);
                if (!$run || empty($args['simulation']) || $run['simulation_uuid']!==$args['simulation']) {
                    throw new RuntimeException('history_unavailable');
                }
                $state=$run['state'];
                foreach ($state['orders'] as $order) {
                    if (Engine::open($order) || ($order['created_at_ms']??0)>=$since || ($order['closed_at_ms']??0)>=$since || ($order['cancel_at_ms']??0)>=$since) {
                        $add($order['symbol']);
                    }
                }
                foreach ($state['fills'] as $fill) {
                    if ($fill['time_ms']>=$since) { $add($fill['symbol']??$state['orders'][$fill['order_id']]['symbol']??''); }
                }
                if (isset($state['_history'])) {
                    $q=$paper->prepare('SELECT complete FROM paper_history_state WHERE run_id=?');$q->execute([$account]);
                    if ((int)$q->fetchColumn()!==1) { throw new RuntimeException('history_unavailable'); }
                    $q=$paper->prepare("SELECT DISTINCT symbol FROM paper_history_meta WHERE run_id=? AND kind=? AND time_ms>=? LIMIT 5001");
                    foreach (['orders','fills'] as $kind) {
                        $q->execute([$account,$kind,$since]);$symbols=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();
                        if (count($symbols)>5000) { throw new RuntimeException('history_unavailable'); }
                        foreach ($symbols as $symbol) { $add($symbol); }
                    }
                }
            } finally { $paper->rollBack(); }
        } else {
            if (!empty($args['simulation'])) { throw new RuntimeException('invalid_arguments'); }
            $q=$db->prepare('SELECT 1 FROM exchange_accounts WHERE id=?');$q->execute([$account]);
            if (!$q->fetchColumn()) { throw new RuntimeException('history_unavailable'); }
            $read=static function(PDO $reader)use($account,$since,$add):void {
                if (!\Trademinator\Client\M1\HistoryIndex::ready($reader)) { throw new RuntimeException('history_unavailable'); }
                // Three bounded, indexed sources: placements, fills and still-open orders.
                $sql="SELECT DISTINCT m.symbol FROM markets m WHERE m.account_id=? AND m.id IN (
                    SELECT market_id FROM order_history_index WHERE account_id=? AND created_ms>=?
                    UNION SELECT o.market_id FROM order_history_fills f JOIN orders o ON o.id=f.order_id
                        WHERE f.account_id=? AND f.at_ms>=?
                    UNION SELECT o.market_id FROM markets active JOIN orders o ON o.market_id=active.id
                        WHERE active.account_id=? AND o.status IN ('open','partially_filled')) LIMIT 5001";
                $q=$reader->prepare($sql);$q->execute([$account,$account,$since,$account,$since,$account]);
                $symbols=$q->fetchAll(PDO::FETCH_COLUMN);$q->closeCursor();
                if (count($symbols)>5000) { throw new RuntimeException('history_unavailable'); }
                foreach ($symbols as $symbol) { $add($symbol); }
            };
            $read($db);
            // Hard-point archives retain recent orders after promotion. Never infer inactivity from the live tail alone.
            foreach (self::archives($dir,$account) as $archive) { $read($archive); }
        }
        return ['account'=>$account,'mode'=>$mode,'simulation'=>$args['simulation']??null,
            'checked_at_ms'=>$now,'since_ms'=>$since,'complete'=>true,'currencies'=>array_keys($currencies)];
    }

    public static function runs(string $dir):array
    {
        $db=self::reader($dir.'/paper/paper.sqlite');
        if (!$db) { return []; }
        $runs=[];
        foreach ($db->query("SELECT id,simulation_uuid,config,json_extract(state,'$.time_ms') AS ended_ms,json_extract(state,'$.version') AS engine,json_extract(state,'$.upgraded_from') AS upgraded FROM runs ORDER BY id") as $row) {
            if (str_starts_with($row['id'],'damaged-')) { continue; }
            $config=json_decode($row['config'],true,512,JSON_THROW_ON_ERROR);
            $runs[]=['id'=>$row['id'],'simulation'=>$row['simulation_uuid'],'exchange'=>$config['execution_exchange'],'label'=>$config['label']??null,'ended_ms'=>(int)$row['ended_ms'],'comparable_to_live'=>$row['engine']===\Trademinator\Client\M4\TwoOrderEngine::VERSION && $row['upgraded']===null];
        }
        return $runs;
    }

    /** Load recent confirmed matches independently of the dashboard snapshot budget. */
    public static function recentSales(PDO $db,string $dir,array $args,bool $owner):array
    {
        $symbol=$args['symbol']??'';
        if (!is_string($symbol) || !preg_match('/^[A-Z0-9]{1,16}\/[A-Z0-9]{1,16}$/D',$symbol)) {
            throw new RuntimeException('invalid_arguments');
        }
        $recent=[];$exchange=null;
        $args['_details']=true;
        $args['_cycles']=false;$args['_recent']=true;
        foreach (self::stream($db,$dir,$args,$owner) as $order) {
            if ($order['side']!=='sell' || !empty($order['archive'])) { continue; }
            if (($args['mode']??'')==='live' && count($recent)===5
                && max(array_column($order['fills'],'time_ms')?:[0])<$recent[0]['time']) { break; }
            if (!empty($order['fills_incomplete'])) { throw new RuntimeException('history_unavailable'); }
            $exchange=$order['exchange'];
            $sale=['id'=>$order['id'],'quantity'=>'0','cost'=>'0','profit'=>'0','matches'=>[]];
            $time=0;
            foreach ($order['fills']??[] as $fill) {
                if (empty($fill['matches']) || !isset($fill['profit'],$fill['cost'])) { continue; }
                $time=max($time,$fill['time_ms']??0);
                foreach (['quantity','cost','profit'] as $field) { $sale[$field]=D::add($sale[$field],$fill[$field]); }
                foreach ($fill['matches'] as $match) {
                    // History exposes acquisition price; this view labels the execution's sale price.
                    $match['price']=$fill['price'];
                    $sale['matches'][]=$match;
                }
            }
            if (!$sale['matches']) { continue; }
            $sale['percent']=D::cmp($sale['cost'],'0')>0?D::mul(D::div($sale['profit'],$sale['cost']),'100'):null;
            $recent[]=compact('time','sale');
            usort($recent,static fn($a,$b)=>[$a['time'],(string)$a['sale']['id']]<=>[$b['time'],(string)$b['sale']['id']]);
            if (count($recent)>5) { array_shift($recent); }
        }
        $result=['sales'=>array_column($recent,'sale'),'exchange'=>$exchange];
        if (strlen(json_encode($result,JSON_THROW_ON_ERROR))>400000) { throw new RuntimeException('history_unavailable'); }
        return $result;
    }

    public static function page(PDO $db,string $dir,array $args,bool $owner):array
    {
        // Millisecond strings preserve the existing RPC scalar contract. The upper bound is exclusive.
        if (isset($args['from']) || isset($args['to'])) {
            foreach (['from','to'] as $key) {
                if (isset($args[$key]) && (!is_string($args[$key])
                    || !preg_match('/^[0-9]{1,16}$/D',$args[$key]) || (int)$args[$key]>8640000000000000)) {
                    throw new RuntimeException('invalid_arguments');
                }
            }
            $from=(int)($args['from']??0);$to=(int)($args['to']??8640000000000000);
            if ($from>=$to) { throw new RuntimeException('invalid_arguments'); }
            $args['_range']=[$from,$to];
        }
        if (($args['view']??'')==='list') { return self::listing($db,$dir,$args,$owner); }
        $page=$args['page']??0;
        if (!is_int($page) || $page<0) { throw new RuntimeException('invalid_arguments'); }
        $orders=[];
        $size=$index=$count=0;
        $args['_details']=true;
        $journal=($args['mode']??null)==='live'?self::reader($dir.'/live/live-orders.sqlite'):null;
        if ($journal) { $journal->beginTransaction(); }
        $args['_journal']=$journal;$args['_defer_cycles']=true;$args['_cycles']=true;
        try { foreach (self::stream($db,$dir,$args,$owner) as $order) {
            if (isset($args['_range'])) {
                [$from,$to]=$args['_range'];
                $inRange=$order['created_ms']>=$from && $order['created_ms']<$to;
                foreach ($order['fills'] as $fill) { $inRange=$inRange || ($fill['time_ms']>=$from && $fill['time_ms']<$to); }
                if (!$inRange) { continue; }
            }
            $cycle=$order['_cycle_meta']??['events'=>0,'bytes'=>0,'last_ms'=>0];unset($order['_cycle_meta']);
            $bytes=strlen(json_encode($order,JSON_THROW_ON_ERROR))+1;
            if ($cycle['events']) { $bytes+=$cycle['bytes']-($order['events']?0:1); }
            if ($bytes>400000) { throw new RuntimeException('history_order_too_large'); }
            if ($size+$bytes>400000 || $count>=20) {
                if ($index===$page) { return ['orders'=>$orders,'more'=>true,'page'=>$page]; }
                $index++;$size=$count=0;
            }
            $size+=$bytes;
            $count++;
            if ($index===$page) {
                if ($journal && $cycle['events']) {
                    $events=CycleArchive::timeline($journal,['account_id'=>$order['account'],'exchange'=>$order['exchange'],'symbol'=>$order['symbol']],$order['id']);
                    $eventBytes=array_sum(array_map(static fn($e)=>strlen(json_encode($e,JSON_THROW_ON_ERROR))+1,$events));
                    if (count($events)!==$cycle['events'] || $eventBytes!==$cycle['bytes']) { throw new RuntimeException('history_unavailable'); }
                    $order['events']=array_merge($events,$order['events']);
                    usort($order['events'],static fn($a,$b)=>$a['time_ms']<=>$b['time_ms']);
                }
                $orders[]=$order;
            }
        }
        return ['orders'=>$orders,'more'=>false,'page'=>$page];
        } finally { if ($journal) { $journal->rollBack(); } }
    }

    /** A bounded list projection. Detail/exports keep the existing evidence path. */
    private static function listing(PDO $db,string $dir,array $args,bool $owner):array
    {
        $count=$args['count']??20;
        if (!is_int($count) || $count<1 || $count>20) { throw new RuntimeException('invalid_arguments'); }
        $cursor=null;
        if (($args['cursor']??'')!=='') {
            try { $cursor=json_decode(base64_decode($args['cursor'],true)?:'',true,8,JSON_THROW_ON_ERROR); }
            catch (\Throwable) { throw new RuntimeException('invalid_arguments'); }
            if (!is_array($cursor) || !array_is_list($cursor) || count($cursor)!==2
                || (!is_string($cursor[0]) && !is_int($cursor[0])) || !is_string($cursor[1])
                || (($args['mode']??'')==='paper' ? !is_int($cursor[0]) || $cursor[0]<0 : !is_string($cursor[0]))
                || strlen((string)$cursor[0])>40 || strlen($cursor[1])>512) { throw new RuntimeException('invalid_arguments'); }
        }
        $args['_cursor']=$cursor;$args['_listing']=true;$args['_cycles']=false;
        $orders=[];$next=null;$size=0;
        foreach (self::stream($db,$dir,$args,$owner) as $order) {
            $bytes=strlen(json_encode($order,JSON_THROW_ON_ERROR))+1;
            if ($bytes>400000) { throw new RuntimeException('history_order_too_large'); }
            if (count($orders)===$count || $size+$bytes>400000) { return ['orders'=>$orders,'more'=>true,'next'=>$next]; }
            $size+=$bytes;
            $next=base64_encode(json_encode($order['_cursor'],JSON_THROW_ON_ERROR));
            unset($order['_cursor']);$orders[]=$order;
        }
        return ['orders'=>$orders,'more'=>false,'next'=>null];
    }

    private static function listCompare(array $a,array $b):int
    {
        return strcmp($a[0],$b[0])?:strcmp($a[1],$b[1]);
    }

    private static function listMatches(array $order,array $args):bool
    {
        if (($args['order']??'')!=='' && (string)$order['id']!==$args['order']) { return false; }
        $state=$order['status']==='open' && D::cmp($order['filled'],'0')>0?'partially_filled':$order['status'];
        if ($state==='canceled') { $state='cancelled'; }
        foreach (['role','side','state'] as $key) {
            if (($args[$key]??'')!=='' && $args[$key]!==($key==='state'?$state:$order[$key])) { return false; }
        }
        foreach (['search'=>'id','market'=>'symbol'] as $key=>$field) {
            if (($args[$key]??'')!=='' && stripos((string)$order[$field],$args[$key])===false) { return false; }
        }
        return true;
    }

    public static function stream(PDO $db,string $dir,array $args,bool $owner):iterable
    {
        $account=$args['account']??'';
        if (!is_string($account) || !preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$account)) {
            throw new RuntimeException('invalid_arguments');
        }
        if (($args['mode']??null)==='paper') {
            yield from self::paper($dir,$args,$owner);
            return;
        }
        if (($args['mode']??null)!=='live' || !empty($args['simulation'])) {
            throw new RuntimeException('invalid_arguments');
        }
        $lookup=$db->prepare('SELECT exchange FROM exchange_accounts WHERE id=?');
        $lookup->execute([$account]);
        $exchange=$lookup->fetchColumn();
        if ($exchange===false) { return; }
        if (($args['_details']??false)===true && !empty($args['symbol']) && is_file($dir.'/client.sqlite')) {
            // The active ledger already includes confirmed allocations, transfers and fees.
            $q=$db->prepare('SELECT id FROM markets WHERE account_id=? AND symbol=?');
            $q->execute([$account,$args['symbol']]);
            $marketId=$q->fetchColumn();
            if ($marketId!==false) {
                try {
                    $ledger=new Ledger(new Database($dir.'/client.sqlite',true));
                    $args['_remaining']=array_column($ledger->marketLots($marketId),'quantity','source_key');
                } catch (\Throwable) { unset($args['_remaining']); }
            }
        }
        $args['_positions']=null;
        try { $args['_positions']=self::reader($dir.'/live/queue-estimates.sqlite'); }
        catch (\Throwable) { /* Missing or damaged telemetry never hides a financial record. */ }
        $args['_owner']=$owner;
        $journal=array_key_exists('_journal',$args)?$args['_journal']:self::reader($dir.'/live/live-orders.sqlite');
        $ownTransaction=$journal && !$journal->inTransaction();
        if ($ownTransaction) { $journal->beginTransaction(); }
        try {
        $seen=[];
        if ($args['_listing']??false) {
            // Merge the newest head of each authoritative source. Old open orders in
            // the active ledger must not precede newer orders in an archive.
            $sources=[self::live($db,$journal,$args,$exchange,null,$seen)];$newer=[$db];
            foreach (self::archives($dir,$account) as $archive=>$reader) {
                $sourceArgs=$args;$sourceArgs['_newer']=$newer;
                $sources[]=self::live($reader,$journal,$sourceArgs,$exchange,(string)$archive,$seen);
                $newer[]=$reader;
            }
            while ($sources) {
                $best=null;
                foreach ($sources as $i=>$source) {
                    if (!$source->valid()) { unset($sources[$i]);continue; }
                    if ($best===null || self::listCompare($source->current()['_cursor'],$sources[$best]->current()['_cursor'])>0) { $best=$i; }
                }
                if ($best===null) { break; }
                yield $sources[$best]->current();$sources[$best]->next();
            }
            return;
        }
        yield from self::live($db,$journal,$args,$exchange,null,$seen);
        if (($args['order']??'')!=='' && $seen) { return; }
        if ($args['_recent']??false) { return; }
        $newer=[$db];
        foreach (self::archives($dir,$account,$args['_archive_session']??null) as $archive=>$reader) {
            $args['_newer']=$newer;
            yield from self::live($reader,$journal,$args,$exchange,(string)$archive,$seen);
            if (($args['order']??'')!=='' && $seen) { return; }
            $newer[]=$reader;
        }
        } finally { if ($ownTransaction) { $journal->rollBack(); } }
    }

    public static function acquiredAt(PDO $db,string $dir,array $account,string $lot,ArchiveSession $session):?int
    {
        if ($account['mode']==='paper') {
            if (!preg_match('/^fill-([1-9][0-9]*)$/D',$lot,$match)) { return null; }
            $p=self::reader($dir.'/paper/paper.sqlite');if (!$p) { return null; }
            $p->beginTransaction();
            try {
                $run=\Trademinator\Client\M4\Archive::read($p,$account['id'],false);if (!$run) { return null; }
                $index=(int)$match[1]-1;
                $fill=$run['state']['fills'][$index]??null;
                if ($fill===null) {
                    $q=$p->prepare("SELECT payload,digest FROM archived_state WHERE run_id=? AND kind='fills' AND item_key=?");$q->execute([$account['id'],(string)$index]);$r=$q->fetch();
                    if ($r) { $fill=json_decode(\Trademinator\Client\M4\Archive::unpack($r['payload'],$r['digest']),true,512,JSON_THROW_ON_ERROR); }
                }
                return ($fill['side']??'')==='buy'?(int)$fill['time_ms']:null;
            } finally { $p->rollBack(); }
        }
        $parts=explode(':',$lot,3);
        if (count($parts)!==3 || $parts[0]!=='order') { return null; }
        $sources=static function()use($db,$dir,$account,$session):iterable { yield $db;yield from self::archives($dir,$account['id'],$session); };
        foreach ($sources() as $source) {
            $q=$source->prepare('SELECT metadata_json,side FROM orders WHERE account_id=? AND id=?');$q->execute([$account['id'],$parts[1]]);$row=$q->fetch();$q->closeCursor();
            if (!$row) { continue; }
            if ($row['side']!=='BUY') { return null; }
            foreach (Numbers::decode($row['metadata_json'])['m3']['fills']??[] as $fill) { if ((string)$fill['id']===$parts[2]) { return (int)$fill['timestamp']; } }
            return null;
        }
        return null;
    }

    /** Never infer queue position from aggregate quantity at the same price. */
    public static function queue(array $order,array $book,array $candles=[],bool $paper=false):array
    {
        $at=$book['time_ms']??$book['observed_at_ms']??$book['timestamp']??null;
        $out=['type'=>'unavailable','at_ms'=>$at];
        $buy=$order['side']==='buy';
        $levels=$book[$buy?'bids':'asks']??[];
        if (!is_int($at) || !$levels || !isset($order['price'],$order['remaining'])) { return $out; }
        $volume='0';$count=0;$covered=false;
        foreach ($levels as [$price,$quantity]) {
            if (D::cmp(Numbers::decimal($price),$order['price'])*($buy?1:-1)<=0) {
                $covered=true;
                break;
            }
            $volume=D::add($volume,Numbers::decimal($quantity));
            $count++;
        }
        if (!$covered) { return $out+['depth_incomplete'=>true]; }
        $out=['type'=>$paper?'simulated':'estimated','at_ms'=>$at,
            'better_levels'=>$count,'better_volume'=>$volume];
        if ($paper && isset($order['queue'])) {
            $out['same_volume']=$order['queue'];
            $out['ahead']=D::add($volume,$order['queue']);
            // In the simulator a partial fill may already have consumed some equal-price depth.
            $name=$buy?'bids':'asks';
            $prior=array_slice($levels,0,$count);
            if (D::cmp($order['queue'],'0')>0) { $prior[]=[$order['price'],$order['queue']]; }
            if (isset($levels[$count]) && D::cmp($levels[$count][0],$order['price'])===0) { $count++; }
            $book[$name]=array_merge($prior,array_slice($levels,$count));
        }
        if (isset($order['eta'])) { $out['original_eta']=$order['eta']; }
        $estimate=FillEstimate::at($at,$order['side'],$order['price'],$order['remaining'],$book,[],$candles);
        if ($estimate!==null) {
            $out['eta']=$estimate;
            // Variation between available two- and three-bar samples. No synthetic confidence band.
            $short=FillEstimate::at($at,$order['side'],$order['price'],$order['remaining'],$book,[],array_slice($candles,-2));
            if ($short!==null && $short!==$estimate) {
                $out['eta_low']=min($short,$estimate);
                $out['eta_high']=max($short,$estimate);
            }
        }
        return $out;
    }

    /** Run only after the supervised worker has completed a real evaluation. No new market reads. */
    public static function observeLive(PDO $db,string $dir,array $market,array $visible,\Trademinator\Client\M5\StrategyProvider $strategy):void
    {
        $placed=array_column($visible,null,'id');
        $orders=$placed;
        $q=$db->prepare("SELECT exchange_order_id AS id,lower(side) AS side,price,remaining_quantity AS remaining
            FROM orders WHERE account_id=? AND market_id=? AND status IN ('open','partially_filled')");
        $q->execute([$market['account_id'],$market['id']]);
        foreach ($q as $row) { $orders[$row['id']]??=$row; }
        if (!$orders || count($orders)>100) { return; }
        $file=$dir.'/live/queue-estimates.sqlite';
        if (is_link(dirname($file)) || !is_dir(dirname($file))) { return; }
        foreach (['','-journal','-wal','-shm'] as $suffix) { if (is_link($file.$suffix)) { return; } }
        $cache=QueueArchive::open($file,true);if (!$cache) { return; }
        QueueArchive::install($cache,'positions');
        foreach ($orders as $id=>$order) {
            $position=$strategy->orderPosition($order,isset($placed[$id]));
            if (!isset($position['at_ms'])) { continue; }
            $original=array_intersect_key($position,array_flip(['original_eta','original_ahead','decision']));
            unset($position['decision']);
            QueueArchive::write($cache,'positions',['account'=>$market['account_id'],'symbol'=>$market['symbol'],'id'=>(string)$id,
                'at_ms'=>$position['at_ms'],'initial'=>Numbers::json($original),'current_json'=>Numbers::json($position)]);
        }
    }

    private static function position(PDO $db,string $account,string $symbol,string $id,bool $owner):array
    {
        $row=(QueueArchive::reader($db,'positions'))([$account,$symbol,$id]);
        if (!$row) { return []; }
        $initial=Numbers::decode($row['initial']);
        $current=Numbers::decode($row['current_json']);
        $out=['queue'=>self::pick($initial,'original_eta original_ahead')+
            self::pick($current,'type at_ms better_levels better_volume same_volume ahead eta eta_low eta_high depth_incomplete')];
        if (isset($initial['decision'])) {
            $out['decision']=self::pick($initial['decision'],'action confidence decision_at_ms period'.($owner?' model_id trigger news_check_id':''));
        }
        return $out;
    }

    public static function liveQueue(string $dir,string $account,string $symbol,string $id):array
    {
        try {
            $db=self::reader($dir.'/live/queue-estimates.sqlite');
            return $db?(self::position($db,$account,$symbol,$id,false)['queue']??[]):[];
        } catch (\Throwable) { return []; }
    }

    private static function pick(array $row,string $fields):array
    {
        return array_filter(array_intersect_key($row,array_flip(explode(' ',$fields))),is_scalar(...));
    }

    private static function finish(array $order):array
    {
        $amount=$cost='0';
        foreach ($order['fills'] as $fill) {
            $amount=D::add($amount,$fill['quantity']);
            $cost=D::add($cost,D::mul($fill['quantity'],$fill['price']));
            $order['events'][]=['type'=>'fill','fill_id'=>$fill['id']]+self::pick($fill,'time_ms price quantity');
        }
        if (D::cmp($amount,'0')>0 && D::cmp($amount,$order['filled'])===0) {
            $order['average_price']??=D::div($cost,$amount);
        }
        if (D::cmp($amount,$order['filled'])!==0) { $order['fills_incomplete']=true; }
        usort($order['events'],static fn($a,$b)=>$a['time_ms']<=>$b['time_ms']);
        $order['average']=$order['average_price']??null;
        $last=$order['events'][array_key_last($order['events'])]['time_ms']??null;
        $order['updated_ms']=max($last,$order['created_ms'],$order['updated_ms']??null);
        return $order;
    }

    /** Use the stored net realization and allocations. Do not run a new match against current inventory. */
    private static function sale(array $fill,array $matches,?string $profit,?string $basis=null):array
    {
        if ($profit===null || !$matches) { return $fill; }
        $cost=$units='0';$allocations=[];
        foreach ($matches as $match) {
            if (!isset($match['cost'],$match['quantity'],$match['lot_id'])) { return $fill; }
            $allocations[]=self::pick($match,'lot_id quantity cost');
            $cost=D::add($cost,$match['cost']);
            $units=D::add($units,$match['quantity']);
        }
        if (D::cmp($units,'0')<=0 || ($basis!==null && D::cmp($cost,$basis)!==0)) { return $fill; }
        $sale=MarketDetail::sales([['symbol'=>'','side'=>'sell','order_id'=>'one','quantity'=>$fill['quantity'],
            'price'=>$fill['price'],'allocations'=>$allocations,'realized_profit'=>$profit]],[],'')['sales'][0];
        foreach ($sale['matches'] as &$match) {
            $match['price']=D::div($match['cost'],$match['quantity']);
        }
        return $fill+['profit'=>$profit,'cost'=>$cost,'matches'=>$sale['matches']];
    }

    public static function recordOrigins(string $dir,string $simulation,array $origins):void
    {
        $file=$dir.'/paper/queue-estimates.sqlite';
        if (is_link(dirname($file))) { return; }
        foreach (['','-journal','-wal','-shm'] as $suffix) { if (is_link($file.$suffix)) { return; } }
        $db=QueueArchive::open($file,true);if (!$db) { return; }
        QueueArchive::install($db,'origins');
        foreach ($origins as $id=>$values) {
            QueueArchive::write($db,'origins',['simulation'=>$simulation,'order_id'=>(string)$id,
                'original_eta'=>$values['original_eta'],'original_ahead'=>$values['original_ahead']]);
        }
    }

    private static function paper(string $dir,array $args,bool $owner):iterable
    {
        $db=self::reader($dir.'/paper/paper.sqlite');
        if (!$db || str_starts_with($args['account'],'damaged-')) { return; }
        $db->beginTransaction();
        try {
        $row=\Trademinator\Client\M4\Archive::read($db,$args['account'],false);
        if (!$row || (!empty($args['simulation']) && $row['simulation_uuid']!==$args['simulation'])) { return; }
        $config=$row['config'];
        $state=$row['state'];
        $history=new \Trademinator\Client\M4\HistoryReader($db,$args['account'],$state);
        $simulation=$row['simulation_uuid'];
        unset($row);
        if ($args['_listing']??false) {
            foreach ($history->newestOrders(($args['symbol']??'')?:null,$args['_range']??null,$args['_cursor']??null) as $entry) {
                [$key,$raw]=$entry;
                $order=self::pick($raw,'id symbol side role price quantity remaining filled status')
                    +['account'=>$args['account'],'mode'=>'paper','simulation'=>$simulation,'exchange'=>$config['execution_exchange'],
                        'created_ms'=>$raw['created_at_ms'],'_cursor'=>$key];
                if (!self::listMatches($order,$args)) { continue; }
                if (isset($args['_range'])) {
                    [$from,$to]=$args['_range'];$inRange=$raw['created_at_ms']>=$from && $raw['created_at_ms']<$to;
                    if (!$inRange) {
                        foreach ($history->items('fills',(string)$raw['id']) as $fill) {
                            if ($fill['time_ms']>=$from && $fill['time_ms']<$to) { $inRange=true;break; }
                        }
                    }
                    if (!$inRange) { continue; }
                }
                yield $order;
            }
            return;
        }
        $origin=null;
        try {
            $queue=self::reader($dir.'/paper/queue-estimates.sqlite');
            if ($queue) { $origin=QueueArchive::reader($queue,'origins'); }
        } catch (\Throwable) { /* Original estimate absent. */ }
        $fills=$decisions=$reserved=$lots=$inventory=$shown=[];
        foreach ($state['orders'] as $o) {
            if (!Engine::open($o) || $o['side']!=='sell') { continue; }
            foreach ($o['allocations']??[] as $i=>$qty) { $reserved[$i]=D::add($reserved[$i]??'0',$qty); }
        }
        foreach ($state['lots'] as $index=>$lot) {
            $lots[$lot['id']]=$lot;
            if (D::cmp($lot['remaining'],'0')<=0) { continue; }
            foreach (array_keys($config['markets']) as $symbol) {
                $unit=\Trademinator\Client\M4\WalletEvents::cost($lot,$symbol);
                if ($unit===null) { continue; }
                $inventory[$symbol][]=['lot_id'=>$lot['id'],'unit_cost'=>$unit,
                    'quantity'=>$lot['remaining'],'available'=>D::max('0',D::sub($lot['remaining'],$reserved[$index]??'0'))];
            }
        }
        $recent=($args['_recent']??false)?$history->recent($args['symbol']):null;
        $orders=static function()use($history,$args,$recent):iterable {
            if ($recent!==null) {
                foreach ($recent as $id) { yield from $history->items('orders',null,$args['symbol'],$id); }
            } else { yield from $history->items('orders',null,($args['symbol']??'')?:null,($args['order']??'')?:null,true,$args['_range']??null); }
        };
        foreach ($orders() as $id=>$raw) {
            $selectedFills=iterator_to_array($history->items('fills',(string)$id));
            if (isset($args['_range'])) {
                [$from,$to]=$args['_range'];$inRange=$raw['created_at_ms']>=$from && $raw['created_at_ms']<$to;
                foreach ($selectedFills as $fill) { $inRange=$inRange || ($fill['time_ms']>=$from && $fill['time_ms']<$to); }
                if (!$inRange) { continue; }
            }
            $selectedDecisions=iterator_to_array($history->items('decisions',(string)$id));
            $selectedLots=$lots;
            foreach ($selectedFills as $index=>$fill) {
                $refs=['fill-'.($index+1)];
                foreach ($fill['allocations']??[] as $allocation) { if (isset($allocation['lot_id'])) { $refs[]=$allocation['lot_id']; } }
                foreach (array_unique($refs) as $ref) {
                    if (isset($selectedLots[$ref])) { continue; }
                    foreach ($history->items('lots',$ref) as $lot) { $selectedLots[$lot['id']]=$lot; }
                }
            }
            $symbol=$raw['symbol'];
            if ((!empty($args['symbol']) && $args['symbol']!==$symbol)
                || (($args['order']??'')!=='' && $args['order']!==(string)$id)) { continue; }
            $spec=$config['markets'][$symbol];
            $order=self::pick($raw,'id symbol side role price quantity remaining filled status reserve_currency evaluation_at_ms')
                +['account'=>$args['account'],'mode'=>'paper','simulation'=>$simulation,'exchange'=>$config['execution_exchange'],
                    'parent'=>$raw['parent']??null,'created_ms'=>$raw['created_at_ms'],'type'=>'limit','events'=>[],'fills'=>[],
                    'price_step'=>$spec['tick_size']??null]+self::pick($spec,'period_ms amount_step taker_fee fee_asset minimum_profit');
            if (!isset($shown[$symbol])) {
                $shown[$symbol]=true;
                if (count($inventory[$symbol]??[])>512) { $order['inventory_incomplete']=true; }
                else { $order['inventory']=array_reverse($inventory[$symbol]??[]); }
            }
            $events=&$order['events'];
            $events[]=['type'=>'submitted','time_ms'=>$raw['created_at_ms'],'origin'=>'client'];
            if ($raw['accept_at_ms']<=min($state['time_ms'],$raw['closed_at_ms']??PHP_INT_MAX)) {
                $events[]=['type'=>'open','time_ms'=>$raw['accept_at_ms'],'origin'=>'simulation'];
            }
            foreach ($selectedDecisions as $d) {
                $signal=$d['intelligence']['signal']??[];
                $order['decision']??=$owner ? Operations::decision($signal,$d)+self::pick($d['intelligence']??[],'trigger news_check_id')+self::pick($d,'action reason')+self::pick($spec,'period')
                    : self::pick($signal,'confidence action')+self::pick($d,'action time_ms');
                $events[]=['type'=>($d['reason']??null)==='retained'?'retained':'decision',
                    'time_ms'=>$d['time_ms'],'origin'=>'client']+self::pick($d,'action')+self::pick($signal,'confidence');
            }
            if (Engine::open($raw)) {
                if ($raw['side']==='sell' && count($raw['allocations']??[])<=512) {
                    $selected=[];
                    foreach ($raw['allocations']??[] as $key=>$quantity) {
                        if (D::cmp($quantity,'0')>0) {
                            $selected[]=['unit_cost'=>\Trademinator\Client\M4\WalletEvents::cost($state['lots'][$key],$symbol),'quantity'=>$quantity];
                        }
                    }
                    $order['reserved_lots']=$selected;
                }
                $order['reserved']=D::mul($raw['remaining'],$raw['reserve_unit']);
                $order['queue']=self::queue($raw,$state['books'][$symbol]??[],$state['candles'][$symbol]??[],true);
            }
            $estimate=$origin?$origin([$simulation,(string)$id]):null;
            if ($estimate!==null) { $order['queue']=($order['queue']??[])+self::pick($estimate,'original_eta original_ahead'); }
            foreach ($selectedFills as $index=>$f) {
                $fillId='fill-'.($index+1);
                $fill=['id'=>$fillId,'fees'=>[self::pick($f['fee'],'amount currency liquidity rate')]]+
                    self::pick($f,'quantity price time_ms');
                if (isset($f['conversion']['rate'],$config['reporting_currency'])) {
                    $fill['conversion']=self::pick($f['conversion'],'rate observed_at_ms');
                    $fill['reporting_currency']=$config['reporting_currency'];
                }
                if ($f['side']==='buy' && isset($selectedLots[$fillId])) {
                    $fill+=['lot_id'=>$fillId,'unit_cost'=>$selectedLots[$fillId]['unit_cost'],
                        'remaining_inventory'=>$selectedLots[$fillId]['remaining']];
                } elseif ($f['side']==='sell') {
                    $fill=self::sale($fill,$f['allocations'],$f['realized_profit']);
                    foreach ($fill['matches']??[] as $i=>$match) {
                        $fill['matches'][$i]['remaining']=$selectedLots[$match['lot_id']]['remaining']??null;
                    }
                }
                $order['fills'][]=$fill;
            }
            if (isset($raw['closed_at_ms'])) {
                $events[]=['type'=>$raw['status'],'time_ms'=>$raw['closed_at_ms'],'origin'=>'simulation'];
            }
            unset($events);
            yield self::finish($order);
        }
        } finally { $db->rollBack(); }
    }

    /** A provisional funding basis must never count as verified profit. */
    private static function verified(array $receipt, PDO $db, string $account, array &$verified,array $newer=[]):bool
    {
        foreach ($receipt['matches'] as $match) {
            $key=$match['lot_id'];
            if (str_starts_with($key,'order:')) { continue; }
            if (!isset($verified[$key])) {
                $source=explode(':',$key,3);
                $origin=null;
                if ($source[0]==='operation' && isset($source[1])) {
                    $q=$db->prepare('SELECT metadata_json FROM operations WHERE account_id=? AND id=?');
                    $q->execute([$account,$source[1]]);
                    $json=$q->fetchColumn();
                    if (is_string($json)) {
                        $corrected=\Trademinator\Client\M3\HistoricalCorrections::row($newer,'operations',['id'=>$source[1],'account_id'=>$account,'metadata_json'=>$json]);
                        $m=Numbers::decode($corrected['metadata_json'])['m3']??[];
                        if (isset($m['basis'])) { $origin=['basis'=>$m['basis'],'estimated'=>$m['basis']['estimated']??true]; }
                        foreach ($m['acquisition_lots']??[] as $lot) {
                            if (($lot['id']??null)===($source[2]??'')) { $origin=$lot['origin']??null;break; }
                        }
                    }
                } elseif ($source[0]==='baseline') {
                    $q=$db->prepare('SELECT baseline_lots_json FROM markets WHERE account_id=?');
                    $q->execute([$account]);
                    foreach ($q as $market) {
                        foreach (Numbers::decode($market['baseline_lots_json']) as $lot) {
                            if ('baseline:'.$lot['id']===$key) { $origin=$lot['origin']??null;break 2; }
                        }
                    }
                }
                while (isset($origin['acquisition'])) { $origin=$origin['acquisition']; }
                $verified[$key]=$origin!==null && (empty($origin['estimated']) || ($origin['basis']['source']??null)==='user');
            }
            if (!$verified[$key]) { return false; }
        }
        return true;
    }

    private static function live(PDO $db,?PDO $journal,array $args,string $exchange,?string $archive,array &$seen):iterable
    {
        $account=$args['account'];
        $params=[$account,$exchange];
        $sql='SELECT o.*,m.symbol,m.quote_currency,m.base_currency FROM orders o
            JOIN markets m ON m.id=o.market_id AND m.account_id=o.account_id
            JOIN exchange_accounts a ON a.id=o.account_id WHERE o.account_id=? AND a.exchange=?';
        if (!empty($args['symbol'])) { $sql.=' AND m.symbol=?';$params[]=$args['symbol']; }
        if (($args['order']??'')!=='') { $sql.=' AND o.exchange_order_id=?';$params[]=$args['order']; }
        $indexed=\Trademinator\Client\M1\HistoryIndex::ready($db);
        if (isset($args['_range'])) {
            [$from,$to]=$args['_range'];
            if ($indexed) {
                $sql.=' AND o.id IN (SELECT order_id FROM order_history_index WHERE account_id=? AND created_ms>=? AND created_ms<?
                    UNION SELECT order_id FROM order_history_fills WHERE account_id=? AND at_ms>=? AND at_ms<?)';
                array_push($params,$account,max(0,$from-1),$to+1,$account,$from,$to);
            } else {
                $sql.=" AND ((o.occurred_at>=? AND o.occurred_at<?) OR EXISTS(SELECT 1 FROM json_each(o.metadata_json,'$.m3.fills') f
                    WHERE CAST(json_extract(f.value,'$.timestamp') AS INTEGER)>=? AND CAST(json_extract(f.value,'$.timestamp') AS INTEGER)<?))";
                array_push($params,Numbers::iso(max(0,$from-1)),Numbers::iso($to+1),$from,$to);
            }
        }
        if (($args['_listing']??false) && ($args['_cursor']??null)!==null) {
            $sql.=' AND (o.occurred_at,o.id)<(?,?)';array_push($params,...$args['_cursor']);
        }
        if ($args['_listing']??false) {
            foreach (['search'=>'o.exchange_order_id','market'=>'m.symbol'] as $filter=>$column) {
                if (($args[$filter]??'')!=='') { $sql.=' AND instr(lower('.$column.'),lower(?))>0';$params[]=$args[$filter]; }
            }
            if (($args['side']??'')!=='') { $sql.=' AND o.side=?';$params[]=strtoupper($args['side']); }
        }
        $sort='o.occurred_at DESC,o.id DESC';
        if ($args['_recent']??false) {
            $sql.=" AND o.side='SELL'";
            if ($indexed) {
                $sql=str_replace('FROM orders o','FROM order_history_index h JOIN orders o ON o.id=h.order_id',$sql);
                $sql.=" AND h.account_id=? AND h.side='SELL'";$params[]=$account;
                if (!empty($args['symbol'])) {
                    $market=$db->prepare('SELECT id FROM markets WHERE account_id=? AND symbol=?');$market->execute([$account,$args['symbol']]);$marketId=$market->fetchColumn();$market->closeCursor();
                    if ($marketId===false) { return; }
                    $sql.=' AND h.market_id=?';$params[]=$marketId;
                }
                $sort='h.last_ms DESC,h.order_id DESC';
            } else {
                $sort="(SELECT MAX(CAST(json_extract(value,'$.timestamp') AS INTEGER)) FROM json_each(o.metadata_json,'$.m3.fills')) DESC,o.id DESC";
            }
        }
        $query=$db->prepare($sql.' ORDER BY '.$sort);$query->execute($params);
        $verified=[];
        $remaining=$archive===null?($args['_remaining']??null):null;
        $identity=$journal?ManagedArchive::reader($journal):null;
        while ($row=$query->fetch(PDO::FETCH_ASSOC)) {
            if($archive!==null){$row=\Trademinator\Client\M3\HistoricalCorrections::row($args['_newer']??[],'orders',$row);}
            $id=$row['exchange_order_id'];
            $symbol=$row['symbol'];
            $superseded=false;
            foreach ($args['_newer']??[] as $newer) {
                $exists=$newer->prepare('SELECT 1 FROM orders o JOIN markets m ON m.id=o.market_id WHERE o.account_id=? AND o.exchange_order_id=? AND m.symbol=? LIMIT 1');
                $exists->execute([$account,$id,$symbol]);
                if ($exists->fetchColumn()) { $superseded=true;break; }
            }
            if ($superseded) { continue; }
            if (($args['order']??'')!=='') { $seen[$symbol][$id]=true; }
            $managed=null;$cycles=[];$cycle=null;
            if ($journal) {
                $managed=$identity(['account_id'=>$account,'exchange'=>$exchange,'symbol'=>$symbol],$id);
                if ($args['_cycles']??true) {
                    $scope=['account_id'=>$account,'exchange'=>$exchange,'symbol'=>$symbol];
                    if ($args['_defer_cycles']??false) { $cycle=CycleArchive::summary($journal,$scope,$id); }
                    else { $cycles=CycleArchive::timeline($journal,$scope,$id); }
                }
            }
            $meta=Numbers::decode($row['metadata_json'])['m3']??[];
            $order=['id'=>$id,'mode'=>'live','simulation'=>null,'exchange'=>$exchange,'account'=>$account,'symbol'=>$symbol,
                'role'=>$managed['role']??'unidentified','parent'=>$managed['parent_id']??null,
                'type'=>strtolower($row['order_type']),'side'=>strtolower($row['side']),'status'=>$row['status'],
                'quantity'=>$row['quantity'],'filled'=>$row['filled_quantity'],'remaining'=>$row['remaining_quantity'],
                'price'=>$row['price'],'average_price'=>$row['average_price'],'archive'=>$archive,
                'created_ms'=>Numbers::ms($row['occurred_at']),'updated_ms'=>Numbers::ms($row['updated_at']),
                'events'=>$cycles,'fills'=>[]];
            if ($args['_listing']??false) {
                if (!self::listMatches($order,$args)) { continue; }
                if (isset($args['_range'])) {
                    [$from,$to]=$args['_range'];$inRange=$order['created_ms']>=$from && $order['created_ms']<$to;
                    foreach ($meta['fills']??[] as $fill) {
                        $time=$fill['timestamp']??0;$inRange=$inRange || ($time>=$from && $time<$to);
                    }
                    if (!$inRange) { continue; }
                }
                $order['_cursor']=[$row['occurred_at'],(string)$row['id']];
                unset($order['events'],$order['fills']);
                yield $order;continue;
            }
            if ($args['_positions']) {
                try { $order+=self::position($args['_positions'],$account,$symbol,$id,$args['_owner']); }
                catch (QueueArchiveException $error) { throw $error; }
                catch (\Throwable) { /* Position unavailable. */ }
            }
            if (isset($managed['expires_at_ms'])) { $order['evaluation_at_ms']=(int)$managed['expires_at_ms']; }
            foreach (\Trademinator\Client\M1\OrderObservations::all($db,$row) as $event) {
                $order['events'][]=['type'=>$event['status'],'origin'=>'exchange',
                    'time_ms'=>Numbers::ms($event['updated_at']),'quantity'=>$event['filled_quantity'],'price'=>$event['price']];
            }
            $lots=$row['side']==='BUY' ? array_column(Lots::acquisition($row,$row)??[],null,'source_key') : [];
            foreach ($meta['fills']??[] as $raw) {
                $fill=['id'=>$raw['id'],'quantity'=>$raw['amount'],'time_ms'=>$raw['timestamp'],'price'=>$raw['price'],'notional'=>$raw['cost'],'fees'=>[]];
                foreach ($raw['fees']??[] as $fee) {
                    $fill['fees'][]=['currency'=>$fee['currency'],'amount'=>$fee['cost']];
                }
                if ($row['side']==='BUY') {
                    $lotId='order:'.$row['id'].':'.$raw['id'];
                    $fill['lot_id']=$lotId;
                    if (isset($remaining)) { $fill['remaining_inventory']=$remaining[$lotId]??'0'; }
                    if (isset($lots[$lotId]['cost_amount'])) { $fill['unit_cost']=$lots[$lotId]['unit_cost']; }
                } else {
                    $receipt=$meta['profit_accounting']['sell:'.$row['id'].':'.$raw['id']]??null;
                    if($receipt!==null){$receipt=\Trademinator\Client\M3\ReceiptStore::read($db,$receipt);}
                    if (isset($receipt['realized_profit'],$receipt['total_basis'],$receipt['matches'])) {
                        if (self::verified($receipt,$db,$account,$verified,$args['_newer']??[])) {
                            $fill=self::sale($fill,$receipt['matches'],$receipt['realized_profit'],$receipt['total_basis']);
                            if (isset($remaining)) {
                                foreach ($fill['matches']??[] as $index=>$match) {
                                    $fill['matches'][$index]['remaining']=$remaining[$match['lot_id']]??null;
                                }
                            }
                        } else { $fill['basis_unverified']=true; }
                    }
                }
                $order['fills'][]=$fill;
            }
            $order=self::finish($order);
            if ($cycle!==null) { $order['updated_ms']=max($order['updated_ms'],$cycle['last_ms']);$order['_cycle_meta']=$cycle; }
            yield $order;
        }
    }
}

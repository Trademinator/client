<?php
declare(strict_types=1);
namespace Trademinator\Client\M6;

use Closure;
use PDO;
use RuntimeException;
use Throwable;
use Trademinator\Client\M1\{Backup,Control};

/** Instance-local operator grants. Pairing never creates an administrator session. */
final class Operators
{
    public const READS = ['overview','wallets','orders','charts','performance','reviews','activity'];
    public const PROTECTED = ['intelligence.refresh','reviews.recheck_access','reviews.confirm','operator.pause','operator.resume','orders.enter','orders.cancel'];
    private PDO $db;
    private Closure $clock;

    public function __construct(string $dir, ?Closure $clock=null)
    {
        $this->clock=$clock??static fn():int=>time();
        $path=$dir.'/operators.sqlite';
        if (is_link($dir)||is_link($path)||(file_exists($path)&&!is_file($path))) { throw new RuntimeException('operator_storage_unavailable'); }
        Backup::ensureDirectory($dir);
        if (PHP_OS_FAMILY==='Windows') { Control::hardenWindowsDirectory($dir); }
        elseif (!chmod($dir,0700)) { throw new RuntimeException('operator_storage_unavailable'); }
        $mask=umask(0077);
        try {
            $this->db=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
            $this->db->exec('PRAGMA busy_timeout=30; PRAGMA synchronous=FULL; PRAGMA secure_delete=ON; PRAGMA trusted_schema=OFF;
                CREATE TABLE IF NOT EXISTS operators(identity TEXT PRIMARY KEY,label TEXT NOT NULL,role TEXT NOT NULL,grants TEXT NOT NULL,scope TEXT NOT NULL,version INTEGER NOT NULL,revoked INTEGER NOT NULL,context TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS pairings(id TEXT PRIMARY KEY,digest TEXT UNIQUE,expires INTEGER NOT NULL,identity TEXT,state TEXT NOT NULL);
                CREATE TABLE IF NOT EXISTS attempts(identity TEXT PRIMARY KEY,started INTEGER NOT NULL,count INTEGER NOT NULL);
                CREATE TABLE IF NOT EXISTS audit(id INTEGER PRIMARY KEY AUTOINCREMENT,at INTEGER NOT NULL,actor TEXT NOT NULL,subject TEXT NOT NULL,event TEXT NOT NULL,outcome TEXT NOT NULL);');
        } finally { umask($mask); }
        if (PHP_OS_FAMILY!=='Windows'&&!chmod($path,0600)) { throw new RuntimeException('operator_storage_unavailable'); }
    }
    private function sql(string $sql,array $args=[]):\PDOStatement
    {
        $s=$this->db->prepare($sql);$s->execute($args);return $s;
    }
    private function transaction(Closure $fn):mixed
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try { $result=$fn();$this->db->exec('COMMIT');return $result; }
        catch (Throwable $e) { $this->db->exec('ROLLBACK');throw $e; }
    }
    public static function identity(mixed $id):string
    {
        if (!is_string($id)||!preg_match('/^[1-9][0-9]{0,19}$/D',$id)) { throw new RuntimeException('invalid_arguments'); }
        return $id;
    }
    public static function templates():array
    {
        return [
            'Administrator'=>[...self::READS,...self::PROTECTED],
            'Trader'=>['overview','wallets','orders','charts','reviews','activity',...self::PROTECTED],
            'Accountant'=>['overview','wallets','orders','performance','reviews','activity'],
            'Observer'=>['overview','charts','activity'],
        ];
    }
    public static function policy(array $input):array
    {
        if (array_diff(array_keys($input),['role','allow','deny','scope'])) { throw new RuntimeException('invalid_arguments'); }
        $role=$input['role']??'';$templates=self::templates();
        if (!isset($templates[$role])) { throw new RuntimeException('invalid_arguments'); }
        $all=[...self::READS,...self::PROTECTED];
        foreach (['allow','deny'] as $key) {
            $list=$input[$key]??[];
            if (!is_array($list)||!array_is_list($list)||count($list)>count($all)
                ||array_filter($list,static fn($v)=>!is_string($v))||array_diff($list,$all)) { throw new RuntimeException('invalid_arguments'); }
        }
        $scope=$input['scope']??null;
        if (!is_array($scope)||array_diff(array_keys($scope),['accounts','exchanges','modes','symbols'])) { throw new RuntimeException('invalid_arguments'); }
        foreach (['accounts','exchanges','modes','symbols'] as $key) {
            $list=$scope[$key]??[];
            if (!is_array($list)||!array_is_list($list)||count($list)>100||count($list)!==count(array_unique($list,SORT_REGULAR))) { throw new RuntimeException('invalid_arguments'); }
            foreach ($list as $value) {
                if (!is_string($value)||strlen($value)>128||($value==='*'&&count($list)!==1)) { throw new RuntimeException('invalid_arguments'); }
                $valid=$value==='*'||match($key) {
                    'accounts'=>preg_match('/^[a-zA-Z0-9_-]{1,128}$/D',$value),
                    'exchanges'=>preg_match('/^[a-z0-9_-]{1,64}$/D',$value),
                    'modes'=>in_array($value,['paper','live'],true),
                    'symbols'=>preg_match('/^[A-Z0-9]{1,16}\/[A-Z0-9]{1,16}$/D',$value),
                };
                if (!$valid) { throw new RuntimeException('invalid_arguments'); }
            }
            $scope[$key]=$list;
        }
        return ['role'=>$role,'grants'=>array_values(array_diff(array_unique([...$templates[$role],...($input['allow']??[])]),$input['deny']??[])),'scope'=>$scope];
    }
    public function record(string $actor,string $subject,string $event,string $outcome):void
    {
        // No raw commands, parameters, labels, errors, passwords, pairing codes or reports.
        $actor=preg_match('/^(?:admin|[1-9][0-9]{0,19})$/D',$actor)?$actor:'unknown';
        $subject=preg_match('/^[1-9][0-9]{0,19}$/D',$subject)?$subject:'';
        if (!in_array($event,['pairing_created','pairing_claimed','pairing_approved','permissions_changed','operator_revoked','report','context','request'],true)
            ||!in_array($outcome,['completed','denied','failed'],true)) { throw new RuntimeException('invalid_arguments'); }
        $this->sql('INSERT INTO audit(at,actor,subject,event,outcome) VALUES(?,?,?,?,?)',[($this->clock)(),$actor,$subject,$event,$outcome]);
        $this->db->exec('DELETE FROM audit WHERE id <= (SELECT coalesce(max(id),0)-5000 FROM audit)');
    }
    public function begin():array
    {
        return $this->transaction(function():array {
            $now=($this->clock)();
            $this->sql('DELETE FROM pairings WHERE expires<=?',[$now]);
            if ((int)$this->sql('SELECT count(*) FROM pairings')->fetchColumn()>=100) { throw new RuntimeException('rate_limited'); }
            $code=bin2hex(random_bytes(16));$id=bin2hex(random_bytes(16));$expires=$now+600;
            $this->sql('INSERT INTO pairings VALUES(?,?,?,NULL,?)',[$id,hash('sha256',$code),$expires,'waiting']);
            $this->record('admin','','pairing_created','completed');
            return ['id'=>$id,'code'=>$code,'expires'=>$expires];
        });
    }
    /** Called only by a future authenticated transport with its verified numeric identity. Never an unauthenticated RPC. */
    public function claim(#[\SensitiveParameter] string $code,string $identity):array
    {
        self::identity($identity);
        $now=($this->clock)();
        $allowed=$this->transaction(function()use($identity,$now):bool {
            $this->sql('DELETE FROM attempts WHERE started<?',[$now-60]);
            $this->sql('INSERT INTO attempts VALUES(?,?,1) ON CONFLICT(identity) DO UPDATE SET count=count+1',[$identity,$now]);
            return (int)$this->sql('SELECT count FROM attempts WHERE identity=?',[$identity])->fetchColumn()<=5;
        });
        if (!$allowed) { throw new RuntimeException('rate_limited'); }
        return $this->transaction(function()use($code,$identity,$now):array {
            $row=$this->sql('SELECT * FROM pairings WHERE digest=? AND state=? AND expires>?',[hash('sha256',$code),'waiting',$now])->fetch();
            if (!$row) { throw new RuntimeException('pairing_unavailable'); }
            $this->sql('UPDATE pairings SET identity=?,state=?,digest=NULL WHERE id=?',[$identity,'claimed',$row['id']]);
            $this->record($identity,$identity,'pairing_claimed','completed');
            return ['id'=>$row['id'],'identity'=>$identity,'state'=>'awaiting_local_approval'];
        });
    }
    private static function label(mixed $label):string
    {
        if (!is_string($label)||trim($label)===''||strlen($label)>128||preg_match('/[\p{Cc}\p{Cf}]/u',$label)!==0) { throw new RuntimeException('invalid_arguments'); }
        return trim($label);
    }
    public function approve(string $pairing,string $identity,string $label,array $policy):array
    {
        self::identity($identity);$label=self::label($label);$policy=self::policy($policy);
        return $this->transaction(function()use($pairing,$identity,$label,$policy):array {
            $row=$this->sql('SELECT * FROM pairings WHERE id=? AND state=? AND expires>?',[$pairing,'claimed',($this->clock)()])->fetch();
            if (!$row||$row['identity']!==$identity) { throw new RuntimeException('pairing_unavailable'); }
            $old=$this->sql('SELECT version,revoked FROM operators WHERE identity=?',[$identity])->fetch();
            if ($old&&!$old['revoked']) { throw new RuntimeException('operator_conflict'); }
            $version=($old['version']??0)+1;
            $this->sql('INSERT OR REPLACE INTO operators VALUES(?,?,?,?,?,?,0,?)',[$identity,$label,$policy['role'],json_encode($policy['grants'],JSON_THROW_ON_ERROR),json_encode($policy['scope'],JSON_THROW_ON_ERROR),$version,'{}']);
            $this->sql('DELETE FROM pairings WHERE id=?',[$pairing]);
            $this->record('admin',$identity,'pairing_approved','completed');
            return $this->get($identity);
        });
    }
    public function get(string $identity):array
    {
        self::identity($identity);
        $row=$this->sql('SELECT * FROM operators WHERE identity=?',[$identity])->fetch();
        if (!$row||$row['revoked']) { throw new RuntimeException('operator_denied'); }
        foreach (['grants','scope','context'] as $field) { $row[$field]=json_decode($row[$field],true,32,JSON_THROW_ON_ERROR); }
        $row['version']=(int)$row['version'];unset($row['revoked']);return $row;
    }
    public function update(string $identity,int $version,string $label,array $policy):array
    {
        self::identity($identity);$label=self::label($label);$policy=self::policy($policy);
        return $this->transaction(function()use($identity,$version,$label,$policy):array {
            $this->get($identity);
            $s=$this->sql('UPDATE operators SET label=?,role=?,grants=?,scope=?,version=version+1,context=? WHERE identity=? AND version=? AND revoked=0',
                [$label,$policy['role'],json_encode($policy['grants'],JSON_THROW_ON_ERROR),json_encode($policy['scope'],JSON_THROW_ON_ERROR),'{}',$identity,$version]);
            if ($s->rowCount()!==1) { throw new RuntimeException('operator_conflict'); }
            $this->record('admin',$identity,'permissions_changed','completed');return $this->get($identity);
        });
    }
    public function revoke(string $identity,int $version):array
    {
        self::identity($identity);
        return $this->transaction(function()use($identity,$version):array {
            $s=$this->sql("UPDATE operators SET revoked=1,version=version+1,context='{}' WHERE identity=? AND version=? AND revoked=0",[$identity,$version]);
            if ($s->rowCount()!==1) { throw new RuntimeException('operator_conflict'); }
            $this->record('admin',$identity,'operator_revoked','completed');return ['revoked'=>true];
        });
    }
    public function listing():array
    {
        $now=($this->clock)();$this->sql('DELETE FROM pairings WHERE expires<=?',[$now]);
        $rows=[];
        foreach ($this->sql('SELECT identity,revoked,label,version FROM operators ORDER BY identity') as $r) {
            $rows[]=$r['revoked']?['identity'=>$r['identity'],'label'=>$r['label'],'version'=>(int)$r['version'],'revoked'=>true]:$this->get($r['identity']);
        }
        return ['operators'=>$rows,'pairings'=>$this->sql('SELECT id,expires,identity,state FROM pairings ORDER BY expires')->fetchAll(),
            'templates'=>self::templates(),'read_capabilities'=>self::READS,'protected_capabilities'=>self::PROTECTED];
    }
    public function authorize(string $identity,string $capability,?int $version=null):array
    {
        try {
            $operator=$this->get($identity);
            if (($version!==null&&$version!==$operator['version'])||!in_array($capability,$operator['grants'],true)) { throw new RuntimeException('operator_denied'); }
            return $operator;
        } catch (Throwable $e) {
            $this->record($identity,$identity,'request','denied');
            throw new RuntimeException('operator_denied');
        }
    }
    public static function includes(array $values,string $value):bool { return in_array('*',$values,true)||in_array($value,$values,true); }
    public static function account(array $operator,array $account):bool
    {
        foreach (['accounts'=>'id','exchanges'=>'exchange','modes'=>'mode'] as $key=>$field) {
            if (!is_string($account[$field]??null)||!self::includes($operator['scope'][$key],$account[$field])) { return false; }
        }
        return true;
    }
    public function context(string $identity,int $version,?array $context=null):array
    {
        $operator=$this->get($identity);
        if ($operator['version']!==$version) { throw new RuntimeException('operator_conflict'); }
        if ($context===null) { return $operator['context']; }
        if (array_diff(array_keys($context),['account','mode','simulation','symbol','timeframe','format'])) { throw new RuntimeException('invalid_arguments'); }
        foreach ($context as $value) { if (!is_string($value)||strlen($value)>128||preg_match('/[\p{Cc}\p{Cf}]/u',$value)!==0) { throw new RuntimeException('invalid_arguments'); } }
        $s=$this->sql('UPDATE operators SET context=? WHERE identity=? AND version=? AND revoked=0',[json_encode($context,JSON_THROW_ON_ERROR),$identity,$version]);
        if ($s->rowCount()!==1) { throw new RuntimeException('operator_conflict'); }
        $this->record('admin',$identity,'context','completed');return $context;
    }
    public function history(?string $identity=null,bool $warnings=false):array
    {
        if ($identity!==null) { self::identity($identity); }
        $where=[];$args=[];
        if ($identity!==null) { $where[]='subject=?';$args[]=$identity; }
        if ($warnings) { $where[]="(outcome<>'completed' OR event='operator_revoked')"; }
        return $this->sql('SELECT id,at,actor,subject,event,outcome FROM audit'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY id DESC LIMIT 100',$args)->fetchAll();
    }
    public function activity():array
    {
        return array_map(static fn($r)=>['schema_version'=>1,'at'=>gmdate('Y-m-d\TH:i:s',$r['at']).'.000Z',
            'level'=>$r['outcome']==='completed'&&$r['event']!=='operator_revoked'?'info':'warning',
            'event'=>'operator_'.$r['event'],'message'=>'Operator access: '.$r['event'].' ('.$r['outcome'].').',
            'context'=>['actor'=>$r['actor'],'operator'=>$r['subject']],'run_id'=>'operator-audit'],array_reverse($this->history()));
    }
}

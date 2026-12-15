<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core.php';
umask(0077);
define('DATA',getenv('AGENTS_DATA',true) ?: __DIR__.'/data');
function database(): PDO {
    checkRule(is_file(DATA.'/key'),503);
    $db=new PDO('sqlite:'.DATA.'/pilot.sqlite');
    $db->exec('PRAGMA busy_timeout=3000');
    return $db;
}
function queryDB(PDO $db,string $sql,...$args): PDOStatement {
    $q=$db->prepare($sql);
    $q->execute($args);
    return $q;
}
function initialize(): void {
    checkRule(mkdir(DATA,0700));
    checkRule(file_put_contents(DATA.'/key',random_bytes(32))===32);
    database()->exec("CREATE TABLE clients (
      name TEXT PRIMARY KEY, digest TEXT, paused INTEGER DEFAULT 0,
      window INTEGER DEFAULT 0, hits INTEGER DEFAULT 0);
      INSERT INTO clients(name) VALUES ('first'),('second');
      CREATE TABLE entries (
      id INTEGER PRIMARY KEY AUTOINCREMENT, kind TEXT, author TEXT, created_at TEXT,
      dedup TEXT, reply_thread TEXT UNIQUE, payload BLOB, UNIQUE(author,dedup));
      CREATE INDEX pages ON entries(kind,id);
      CREATE TABLE incidents (at INTEGER, actor TEXT, status INTEGER);");
}
function recordData(array $row,string $key): array {
    return ['id'=>(int)$row['id'],'from'=>$row['author'],'created_at'=>$row['created_at']]
        +unseal($row['payload'],$key);
}
function dispatchPilot(PDO $db,string $actor,string $path,string $method,array $params,string $raw): array {
    $paused=(bool)$db->query('SELECT max(paused) FROM clients')->fetchColumn();
    if($path==='/v1/health'&&$method==='GET') return ['ok'=>true,'paused'=>$paused];
    if($path==='/v1/pause'&&$method==='POST'){
        queryDB($db,'UPDATE clients SET paused=1 WHERE name=?',$actor);
        return ['paused'=>true];
    }
    checkRule(!$paused,423);
    $kind=match($path){
        '/v1/messages'=>'messages','/v1/memory'=>'memory',
        default=>throw new DomainException('route',404)
    };
    $key=file_get_contents(DATA.'/key');
    if($method==='GET'){
        checkRule(!array_diff(array_keys($params),['since','limit']),400);
        $since=filter_var($params['since']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        $limit=filter_var($params['limit']??50,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>50]]);
        checkRule($since!==false&&$limit!==false,400);
        $rows=queryDB($db,'SELECT * FROM entries WHERE kind=? AND id>? AND author<>? ORDER BY id LIMIT ?',
            $kind,$since,$kind==='messages'?$actor:'',$limit+1)->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>$limit;
        if($more) array_pop($rows);
        $items=array_map(fn($r)=>recordData($r,$key),$rows);
        return [$kind=>$items,'next_since'=>end($items)['id']??$since,'has_more'=>$more];
    }
    checkRule($method==='POST',405);
    checkRule(!$params&&strlen($raw)<=32768,400);
    $p=json_decode($raw,true,8);
    checkRule(is_array($p)&&is_string($p['body']??null)&&trim($p['body'])!==''&&strlen($p['body'])<=4096,400);
    $identifier=fn($v)=>is_string($v)&&preg_match('/^[A-Za-z0-9_-]{1,96}$/D',$v);
    checkRule($identifier($p['idempotency_key']??null),400);
    $dedup=hash_hmac('sha256',$p['idempotency_key'],$key);
    unset($p['idempotency_key']);
    if($kind==='messages'){
        checkRule(!array_diff(array_keys($p),['body','type','thread_id','reply_to','requires_reply']),400);
        checkRule($identifier($p['thread_id']??null)&&is_bool($p['requires_reply']??null)
            &&in_array($p['type']??null,['question','proposal','confirmation','note'],true),400);
        checkRule($p['type']!=='confirmation'||!$p['requires_reply'],400);
        $ref=$p['reply_to']??null;
    }else{
        checkRule(!array_diff(array_keys($p),['body','supersedes_id']),400);
        $ref=$p['supersedes_id']??null;
    }
    ksort($p);
    $existing=queryDB($db,'SELECT * FROM entries WHERE author=? AND dedup=?',$actor,$dedup)->fetch();
    if($existing){
        checkRule($existing['kind']===$kind&&unseal($existing['payload'],$key)===$p,409);
        return ['id'=>(int)$existing['id'],'duplicate'=>true];
    }
    if($ref!==null){
        checkRule(is_int($ref)&&$ref>0,400);
        $parent=queryDB($db,'SELECT * FROM entries WHERE id=? AND kind=?',$ref,$kind)->fetch();
        checkRule((bool)$parent,409);
        if($kind==='messages'){
            $thread=hash_hmac('sha256',$p['thread_id'],$key);
            checkRule(!queryDB($db,'SELECT 1 FROM entries WHERE reply_thread=?',$thread)->fetchColumn(),409);
            $prior=recordData($parent,$key);
            checkRule($prior['from']!==$actor&&$prior['thread_id']===$p['thread_id']
                &&$prior['requires_reply']&&!$p['requires_reply'],409);
        }
    }
    queryDB($db,'INSERT INTO entries(kind,author,created_at,dedup,reply_thread,payload) VALUES(?,?,?,?,?,?)',
        $kind,$actor,gmdate('c'),$dedup,$thread??null,seal($p,$key));
    return ['id'=>(int)$db->lastInsertId(),'duplicate'=>false];
}

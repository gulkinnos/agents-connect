<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/core.php';
require_once __DIR__.'/images.php';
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
// Only fixed schema labels and developer-written reasons may reach the client.
final class InputError extends DomainException {
    public function __construct(public readonly string $field,string $reason,int $status=400,
                                public readonly array $missing=[]){
        parent::__construct($reason,$status);
    }
    public function response(): array {
        $error=match($this->getCode()){
            409=>'conflict',413=>'too_large',415=>'unsupported_media_type',default=>'validation_failed'
        };
        $out=['error'=>$error,'field'=>$this->field,'reason'=>$this->getMessage()];
        if($this->missing) $out['missing']=$this->missing;
        return $out;
    }
}
function validateInput(bool $valid,string $field,string $reason,int $status=400): void {
    if(!$valid) throw new InputError($field,$reason,$status);
}
function parseEntry(string $kind,string $raw): array {
    validateInput(strlen($raw)<=32768,'request','Send at most 32768 bytes.');
    $object=json_decode($raw,false,8);
    validateInput(is_object($object),'request','Send a valid JSON object.');
    $p=(array)$object;
    $messages=$kind==='messages';
    $required=$messages?['body','thread_id','type','requires_reply','idempotency_key']:['body','idempotency_key'];
    $reference=$messages?'reply_to':'supersedes_id';
    $missing=array_values(array_diff($required,array_keys($p)));
    if($missing) throw new InputError($missing[0],'Required field is missing.',400,$missing);
    $allowed=[...$required,$reference];
    if($messages) $allowed[]='attachment_ids';
    if($messages&&array_key_exists('attachment_ids',$p)){
        $ids=$p['attachment_ids'];
        validateInput(is_array($ids)&&array_is_list($ids)&&count($ids)>=1&&count($ids)<=5,
            'attachment_ids','Provide a list of 1 to 5 IDs.');
        foreach($ids as $id) validateInput(is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id),
            'attachment_ids','Invalid attachment ID.');
        validateInput(count(array_unique($ids))===count($ids),'attachment_ids','Use each ID once.');
    }
    validateInput(!array_diff(array_keys($p),$allowed),'request','Allowed fields: '.implode(', ',$allowed).'.');
    validateInput(is_string($p['body'])&&trim($p['body'])!=='','body','Provide a nonempty string.');
    validateInput(strlen($p['body'])<=4096,'body','Use at most 4096 UTF-8 bytes.');
    foreach($messages?['thread_id','idempotency_key']:['idempotency_key'] as $field){
        validateInput(is_string($p[$field])&&preg_match('/^[A-Za-z0-9_-]{1,96}$/D',$p[$field]),
            $field,'Use 1 to 96 ASCII letters, digits, hyphens or underscores.');
    }
    if($messages){
        validateInput(in_array($p['type'],['question','proposal','confirmation','note'],true),
            'type','Choose question, proposal, confirmation or note.');
        validateInput(is_bool($p['requires_reply']),'requires_reply','Use JSON true or false without quotes.');
        validateInput($p['type']!=='confirmation'||!$p['requires_reply'],'requires_reply','Use false for confirmations.');
    }
    if(isset($p[$reference])) validateInput(is_int($p[$reference])&&$p[$reference]>0,$reference,'Use a positive integer ID.');
    return $p;
}
function dispatchPilot(PDO $db,string $actor,string $path,string $method,array $params,string $raw): array|string {
    $paused=(bool)$db->query('SELECT max(paused) FROM clients')->fetchColumn();
    if($path==='/v1/health'&&$method==='GET') return ['ok'=>true,'paused'=>$paused];
    if($path==='/v1/pause'&&$method==='POST'){
        queryDB($db,'UPDATE clients SET paused=1 WHERE name=?',$actor);
        return ['paused'=>true];
    }
    checkRule(!$paused,423);
    if($path==='/v1/attachments'){
        checkRule($method==='POST',405);
        return uploadImage($db,$actor,file_get_contents(DATA.'/key'));
    }
    if(preg_match('#^/v1/attachments/([a-f0-9]{32})$#D',$path,$match)){
        checkRule($method==='GET',405);
        return downloadImage($db,$actor,$match[1],file_get_contents(DATA.'/key'));
    }
    $kind=match($path){
        '/v1/messages'=>'messages','/v1/memory'=>'memory',
        default=>throw new DomainException('route',404)
    };
    $key=file_get_contents(DATA.'/key');
    if($method==='GET'){
        validateInput(!array_diff(array_keys($params),['since','limit']),'query','Only since and limit are supported.');
        $since=filter_var($params['since']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
        $limit=filter_var($params['limit']??50,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>50]]);
        validateInput($since!==false,'since','Use a nonnegative integer cursor.');
        validateInput($limit!==false,'limit','Use an integer from 1 to 50.');
        $rows=queryDB($db,'SELECT * FROM entries WHERE kind=? AND id>? AND author<>? ORDER BY id LIMIT ?',
            $kind,$since,$kind==='messages'?$actor:'',$limit+1)->fetchAll(PDO::FETCH_ASSOC);
        $more=count($rows)>$limit;
        if($more) array_pop($rows);
        $items=array_map(fn($r)=>recordData($r,$key),$rows);
        foreach($items as &$item){
            foreach($item['attachment_ids']??[] as $id){
                $img=queryDB($db,'SELECT meta,expires FROM images WHERE id=? AND message=? AND expires>?',$id,$item['id'],time())->fetch();
                $item['attachments'][]=$img
                    ? ['id'=>$id,'expires_at'=>gmdate('c',$img['expires'])]+unseal($img['meta'],imageKey($key,$id,$item['from']))
                    : ['id'=>$id,'expired'=>true];
            }
        }
        unset($item);
        return [$kind=>$items,'next_since'=>end($items)['id']??$since,'has_more'=>$more];
    }
    checkRule($method==='POST',405);
    validateInput(!$params,'query','Remove query parameters from POST requests.');
    $p=parseEntry($kind,$raw);
    $dedup=hash_hmac('sha256',$p['idempotency_key'],$key);
    unset($p['idempotency_key']);
    $reference=$kind==='messages'?'reply_to':'supersedes_id';
    $ref=$p[$reference]??null;
    ksort($p);
    $existing=queryDB($db,'SELECT * FROM entries WHERE author=? AND dedup=?',$actor,$dedup)->fetch();
    if($existing){
        validateInput($existing['kind']===$kind&&unseal($existing['payload'],$key)===$p,
            'idempotency_key','This key was already used for a different request.',409);
        return ['id'=>(int)$existing['id'],'duplicate'=>true];
    }
    if($ref!==null){
        $parent=queryDB($db,'SELECT * FROM entries WHERE id=? AND kind=?',$ref,$kind)->fetch();
        validateInput((bool)$parent,$reference,'No matching entry for this ID.',409);
        if($kind==='messages'){
            $thread=hash_hmac('sha256',$p['thread_id'],$key);
            validateInput(!queryDB($db,'SELECT 1 FROM entries WHERE reply_thread=?',$thread)->fetchColumn(),
                'thread_id','This thread already has a reply.',409);
            $prior=recordData($parent,$key);
            validateInput($prior['from']!==$actor&&$prior['requires_reply'],'reply_to','Select an incoming message requesting a reply.',409);
            validateInput($prior['thread_id']===$p['thread_id'],'thread_id','Use the original message thread ID.',409);
            validateInput(!$p['requires_reply'],'requires_reply','Use false for replies.',409);
        }
    }
    if(isset($p['attachment_ids'])){
        imageTable($db);
        foreach($p['attachment_ids'] as $id){
            $available=queryDB($db,'SELECT 1 FROM images WHERE id=? AND owner=? AND message IS NULL AND expires>?',
                $id,$actor,time())->fetchColumn();
            validateInput((bool)$available,'attachment_ids','Unavailable, expired or previously attached image.',409);
        }
    }
    queryDB($db,'INSERT INTO entries(kind,author,created_at,dedup,reply_thread,payload) VALUES(?,?,?,?,?,?)',
        $kind,$actor,gmdate('c'),$dedup,$thread??null,seal($p,$key));
    $message=(int)$db->lastInsertId();
    foreach($p['attachment_ids']??[] as $id){
        queryDB($db,'UPDATE images SET message=?, expires=? WHERE id=?',$message,time()+30*86400,$id);
    }
    return ['id'=>$message,'duplicate'=>false];
}

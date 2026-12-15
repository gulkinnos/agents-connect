<?php
declare(strict_types=1);
require dirname(__DIR__).'/store.php';
header('Content-Type: application/json');
header('Cache-Control: no-store');
ini_set('display_errors','0');
try{
    $local=PHP_SAPI==='cli-server'&&($_SERVER['REMOTE_ADDR']??'')==='127.0.0.1'
        &&$_SERVER['HTTP_HOST']==='127.0.0.1:18791';
    $secure=PHP_SAPI==='fpm-fcgi'&&($_SERVER['HTTPS']??'')==='on'
        &&!empty($_SERVER['CONNECTOR_HOST'])&&$_SERVER['HTTP_HOST']===$_SERVER['CONNECTOR_HOST']
        &&DATA==='/var/lib/agents-connect/data';
    checkRule(($local||$secure)&&!isset($_SERVER['HTTP_ORIGIN']));
    $db=database();
    $db->exec('BEGIN IMMEDIATE');
    checkRule((bool)preg_match('/^Bearer ([a-f0-9]{64})$/D',$_SERVER['HTTP_AUTHORIZATION']??'',$match),401);
    foreach($db->query('SELECT * FROM clients') as $row){
        if($row['digest']!==null&&hash_equals($row['digest'],hash('sha256',$match[1]))) $client=$row;
    }
    checkRule(isset($client),401);
    $actor=$client['name'];
    $minute=intdiv(time(),60);
    $hits=$client['window']==$minute?$client['hits']+1:1;
    queryDB($db,'UPDATE clients SET window=?,hits=? WHERE name=?',$minute,$hits,$actor);
    checkRule($hits<=60,429);
    $method=$_SERVER['REQUEST_METHOD'];
    $path=explode('?',$_SERVER['REQUEST_URI'],2)[0];
    $upload=$path==='/v1/attachments';
    if($method==='POST'){
        $expected=$upload?'multipart/form-data':'application/json';
        validateInput(strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))===$expected,
            'Content-Type',"Use $expected.",415);
    }
    $out=dispatchPilot($db,$actor,$path,$method,$_GET,
        $upload?'':file_get_contents('php://input',false,null,0,32769));
    $db->exec('COMMIT');
    if(is_string($out)) exit($out);
    if(($out['duplicate']??null)===false) http_response_code(201);
    echo json_encode($out);
}catch(Throwable $e){
    $status=$e instanceof DomainException?$e->getCode():500;
    if(isset($db)&&$status<500){
        queryDB($db,'INSERT INTO incidents VALUES(?,?,?)',time(),$actor??'unknown',$status);
        $db->exec('DELETE FROM incidents WHERE rowid <= (SELECT max(rowid)-100 FROM incidents); COMMIT');
    }
    http_response_code($status);
    echo json_encode($e instanceof InputError?$e->response():['error'=>[401=>'invalid_key',404=>'not_found',409=>'conflict',423=>'paused',429=>'rate_limit'][$status]??'request_failed']);
}

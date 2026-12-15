<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli') exit;
require __DIR__.'/store.php';
[, $action,$name]=array_pad($argv,3,'');
if($action==='purge'){purgeImages(database());exit;}
if($action==='init'){
    if(file_exists(DATA)) exit("Already initialized. Existing keys unchanged.\n");
    initialize();
    exit("Pilot ready. Issue each key with rotate.\n");
}
if(!in_array($name,['first','second'],true)||!in_array($action,['rotate','revoke','pause','resume'],true)){
    fwrite(STDERR,"Use init or rotate|revoke|pause|resume first|second\n");
    exit(1);
}
$db=database();
if($action==='pause'||$action==='resume'){
    queryDB($db,'UPDATE clients SET paused=? WHERE name=?',(int)($action==='pause'),$name);
}else{
    $token=bin2hex(random_bytes(32));
    queryDB($db,'UPDATE clients SET digest=?,hits=0 WHERE name=?',$action==='rotate'?hash('sha256',$token):null,$name);
}
echo ($action==='rotate'?$token:'OK').PHP_EOL;

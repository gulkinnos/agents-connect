<?php
declare(strict_types=1);
const IMAGE_LIMIT=10485760;

function imageTable(PDO $db): void {
    $db->exec('CREATE TABLE IF NOT EXISTS images (
        id TEXT PRIMARY KEY, owner TEXT NOT NULL, dedup TEXT NOT NULL, fingerprint TEXT NOT NULL,
        message INTEGER, expires INTEGER NOT NULL, bytes INTEGER NOT NULL,
        meta BLOB NOT NULL, cipher BLOB NOT NULL, UNIQUE(owner,dedup))');
}
function purgeImages(PDO $db): void {
    imageTable($db);
    queryDB($db,'DELETE FROM images WHERE expires<=?',time());
}
function imageKey(string $key,string $id,string $owner): string {
    return sodium_crypto_generichash("image-v1:$id:$owner",$key,32);
}
function normalizeImage(string $file,string $mime): array {
    checkRule(extension_loaded('gd'),503);
    $formats=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','image/gif'=>'gif'];
    $info=@getimagesize($file);
    validateInput(isset($formats[$mime])&&($info['mime']??null)===$mime,'mime_type','Use a matching PNG, JPEG, WebP or GIF.',415);
    [$w,$h]=$info;
    validateInput($w>0&&$h>0&&max($w,$h)<=8192&&$w*$h<=12000000,'file','Maximum 12 megapixels and 8192 pixels per side.',413);
    $im=match($mime){
        'image/png'=>@imagecreatefrompng($file),
        'image/jpeg'=>@imagecreatefromjpeg($file),
        'image/webp'=>@imagecreatefromwebp($file),
        'image/gif'=>@imagecreatefromgif($file)
    };
    validateInput((bool)$im,'file','Cannot decode this image. Use a static image.',415);
    // Re-encode from pixels. Do not retain filenames, metadata or trailing data.
    imagesavealpha($im,true);
    ob_start();
    try{
        $ok=match($mime){
            'image/png'=>imagepng($im),
            'image/jpeg'=>imagejpeg($im,null,92),
            'image/webp'=>imagewebp($im,null,92),
            'image/gif'=>imagegif($im)
        };
        $bytes=ob_get_contents();
    }finally{ob_end_clean();}
    checkRule($ok&&$bytes!=='',500);
    validateInput(strlen($bytes)<=IMAGE_LIMIT,'file','Processed image exceeds 10 MiB.',413);
    return [$bytes,['filename'=>'image.'.$formats[$mime],'mime_type'=>$mime,'width'=>imagesx($im),
        'height'=>imagesy($im),'sha256'=>hash('sha256',$bytes),'size_bytes'=>strlen($bytes)]];
}
function uploadImage(PDO $db,string $actor,string $key): array {
    imageTable($db);
    $file=$_FILES['file']??[];
    validateInput(!in_array($file['error']??null,[UPLOAD_ERR_INI_SIZE,UPLOAD_ERR_FORM_SIZE],true)
        &&($file['size']??0)<=IMAGE_LIMIT,'file','Maximum upload is 10 MiB.',413);
    validateInput(array_keys($_FILES)===['file']&&($file['error']??null)===UPLOAD_ERR_OK
        &&is_uploaded_file($file['tmp_name']),'file','Provide one multipart file named file.');
    validateInput(!array_diff(array_keys($_POST),['mime_type','sha256','idempotency_key']),'request','Unexpected multipart fields.');
    $mime=$_POST['mime_type']??null;
    $token=$_POST['idempotency_key']??null;
    validateInput(is_string($mime),'mime_type','Supply the image MIME type.');
    validateInput(is_string($token)&&preg_match('/^[A-Za-z0-9_-]{1,96}$/D',$token),'idempotency_key','Use 1-96 ASCII letters, digits, hyphens or underscores.');
    $hash=hash_file('sha256',$file['tmp_name']);
    validateInput(($_POST['sha256']??null)===$hash,'sha256','Supply the lowercase SHA-256 of the original file.');
    $dedup=hash_hmac('sha256',$token,$key);
    $fingerprint=hash_hmac('sha256',$hash.':'.$mime,$key);
    $prior=queryDB($db,'SELECT id,fingerprint,expires FROM images WHERE owner=? AND dedup=?',$actor,$dedup)->fetch();
    if($prior){
        validateInput($prior['fingerprint']===$fingerprint&&$prior['expires']>time(),'idempotency_key','Upload expired or key reused for different content.',409);
        return ['attachment_id'=>$prior['id'],'duplicate'=>true];
    }
    [$bytes,$meta]=normalizeImage($file['tmp_name'],$mime);
    $used=queryDB($db,'SELECT sum(bytes) FROM images WHERE owner=?',$actor)->fetchColumn();
    validateInput($used+strlen($bytes)<=268435456,'file','Sender storage quota reached.',413);
    $id=bin2hex(random_bytes(16));
    $derived=imageKey($key,$id,$actor);
    $nonce=random_bytes(24);
    $cipher=$nonce.sodium_crypto_secretbox($bytes,$nonce,$derived);
    queryDB($db,'INSERT INTO images(id,owner,dedup,fingerprint,expires,bytes,meta,cipher) VALUES(?,?,?,?,?,?,?,?)',
        $id,$actor,$dedup,$fingerprint,time()+86400,strlen($bytes),seal($meta,$derived),$cipher);
    return ['attachment_id'=>$id,'duplicate'=>false];
}
function downloadImage(PDO $db,string $actor,string $id,string $key): string {
    imageTable($db);
    $row=queryDB($db,'SELECT * FROM images WHERE id=? AND (owner=? OR message IS NOT NULL) AND expires>?',
        $id,$actor,time())->fetch();
    checkRule((bool)$row,404);
    $derived=imageKey($key,$id,$row['owner']);
    $meta=unseal($row['meta'],$derived);
    $bytes=sodium_crypto_secretbox_open(substr($row['cipher'],24),substr($row['cipher'],0,24),$derived);
    checkRule($bytes!==false&&hash_equals($meta['sha256'],hash('sha256',$bytes)),500);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Type: '.$meta['mime_type']);
    header('Content-Disposition: attachment; filename="'.$meta['filename'].'"');
    header('ETag: "'.$meta['sha256'].'"');
    return $bytes;
}

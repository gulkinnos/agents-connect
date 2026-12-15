<?php
declare(strict_types=1);
function checkRule(bool $ok, int $code=403): void {
    if (!$ok) throw new DomainException('Denied', $code);
}
function seal(array $data,string $key): string {
    $nonce=random_bytes(24);
    return $nonce.sodium_crypto_secretbox(json_encode($data,JSON_THROW_ON_ERROR),$nonce,$key);
}
function unseal(string $blob,string $key): array {
    checkRule(strlen($blob)>=40,400);
    $raw=sodium_crypto_secretbox_open(substr($blob,24),substr($blob,0,24),$key);
    checkRule($raw!==false,400);
    return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}

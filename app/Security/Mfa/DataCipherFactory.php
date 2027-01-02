<?php
declare(strict_types=1);
namespace Exqpay\Security\Mfa;
use RuntimeException;
final class DataCipherFactory
{
    public static function fromEnvironment(string $name): SecretCipher
    {
        if(!preg_match('/^[A-Z][A-Z0-9_]{2,80}$/D',$name))throw new RuntimeException('Invalid encryption key setting.');
        $encoded=getenv($name);$key=is_string($encoded)?base64_decode($encoded,true):false;
        if($key===false||strlen($key)!==SODIUM_CRYPTO_SECRETBOX_KEYBYTES)throw new RuntimeException($name.' must be a base64-encoded 32-byte key.');
        return new SecretCipher($key);
    }
}

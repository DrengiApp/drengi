<?php
declare(strict_types=1);

use Firebase\JWT\JWT;

final class TelegramFixture
{
    private static function key(): OpenSSLAsymmetricKey
    {
        static $key;
        return $key ??= openssl_pkey_new(['private_key_type'=>OPENSSL_KEYTYPE_RSA,'private_key_bits'=>2048]);
    }

    public static function jwk(): array
    {
        $rsa = openssl_pkey_get_details(self::key())['rsa'];
        return ['kty'=>'RSA','kid'=>'test','alg'=>'RS256','key_ops'=>['verify'],
            'n'=>JWT::urlsafeB64Encode($rsa['n']),'e'=>JWT::urlsafeB64Encode($rsa['e'])];
    }

    public static function token(array $claims, string $alg='RS256', string $kid='test'): string
    {
        return JWT::encode($claims+['iss'=>'https://oauth.telegram.org','aud'=>'100','sub'=>'test-sub',
            'iat'=>time(),'exp'=>time()+3600],self::key(),$alg,$kid);
    }

    public static function transport(string $clientId, string $sub='100', string $name='Ира', ?int $id=9876543210, ?string $username=null): Closure
    {
        return static fn(string $url)=>[200,json_encode(match ($url) {
            'https://oauth.telegram.org/token'=>['id_token'=>self::token(['aud'=>$clientId,'sub'=>$sub,'name'=>$name,
                'id'=>$id,'preferred_username'=>$username])],
            'https://oauth.telegram.org/.well-known/jwks.json'=>['keys'=>[self::jwk()]],
        },JSON_THROW_ON_ERROR)];
    }
}

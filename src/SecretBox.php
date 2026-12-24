<?php
declare(strict_types=1);

namespace Drengi;

final readonly class SecretBox
{
    public function __construct(#[\SensitiveParameter] private string $key) {}

    public function read(string $box): array
    {
        $raw = base64_decode($box,true);
        $length = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $json = is_string($raw) && strlen($raw)>$length ?
            sodium_crypto_secretbox_open(substr($raw,$length),substr($raw,0,$length),$this->key) : false;
        Problem::check(is_string($json),'Не удалось прочитать настройки подключения. Проверь ключ установки.',503);
        return json_decode($json,true,16,JSON_THROW_ON_ERROR);
    }

    public function seal(#[\SensitiveParameter] array $config): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return base64_encode($nonce.sodium_crypto_secretbox(json_encode($config,JSON_THROW_ON_ERROR),$nonce,$this->key));
    }
}

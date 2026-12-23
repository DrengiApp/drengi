<?php
declare(strict_types=1);

namespace Drengi;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Doctrine\DBAL\Connection;
use OTPHP\TOTP;

final class TwoFactor
{
    private static function key(string $id, string $purpose='totp'): string
    {
        $key = @file_get_contents('/run/secrets/login');
        Problem::check(is_string($key) && strlen($key)===64,'Проверь ключ установки Дреньги.',503);
        return hash_hkdf('sha256',$key,SODIUM_CRYPTO_SECRETBOX_KEYBYTES,'drengi:'.$purpose.':'.$id);
    }

    public static function setup(Connection $db, string $digest, array $user): array
    {
        $otp = TOTP::generate(secretSize:20);
        $otp->setIssuer('Drengi');
        $host = parse_url(getenv('DRENGI_ORIGIN') ?: '',PHP_URL_HOST);
        $otp->setLabel($user['login'].($host ? '@'.$host : ''));
        $writer = new Writer(new ImageRenderer(new RendererStyle(320),new SvgImageBackEnd()));
        $qr = $writer->writeString($otp->getProvisioningUri());
        $secret = $otp->getSecret();
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = base64_encode($nonce.sodium_crypto_secretbox($secret,$nonce,self::key($user['id'])));
        $db->executeStatement("UPDATE sessions SET otp_draft=?,otp_until=clock_timestamp()+interval '10 minutes'
            WHERE digest=?",[$box,$digest]);
        return ['qr'=>'data:image/svg+xml;base64,'.base64_encode($qr),'secret'=>$secret];
    }

    // The caller holds the account row lock until the accepted step is saved.
    public static function step(string $id, string $box, mixed $code, ?int $last): int
    {
        Problem::check(is_string($code) && preg_match('/^[0-9]{6}$/D',$code)===1,'Введи шесть цифр из приложения.');
        $data = base64_decode($box,true);
        $nonce = substr($data,0,SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $secret = sodium_crypto_secretbox_open(substr($data,strlen($nonce)),$nonce,self::key($id));
        Problem::check(is_string($secret),'Не удалось прочитать ключ одноразовых кодов. Обратись к администратору установки.',503);
        $otp = TOTP::createFromSecret($secret);
        $now = intdiv(time(),$otp->getPeriod());
        foreach ([$now,$now-1,$now+1] as $step) {
            if (!$otp->verify($code,$step*$otp->getPeriod())) continue;
            Problem::check($last===null || $step>$last,'Этот код уже использован. Дождись следующего.');
            return $step;
        }
        throw new Problem('Код не подошёл. Проверь время на устройстве и введи новый код.');
    }

    public static function issueRecovery(Connection $db, string $id): array
    {
        // 24 symbols from a 32-character alphabet give 120 random bits. Omit 0, O, 1 and I.
        $alphabet = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $key = self::key($id,'recovery');
        $codes = [];
        while (count($codes)<10) {
            $raw = '';
            for ($i=0;$i<24;$i++) $raw .= $alphabet[random_int(0,31)];
            $codes[hash_hmac('sha256',$raw,$key)] = implode('-',str_split($raw,6));
        }
        $db->executeStatement('UPDATE app_users SET otp_recovery=? WHERE id=?',
            ['{'.implode(',',array_keys($codes)).'}',$id]);
        return array_values($codes);
    }

    public static function useRecovery(Connection $db, string $id, string $code): void
    {
        $raw = strtoupper(preg_replace('/[\s-]+/u','',$code));
        $digest = hash_hmac('sha256',$raw,self::key($id,'recovery'));
        Problem::check(strlen($raw)===24 && $db->executeStatement('UPDATE app_users
            SET otp_recovery=array_remove(otp_recovery,?) WHERE id=? AND ?=ANY(otp_recovery)',[$digest,$id,$digest])===1,
            'Резервный код не подходит или уже использован.');
    }

    public static function reset(Connection $db, string $id): void
    {
        $db->executeStatement("UPDATE app_users SET otp_secret=NULL,otp_step=NULL,otp_recovery='{}' WHERE id=?",[$id]);
        $db->executeStatement('DELETE FROM sessions WHERE user_id=?',[$id]);
    }
}

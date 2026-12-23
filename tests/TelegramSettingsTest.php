<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,Database,Problem,TelegramSettings};
use PHPUnit\Framework\TestCase;

final class TelegramSettingsTest extends TestCase
{
    private Connection $db;
    private TelegramSettings $settings;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture',
            otp_secret='fixture',otp_step=1 WHERE launcher");
        $this->db->executeStatement("INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT 'verified',id,now()+interval '1 day',now()+interval '10 minutes','app' FROM app_users WHERE launcher");
        new Accounts($this->db,'verified');
        $this->settings = new TelegramSettings($this->db,sodium_crypto_secretbox_keygen(),static function (string $token) {
            $id = (int)explode(':',$token)[0];
            return ['id'=>$id,'is_bot'=>true,'username'=>'Test'.$id.'Bot','first_name'=>'Demo','extra'=>$token];
        });
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function refused(string $action, array $data, int $status): void
    {
        try {
            $this->settings->handle($action,$data);
            self::fail('Запрос прошёл неожиданно.');
        } catch (Problem $e) {
            self::assertSame($status,$e->getCode());
        }
    }

    public function testCheckReplaceAndRemoveWithoutRevealingSecrets(): void
    {
        $s = $this->settings;
        $initial = $s->handle('telegramSettings',[]);
        self::assertNull($initial['bot']);
        $token = '100:'.bin2hex(random_bytes(18));
        $secret = bin2hex(random_bytes(24));
        $data = ['version'=>$initial['version'],'token'=>$token,'login'=>true,'chat'=>true,'botId'=>'100'];
        $this->refused('telegramCheck',['token'=>'invalid/token']+$data,422);
        $check = $s->handle('telegramCheck',$data);
        self::assertSame(['id'=>'100','username'=>'Test100Bot','name'=>'Demo'],$check['bot']);
        self::assertNull($this->db->fetchOne('SELECT box FROM installation_telegram'));
        $this->refused('telegramSave',$data,422);
        $saved = $s->handle('telegramSave',$data+['clientSecret'=>$secret]);
        self::assertSame($saved,$s->handle('telegramSettings',[]));
        $box = $this->db->fetchOne('SELECT box FROM installation_telegram');
        foreach ([$secret,$token] as $private) self::assertStringNotContainsString($private,$box.json_encode($saved));
        $this->refused('telegramRemove',$data,409);
        $version = $saved['version'];
        self::assertSame($check,$s->handle('telegramCheck',compact('version')));
        $this->refused('telegramSave',['botId'=>'101','version'=>$version]+$data,409);
        $this->refused('telegramSave',['botId'=>'101','token'=>'101:'.bin2hex(random_bytes(18)),'version'=>$version]+$data,422);
        $next = $s->handle('telegramSave',['version'=>$version,'botId'=>'100','login'=>true,'chat'=>false]);
        self::assertTrue($next['login']);
        self::assertFalse($next['chat']);
        $this->refused('telegramSave',compact('version')+$data,409);
        $chatOnly = $s->handle('telegramSave',['version'=>$next['version'],'botId'=>'100','login'=>false,'chat'=>true]);
        self::assertFalse($chatOnly['login']);
        $this->refused('telegramSave',['version'=>$chatOnly['version']]+$data,422);
        self::assertNull($s->handle('telegramRemove',$chatOnly)['bot']);
        self::assertNull($this->db->fetchOne('SELECT box FROM installation_telegram'));
    }

    public function testLossOfSessionDuringTokenCheckPreventsWrite(): void
    {
        $version = $this->settings->handle('telegramSettings',[])['version'];
        $s = new TelegramSettings($this->db,sodium_crypto_secretbox_keygen(),function () {
            $this->db->executeStatement("DELETE FROM sessions WHERE digest='verified'");
            return ['id'=>100,'is_bot'=>true,'username'=>'DemoBot','first_name'=>'Demo'];
        });
        try {
            $s->handle('telegramSave',['version'=>$version,'token'=>'100:'.bin2hex(random_bytes(18)),
                'botId'=>'100','chat'=>true,'login'=>false]);
            self::fail('Настройки изменились после выхода из аккаунта.');
        } catch (Problem $e) {
            self::assertSame(409,$e->getCode());
        }
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM installation_telegram'));
        $this->refused('telegramSettings',[],403);
    }
}

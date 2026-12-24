<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,AiClient,AiSettings,Budgets,Database,Problem,TelegramAccess,TelegramSettings};
use PHPUnit\Framework\TestCase;

final class AiSettingsTest extends TestCase
{
    private Connection $db;
    private AiSettings $settings;
    private Accounts $owner;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture',
            otp_secret='fixture',otp_step=1 WHERE launcher");
        $this->db->executeStatement("INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT 'verified',id,now()+interval '1 day',now()+interval '10 minutes','app' FROM app_users WHERE launcher");
        $this->owner = new Accounts($this->db,'verified');
        $this->settings = new AiSettings($this->db,sodium_crypto_secretbox_keygen());
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    public function testConnectionOwnershipAndIndependentUsage(): void
    {
        $s = $this->settings;
        $first = $s->manage(true,false);
        self::assertFalse($first['own'] || $first['telegram'] || $first['receipts']);
        $token = bin2hex(random_bytes(32));
        $global = $s->manage(true,true,['token'=>$token,'own'=>true,'telegram'=>true]+$first);
        self::assertStringNotContainsString($token,json_encode($global).$this->db->fetchOne('SELECT box FROM ai_connections'));
        foreach ([[['version'=>null],409],[['base'=>'https://ai.example.com/v1'],422],[['token'=>"bad\nkey"],422]] as [$p,$code]) {
            try {
                $s->manage(true,true,$p+$global);
                self::fail('Запрос прошёл неожиданно.');
            } catch (Problem $e) {
                self::assertSame($code,$e->getCode());
            }
        }
        Database::inBook($this->db,'personal',function ($db) use ($s) {
            $usage = static fn()=>$db->fetchAssociative('SELECT base,telegram,receipts FROM effective_ai');
            $budget = $s->manage(false,false);
            self::assertSame($budget['shared'],$usage());
            $limited = $s->manage(false,true,['telegram'=>false,'receipts'=>true]+$budget);
            self::assertFalse($usage()['telegram'] || $usage()['receipts']);
            $url = 'https://ai.example.com/v1';
            $local = $s->manage(false,true,['token'=>bin2hex(random_bytes(20)),'base'=>$url,'own'=>true]+$limited);
            self::assertSame(['base'=>$url,'telegram'=>false,'receipts'=>true],$usage());
            $s->manage(false,true,['own'=>false,'telegram'=>true]+$local);
            self::assertSame($budget['shared'],$usage());
            self::assertNull($db->fetchOne('SELECT box FROM ai_connections WHERE book IS NOT NULL'));
        },true,'me');
        self::assertFalse($s->manage(true,true,['own'=>false]+$global)['own']);
        $this->db->executeStatement("DELETE FROM sessions WHERE digest='verified'");
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM ai_connections'));
    }

    public function testOnlyConsentingParticipantCanUseSelectedProvider(): void
    {
        $db = $this->db;
        $s = $this->settings;
        $token = bin2hex(random_bytes(20));
        $global = $s->manage(true,true,['own'=>true,'telegram'=>true,'token'=>$token]+$s->manage(true,false));
        $bot = new TelegramSettings($db,sodium_crypto_secretbox_keygen(),static fn()=>
            ['id'=>100,'is_bot'=>true,'username'=>'TestBot','first_name'=>'Demo']);
        $bot->handle('telegramSave',['version'=>$bot->handle('telegramSettings',[])['version'],
            'token'=>'100:'.bin2hex(random_bytes(24)),'botId'=>'100','chat'=>true,'login'=>true,'clientSecret'=>bin2hex(random_bytes(24))]);
        $identity = $this->owner->current([])['id'];
        $db->executeStatement('INSERT INTO telegram_links(user_id,bot_id,chat_id) VALUES (?,100,1234)',[$identity]);
        Database::inBook($db,'personal',function ($db) use ($s,$token,$global,$identity) {
            $viewer = (new Budgets($db))->viewer([]);
            $access = new TelegramAccess($db);
            $preferences = ['identity'=>$identity,'version'=>$access->settings($this->owner,$viewer,[],false)['version'],'enabled'=>true];
            $basic = $access->settings($this->owner,$viewer,$preferences,true);
            self::assertFalse($basic['ai']);
            $db->fetchOne("SELECT set_config('drengi.bot','100',true),set_config('drengi.chat','1234',true)");
            self::assertNull($s->telegram());
            $access->settings($this->owner,$viewer,['provider'=>$basic['provider'],'version'=>$basic['version']]+$preferences,true);
            [$client] = $s->telegram(static function ($url,$key) use ($token) {
                self::assertSame(AiClient::DEFAULTS['base'].'/audio/transcriptions',$url);
                self::assertTrue(hash_equals($token,$key));
                return ['text'=>'Пример'];
            });
            self::assertSame('Пример',$client->transcribe('OggS'));
            $db->fetchOne("SELECT set_config('drengi.chat','9876',true)");
            self::assertNull($s->telegram());
            $db->fetchOne("SELECT set_config('drengi.chat','1234',true)");
            $s->manage(true,true,['token'=>bin2hex(random_bytes(20)),'base'=>'https://ai.example.com/v1']+$global);
            self::assertNull($s->telegram());
            self::assertFalse($access->settings($this->owner,$viewer,[],false)['ai']);
        },true,'me');
    }
}

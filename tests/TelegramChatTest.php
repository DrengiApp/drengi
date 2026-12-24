<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,Budgets,Database,TelegramAccess,TelegramChat,TelegramSettings};
use PHPUnit\Framework\TestCase;

final class TelegramChatTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    public function testOnlyPrivateSenderAndNoForwardedConfirmation(): void
    {
        $message = ['chat'=>['id'=>53,'type'=>'private'],'from'=>['id'=>53,'is_bot'=>false],
            'text'=>'да','message_id'=>7,'date'=>time()];
        foreach ([['chat'=>['id'=>53,'type'=>'group']],['from'=>['id'=>54,'is_bot'=>false]],
            ['business_connection_id'=>'external'],['from'=>['id'=>53,'is_bot'=>true]]] as $change) {
            self::assertNull(TelegramChat::incoming(100,['message'=>$change+$message]));
        }
        self::assertNull(TelegramChat::incoming(100,['edited_message'=>$message]));
        self::assertArrayNotHasKey('text',TelegramChat::incoming(100,['message'=>['forward_origin'=>[]]+$message]));
        self::assertSame('да',TelegramChat::incoming(100,['message'=>$message])['text']);
    }

    public function testContactBeforeLoginAndIsolatedChatState(): void
    {
        $db = $this->db;
        $chat = new TelegramChat($db,100,123);
        $chat->scope();
        $chat->contact(['id'=>7,'text'=>'Первый контакт']);
        self::assertNull($chat->actor());
        self::assertSame([], $chat->books());
        self::assertSame(7,$db->fetchOne('SELECT last_message FROM telegram_contacts'));
        $db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture',telegram_sub='demo',
            otp_secret='fixture',otp_step=1 WHERE launcher");
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT 'verified',id,now()+interval '1 day',now()+interval '10 minutes','app' FROM app_users WHERE launcher");
        $owner = new Accounts($db,'verified');
        $settings = new TelegramSettings($db,sodium_crypto_secretbox_keygen(),static fn()=>
            ['id'=>100,'is_bot'=>true,'username'=>'TestBot','first_name'=>'Demo']);
        $settings->handle('telegramSave',['version'=>$settings->handle('telegramSettings',[])['version'],
            'token'=>'100:'.bin2hex(random_bytes(24)),'botId'=>'100','chat'=>true,'login'=>true,'clientSecret'=>bin2hex(random_bytes(24))]);
        $identity = $owner->current([])['id'];
        $db->executeStatement('INSERT INTO telegram_links(user_id,bot_id,chat_id) VALUES (?,100,123)',[$identity]);
        (new TelegramChat($db,100,999))->scope();
        new Accounts($db,'verified');
        $access = Database::inBook($db,'personal',function () use ($db,$owner,$identity) {
            $access = new TelegramAccess($db);
            $viewer = (new Budgets($db))->viewer([]);
            $version = $access->settings($owner,$viewer,[],false)['version'];
            return $access->settings($owner,$viewer,compact('identity','version')+['enabled'=>true],true);
        },true);
        self::assertSame('started',$access['contact']);
        $chat->scope();
        self::assertSame($identity,$chat->actor()['user_id']);
        $id = array_key_first($chat->books());
        self::assertSame('personal',$chat->books()[$id]['book']);
        $chat->setMain($id);
        self::assertTrue($chat->books()[$id]['favorite']);
        $chat->remember(['message'=>8]);
        $chat->posted(8,$id,['op'=>'d1','version'=>2]);
        foreach ([[100,456],[101,123]] as [$bot,$sender]) {
            $other = new TelegramChat($db,$bot,$sender);
            $other->scope();
            self::assertNull($other->actor());
            self::assertSame([],$other->books());
            self::assertSame([],$other->dialog());
            self::assertNull($other->receipt(8));
            self::assertFalse($db->fetchOne('SELECT last_message FROM telegram_contacts'));
        }
        $chat->scope();
        self::assertSame(['message'=>8],$chat->dialog());
        $chat->exclude($id,true);
        self::assertFalse($chat->books()[$id]['favorite']);
        self::assertTrue($chat->books()[$id]['excluded']);
        $chat->contact(['blocked'=>true]);
        self::assertSame([],$chat->dialog());
        self::assertSame(7,$db->fetchOne('SELECT last_message FROM telegram_contacts WHERE blocked'));
        self::assertSame('d1',$chat->receipt(8)['op']);
    }
}

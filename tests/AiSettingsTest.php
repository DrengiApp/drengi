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
        self::assertFalse($first['own'] || $first['telegram'] || $first['receipts'] || $first['receiptItems']);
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
            $usage = static fn()=>$db->fetchAssociative('SELECT base,telegram,receipts,"receiptItems" FROM effective_ai');
            $budget = $s->manage(false,false);
            self::assertSame($budget['shared'],$usage());
            $limited = $s->manage(false,true,['telegram'=>false,'receipts'=>true]+$budget);
            self::assertFalse($usage()['telegram'] || $usage()['receipts']);
            $url = 'https://ai.example.com/v1';
            $local = $s->manage(false,true,['token'=>bin2hex(random_bytes(20)),'base'=>$url,'own'=>true]+$limited);
            self::assertSame(['base'=>$url,'telegram'=>false,'receipts'=>true,'receiptItems'=>true],$usage());
            $s->manage(false,true,['own'=>false,'telegram'=>true]+$local);
            self::assertSame($budget['shared'],$usage());
            self::assertNull($db->fetchOne('SELECT box FROM ai_connections WHERE book IS NOT NULL'));
        },true,'me');
        self::assertFalse($s->manage(true,true,['own'=>false]+$global)['own']);
        $this->db->executeStatement("DELETE FROM sessions WHERE digest='verified'");
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM ai_connections'));
    }

    public function testReceiptPermissionsAreIndependentAndCheckedAtExecution(): void
    {
        $db = $this->db;
        $settings = $this->settings;
        $settings->manage(true,true,['own'=>true,'receipts'=>true,'receiptItems'=>true,
            'token'=>bin2hex(random_bytes(16))]+$settings->manage(true,false));
        Database::inBook($db,'personal',function () use ($db,$settings) {
            $db->executeStatement("INSERT INTO receipt_rules(id,shop,name,unit,template,ref)
                VALUES(repeat('c',64),'demo','Milk premium','l','Молоко','hobby')");
            $inbox = new Drengi\Receipts($db,'UTC','me','Demo');
            $local = $settings->manage(false,false);
            foreach ([[false,false],[true,false],[false,true],[true,true]] as $i=>[$images,$details]) {
                $calls = [];
                $send = static function ($url,$key,$input) use (&$calls,$i) {
                    $name = $calls[] = $input['response_format']['json_schema']['name'];
                    $content = $input['messages'][1]['content'];
                    if ($name==='receipt_document') {
                        self::assertStringStartsWith('data:image/jpeg;base64,',$content[1]['image_url']['url']);
                        self::assertStringNotContainsString('category',$content[0]['text']);
                        $answer = ['seller'=>'Shop','when'=>'2026-03-0'.($i+1).' 11:00:00','currency'=>'EUR','total'=>'',
                            'discount'=>'','payments'=>[],'unpaid'=>false,
                            'items'=>[['name'=>'Milk','amount'=>count($calls)>1?'4':'3','page'=>1],['name'=>'Bread','amount'=>'2','page'=>1]]];
                    } else {
                        self::assertSame('receipt_suggestions',$name);
                        $sent = json_decode($content,true);
                        self::assertArrayNotHasKey('examples',$sent);
                        self::assertSame('Увлечения',$sent['items'][0]['examples'][0]['category']);
                        if (isset($sent['items'][1])) self::assertArrayNotHasKey('examples',$sent['items'][1]);
                        self::assertStringNotContainsString('image_url',$content);
                        self::assertStringNotContainsString('account',$content);
                        self::assertContains('Увлечения',$sent['categories']);
                        self::assertArrayNotHasKey('quantity',$sent['items'][0]);
                        $answer = ['suggestions'=>[['row'=>0,'category'=>'Увлечения',
                            'title'=>'Молоко','amount'=>'500'],['row'=>500,'category'=>'Увлечения','title'=>'Ignore']]];
                    }
                    return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($answer)]]]];
                };
                $read = static fn($qr)=>['issuerTaxNumber'=>'00000000','iic'=>$qr['query']['iic'],'totalPrice'=>5,
                    'items'=>[['name'=>'Milk','priceAfterVat'=>5]]];
                $payload = ['request'=>$db->fetchOne('SELECT gen_random_uuid()'),'account'=>'bank'];
                if (!$images && $details) $payload['source'] = 'https://mapr.tax.gov.me/ic/#/verify?tin=00000000'
                    .'&iic=aaaa0000111122223333444455556666&crtd=2026-03-03T11:00:00Z&prc=5';
                $photo = (new BaconQrCode\Writer(new BaconQrCode\Renderer\GDLibRenderer(240)))->writeString('Unknown '.$i);
                $id = $inbox->add($payload,[$photo])['receipt']['id'];
                $local = $settings->manage(false,true,['receipts'=>$images,'receiptItems'=>$details]+$local);
                self::assertNull($settings->receipt($id));
                $worker = new Drengi\ReceiptWorker($db,$read,$settings,$send);
                self::assertTrue($worker->process());
                $row = $inbox->show($id)['receipt'];
                self::assertSame(array_merge($images ? ['receipt_document'] : [],$details ? ['receipt_suggestions'] : []),
                    $calls,$row['issue']);
                if (!$images && !$details) {
                    self::assertNull($row['op']);
                    continue;
                }
                self::assertNotNull($row['op'],$row['issue']);
                self::assertFalse($row['completed']);
                self::assertSame('5',$row['data']['total']);
                self::assertSame($details,$row['data']['items'][0]['ai']??false);
                self::assertSame($images ? '3' : '5',$row['data']['items'][0]['amount']);
                if ($details) self::assertSame('hobby',$row['data']['items'][0]['ref']);
                if ($images) self::assertCount(1,$row['files']);
                if ($images && !$details) {
                    $inbox->change(['id'=>$id,'version'=>$row['revision'],'action'=>'retry']);
                    self::assertTrue($worker->process());
                    $retry = $inbox->show($id);
                    self::assertSame(['receipt_document','receipt_document'],$calls);
                    self::assertSame('6',$retry['receipt']['data']['total']);
                    self::assertSame($row['op'],$retry['receipt']['op']);
                    self::assertSame('-500',$retry['original']['minor']);
                    self::assertStringContainsString('не совпадает',$retry['receipt']['issue']);
                }
            }
        },true,'me');
    }

    public function testReceiptExamplesMatchTheProductRatherThanItsPackSizeOrAnotherRow(): void
    {
        Database::inBook($this->db,'personal',function (Connection $db) {
            $db->executeStatement("INSERT INTO receipt_rules(id,shop,name,unit,template,ref) VALUES
                (repeat('a',64),'demo','Glue 500G','шт','Клей','home'),
                (repeat('b',64),'demo','Onion 200 g','шт','Лук','food'),
                (repeat('c',64),'demo','STEAM iron','шт','Утюг','home'),
                (repeat('d',64),'demo','ЧАЙ чёрный','шт','Чай','hobby'),
                (repeat('e',64),'demo','KIFLA','шт','Булочка','food'),
                (repeat('f',64),'demo','Kifla, mak','шт','Булочка с маком','cafe')");
            $context = Drengi\ReceiptAi::context($db,['items'=>[
                ['name'=>'KIFLA MAK 500g'],['name'=>'Tea','ref'=>'0'],['name'=>'JOGURT 200 G'],
                ['name'=>'Tea'],['name'=>'Чай 100г'],['name'=>'GLUE','skip'=>true],
            ]]);
            self::assertSame([0,2,3,4],array_column($context['unknown'],'row'));
            [$roll,$yogurt,$tea,$other] = $context['unknown'];
            self::assertSame(['Kifla, mak','KIFLA'],array_column($roll['examples'],'name'));
            self::assertArrayNotHasKey('examples',$yogurt);
            self::assertArrayNotHasKey('examples',$tea);
            self::assertSame(['Увлечения'],array_column($other['examples'],'category'));
        },true,'me');
    }

    public function testFiscalItemsSurviveInvalidSuggestionsAndNumericCatalogIds(): void
    {
        $settings = $this->settings;
        $settings->manage(true,true,['own'=>true,'receiptItems'=>true,'token'=>bin2hex(random_bytes(16))]
            +$settings->manage(true,false));
        Database::inBook($this->db,'personal',function (Connection $db) use ($settings) {
            $db->executeStatement("UPDATE objects SET hidden=true WHERE kind='account'");
            $db->executeStatement("INSERT INTO objects(book,id,kind,name) VALUES
                ('personal','123','account','Карта'),('personal','456','category','Покупки'),
                ('personal',repeat('x',161),'category','Слишком длинный код')");
            $inbox = new Drengi\Receipts($db,'UTC','me','Demo');
            $source = 'https://mapr.tax.gov.me/ic/#/verify?tin=00000000&iic=aaaa0000111122223333444455556666&crtd=2026-03-03T11:00:00Z&prc=5';
            $id = $inbox->add(['source'=>$source,'request'=>$db->fetchOne('SELECT gen_random_uuid()')])['receipt']['id'];
            $fetch = static fn($qr)=>['issuerTaxNumber'=>'00000000','iic'=>$qr['query']['iic'],'totalPrice'=>5,
                'seller'=>['name'=>'Demo'],'items'=>[['name'=>'Tea','priceAfterVat'=>5]]];
            $category = 'Слишком длинный код';
            $send = static function ($url,$key,$input) use (&$category) {
                $sent = json_decode($input['messages'][1]['content'],true);
                self::assertContains($category,$sent['categories']);
                $answer = ['suggestions'=>[['row'=>0,'category'=>$category,'title'=>'Чай']]];
                return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($answer)]]]];
            };
            $worker = new Drengi\ReceiptWorker($db,$fetch,$settings,$send);
            self::assertTrue($worker->process());
            $row = $inbox->show($id)['receipt'];
            self::assertTrue($row['evidence'],$row['issue']);
            self::assertSame('Demo',$row['data']['seller']);
            self::assertSame('Tea',$inbox->fiscal($id)['document']['items'][0]['name']);
            self::assertArrayNotHasKey('ref',$row['data']['items'][0]);
            self::assertStringContainsString('ИИ',$row['issue']);
            self::assertSame('123',$row['data']['account']);
            self::assertNotNull($row['op']);

            $category = 'Покупки';
            $inbox->change(['id'=>$id,'version'=>$row['revision'],'action'=>'retry']);
            self::assertTrue($worker->process());
            $retry = $inbox->show($id)['receipt'];
            self::assertSame('',$retry['issue']);
            self::assertSame('456',$retry['data']['items'][0]['ref']);
            self::assertSame('Чай',$retry['data']['items'][0]['template']);
            self::assertSame($row['op'],$retry['op']);
            self::assertSame(1,$db->fetchOne('SELECT count(*) FROM history'));
        },true,'me');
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

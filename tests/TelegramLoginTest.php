<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,Budgets,Database,Installation,InstallationInvites,Problem,TelegramAccess,TelegramLogin,TelegramSettings};
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/TelegramFixture.php';

final class TelegramLoginTest extends TestCase
{
    private Connection $db;
    private TelegramSettings $settings;
    private Accounts $accounts;
    private Budgets $budgets;
    private string $verifier;
    private string $version;

    protected function setUp(): void
    {
        $db = $this->db = Database::open();
        self::assertSame('drengi_test',$db->fetchOne('SELECT current_database()'));
        $db->beginTransaction();
        $db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture',
            otp_secret='fixture',otp_step=1 WHERE launcher");
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT 'verified',id,now()+interval '1 day',now()+interval '10 minutes','app' FROM app_users WHERE launcher");
        new Accounts($db,'verified');
        $this->budgets = new Budgets($db);
        $this->verifier = bin2hex(random_bytes(32));
        $this->settings = new TelegramSettings($db,sodium_crypto_secretbox_keygen(),
            static fn()=>['id'=>100,'is_bot'=>true,'username'=>'TestBot','first_name'=>'Demo']);
        $initial = $this->settings->handle('telegramSettings',[]);
        $saved = $this->settings->handle('telegramSave',['version'=>$initial['version'],'botId'=>'100',
            'token'=>'100:'.bin2hex(random_bytes(18)),'clientSecret'=>bin2hex(random_bytes(24)),'login'=>true,'chat'=>false]);
        $this->version = $saved['version'];
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function flow(string $session='guest', string $sub='test-sub', string $name='Ира', ?string $username=null): TelegramLogin
    {
        $this->accounts = new Accounts($this->db,$session);
        return new TelegramLogin($this->db,$this->accounts,$this->budgets,
            ...$this->settings->client('https://drengi.example.com',TelegramFixture::transport('100',$sub,$name,username:$username)));
    }

    private function begin(TelegramLogin $flow, array $p=[]): array
    {
        $url = $flow->begin($p+['intent'=>'login'],$this->verifier)['url'];
        if (isset($p['token'])) self::assertStringNotContainsString($p['token'],$url);
        self::assertStringNotContainsString($this->verifier,$url);
        parse_str(parse_url($url,PHP_URL_QUERY),$query);
        return ['state'=>$query['state'],'code'=>'test-code'];
    }

    private function refused(int $status, Closure $request): Problem
    {
        try {
            $request();
            self::fail('Запрос прошёл неожиданно.');
        } catch (Problem $e) {
            self::assertSame($status,$e->getCode(),$e->getMessage());
            return $e;
        }
    }

    private function enableRegistration(): void
    {
        new Accounts($this->db,'verified');
        $config = $this->settings->handle('registrationSave',['version'=>$this->version,'registration'=>'telegram']);
        $this->version = $config['version'];
    }

    public function testAttemptRequiresSameBrowserSettingsAndPermission(): void
    {
        $flow = $this->flow();
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM installation_telegram'));
        $p = $this->begin($flow);
        $register = $p+['choice'=>'register'];
        $this->refused(410,fn()=>$flow->exchange($p,str_repeat('x',64)));
        $this->refused(410,fn()=>$flow->complete($register,$this->verifier));
        $choice = $flow->exchange($p,$this->verifier);
        self::assertSame('choose',$choice['step']);
        self::assertFalse($choice['canCreate']);
        $this->refused(410,fn()=>$flow->exchange($p,$this->verifier));
        $this->refused(410,fn()=>$flow->complete($register,str_repeat('x',64)));
        $this->refused(403,fn()=>$flow->complete($register+['canCreate'=>true],$this->verifier));
        $this->enableRegistration();
        $flow = $this->flow();
        $this->refused(410,fn()=>$flow->complete($register,$this->verifier));
        $p = $this->begin($flow);
        new Accounts($this->db,'verified');
        $removed = $this->settings->handle('telegramRemove',['version'=>$this->version]);
        self::assertSame('invite',$removed['registration']);
        self::assertFalse($removed['enabled']);
        $this->refused(403,fn()=>$this->flow());
        $this->refused(410,fn()=>$flow->exchange($p,$this->verifier));
        self::assertSame(2,$this->db->fetchOne('SELECT count(*) FROM app_users'));
    }

    public function testFirstBookIsPartOfRegistrationAndRechecksRights(): void
    {
        $this->enableRegistration();
        $db = $this->db;
        $db->executeStatement("UPDATE installation_rights SET create_mode='all'");
        $flow = $this->flow();
        $p = $this->begin($flow);
        self::assertTrue($flow->exchange($p,$this->verifier)['firstBook']);
        $fields = ['name'=>'Наш дом','profile'=>'Ира','main'=>'usd'];
        $submit = $p+['choice'=>'register','firstBook'=>$fields];
        $this->refused(422,fn()=>$flow->complete(['firstBook'=>['main'=>'invalid']+$fields]+$submit,$this->verifier));
        self::assertFalse($db->fetchOne("SELECT 1 FROM app_users WHERE telegram_sub='test-sub'"));
        new Accounts($db,'verified');
        $db->executeStatement("UPDATE installation_rights SET create_mode='owner'");
        $this->refused(403,fn()=>$this->flow()->complete($submit,$this->verifier));
        self::assertFalse($db->fetchOne("SELECT 1 FROM app_users WHERE telegram_sub='test-sub'"));
        new Accounts($db,'verified');
        $db->executeStatement("UPDATE installation_rights SET create_mode='all'");
        $result = $this->flow()->complete($submit,$this->verifier);
        $overview = $this->accounts->overview();
        $books = $overview['books'];
        self::assertArrayNotHasKey('backup',$result);
        self::assertNull($overview['user']['login']);
        self::assertTrue($db->fetchOne("SELECT password_hash IS NULL FROM app_users WHERE telegram_sub='test-sub'"));
        self::assertCount(1,$books);
        self::assertSame($result['book'],$books[0]['book']);
        self::assertSame('Наш дом',$books[0]['name']);
        self::assertSame('Ира',$books[0]['profile']);
        self::assertTrue($books[0]['admin']);
        self::assertSame('usd',$db->fetchOne('SELECT id FROM assets WHERE main'));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM entries'));
        $this->refused(410,fn()=>$this->flow()->complete($submit,$this->verifier));
        $flow = $this->flow();
        $next = $this->begin($flow);
        self::assertFalse($flow->exchange($next,$this->verifier)['firstBook']);
        $flow->complete($next+['choice'=>'login','firstBook'=>$fields],$this->verifier);
        self::assertSame($books,$this->accounts->overview()['books']);
        $id = $overview['user']['id'];
        $this->refused(403,fn()=>$this->accounts->requireRecent(['identity'=>$id],allowPassword:true));
        new Accounts($db,'verified');
        self::assertSame(1,$this->settings->handle('telegramSettings',[])['telegramOnly']);
        $rights = new Drengi\InstallationRights($db);
        $owner = ['identity'=>$db->fetchOne("SELECT user_id FROM sessions WHERE digest='verified'")];
        $policy = $rights->manage($owner,false);
        self::assertContains($id,array_column($policy['users'],'id'));
        $policy['createBooks']['exceptions'] = [$id];
        $rights->manage($owner+$policy,true);
        new Accounts($db,$db->fetchOne('SELECT digest FROM sessions WHERE user_id=? LIMIT 1',[$id]));
        self::assertFalse(Drengi\InstallationRights::canCreateBook($db));
    }

    public function testTelegramOnlyAccountMustConfirmBeforeDeletingALargeBook(): void
    {
        $this->enableRegistration();
        $db = $this->db;
        $db->executeStatement("UPDATE installation_rights SET create_mode='all'");
        $flow = $this->flow();
        $p = $this->begin($flow);
        $flow->exchange($p,$this->verifier);
        $flow->complete($p+['choice'=>'register','firstBook'=>['name'=>'Дом','profile'=>'Ира']],$this->verifier);
        $id = $this->accounts->current([])['id'];
        $request = ['identity'=>$id,'access'=>$this->budgets->viewer([])['access_id']];
        $db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
            SELECT current_setting('drengi.book'),'expense-'||i,'2026-01-01','2026-01-01Z','UTC',
                'expense','cash','food','eur',-10,'','{}','me' FROM generate_series(1,21) i");
        $delete = fn(array $data=[])=>$this->budgets->deleteBook($request+$data,$this->accounts,'test');
        self::assertFalse($db->fetchOne('SELECT delete_book()'));
        self::assertSame('reauth',$this->refused(403,$delete)->fields['step']);
        $confirm = $this->begin($flow,['intent'=>'reauth','identity'=>$id]);
        $flow->exchange($confirm,$this->verifier);
        self::assertFalse($db->fetchOne('SELECT delete_book()'));
        $flow->complete($confirm+['choice'=>'reauth','identity'=>$id],$this->verifier);
        $review = $delete();
        self::assertTrue($review['sensitive']);
        $this->refused(422,fn()=>$delete(['confirm'=>$review['confirm']]));
        self::assertTrue($delete(['confirm'=>$review['confirm'],'allData'=>true])['deleted']);
    }

    public function testInvitedAccountCanAddPasswordLaterAndTelegramLoginDoesNotElevateAccess(): void
    {
        $link = (new InstallationInvites($this->db))->manage('createInstallationInvite',
            ['canCreateBook'=>false,'canInviteUser'=>false]);
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$link['token']]);
        self::assertTrue($flow->exchange($p,$this->verifier)['canCreate']);
        $result = $flow->complete($p+['choice'=>'register'],$this->verifier);
        $overview = $this->accounts->overview();
        $user = $overview['user'];
        self::assertSame([],$overview['books']);
        self::assertFalse($user['installationOwner']);
        self::assertTrue($user['telegram']);
        self::assertSame(9876543210,$this->db->fetchOne('SELECT chat_id FROM telegram_links'));
        self::assertArrayNotHasKey('backup',$result);
        self::assertNull($user['login']);
        self::assertTrue($this->db->fetchOne('SELECT password_hash IS NULL FROM app_users WHERE id=?',[$user['id']]));
        $this->refused(410,fn()=>$flow->complete($p+['choice'=>'register'],$this->verifier));

        $credentials = ['identity'=>$user['id'],'login'=>'invited','password'=>bin2hex(random_bytes(16))];
        $this->refused(403,fn()=>$this->accounts->credentials($credentials,$user));
        $confirm = $this->begin($flow,['intent'=>'reauth','identity'=>$user['id']]);
        $flow->exchange($confirm,$this->verifier);
        $flow->complete($confirm+['choice'=>'reauth','identity'=>$user['id']],$this->verifier);
        $this->accounts->credentials($credentials,$user);
        $other = new Accounts($this->db,'other');
        $other->withPasswordVerification(fn()=>$other->signIn($credentials,null));
        self::assertSame($user['id'],$other->current([])['id']);

        $flow = $this->flow();
        $p = $this->begin($flow);
        $info = $flow->exchange($p,$this->verifier);
        self::assertSame('login',$info['step']);
        self::assertSame('Ира',$info['name']);
        self::assertStringNotContainsString($credentials['login'],json_encode($info));
        $signed = $flow->complete($p+['choice'=>'login'],$this->verifier);
        self::assertSame($user['id'],$this->accounts->current([])['id']);
        $public = json_encode([$overview,$info,$signed]);
        foreach (['test-sub',$credentials['password'],$this->verifier] as $private) {
            self::assertStringNotContainsString($private,$public);
        }
        $this->refused(403,fn()=>$this->accounts->requireRecent(['identity'=>$user['id']],allowPassword:true));
    }

    public function testTelegramConfirmationRequiresTheSameAccountBrowserAndUnusedAttempt(): void
    {
        $db = $this->db;
        $id = $db->fetchOne("UPDATE app_users SET telegram_sub='test-sub' WHERE login='fixture' RETURNING id");
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires)
            VALUES('one',?,now()+interval '1 day'),('two',?,now()+interval '1 day')",[$id,$id]);
        $auth = ['identity'=>$id,'intent'=>'reauth'];
        $this->refused(409,fn()=>$this->begin($this->flow(),$auth));
        $p = $this->begin($this->flow('one'),$auth);
        $this->refused(410,fn()=>$this->flow('two')->exchange($p,$this->verifier));
        $this->refused(403,fn()=>$this->flow('one','wrong')->exchange($p,$this->verifier));
        $flow = $this->flow('one');
        self::assertSame('reauth',$flow->exchange($p,$this->verifier)['step']);
        $this->refused(403,fn()=>$this->accounts->requireRecent($auth,allowPassword:true));
        $complete = $p+['identity'=>$id,'choice'=>'reauth'];
        $this->refused(422,fn()=>$flow->complete(['choice'=>'login']+$complete,$this->verifier));
        $this->refused(410,fn()=>$this->flow('two')->complete($complete,$this->verifier));
        $result = $this->flow('one')->complete($complete,$this->verifier);
        self::assertSame($id,$result['session']['user']['id']);
        self::assertFalse($db->fetchOne("SELECT 1 FROM sessions WHERE digest='one'"));
        self::assertSame('telegram',$db->fetchOne("SELECT verified_by FROM sessions WHERE digest=current_setting('drengi.session')"));
        $this->accounts->requireRecent($auth,allowPassword:true);
        $this->refused(403,fn()=>$this->accounts->requireRecent($auth));
        $this->refused(410,fn()=>$this->flow('one')->complete($complete,$this->verifier));
        $this->flow('two');
        $this->refused(403,fn()=>$this->accounts->requireRecent($auth,allowPassword:true));
    }

    public function testTelegramConfirmationCannotSkipOtpOrSurviveAChangeOfBinding(): void
    {
        $id = $this->db->fetchOne("UPDATE app_users SET telegram_sub='test-sub' WHERE launcher RETURNING id");
        $flow = $this->flow('verified');
        $p = $this->begin($flow,['intent'=>'reauth','identity'=>$id]);
        self::assertTrue($flow->exchange($p,$this->verifier)['otp']);
        $complete = $p+['choice'=>'reauth','identity'=>$id,'passwordOnly'=>true];
        $failure = $this->refused(422,fn()=>$flow->complete($complete,$this->verifier));
        self::assertSame('otp',$failure->fields['step']);
        $this->db->executeStatement("UPDATE app_users SET telegram_sub='different' WHERE launcher");
        $this->refused(409,fn()=>$flow->complete($complete,$this->verifier));
    }

    public function testLinkIsBoundToSessionAndNeedsConfirmationForBothChanges(): void
    {
        $password = bin2hex(random_bytes(16));
        Accounts::resetPassword($this->db,'fixture',$password);
        $this->db->executeStatement("INSERT INTO sessions(digest,user_id,expires)
            SELECT s.digest,id,now()+interval '1 day' FROM app_users CROSS JOIN (VALUES ('first'),('second')) s(digest)
            WHERE login='fixture'");
        $flow = $this->flow('first');
        $identity = $this->accounts->current([])['id'];
        $p = $this->begin($flow,['intent'=>'link','identity'=>$identity]);
        $this->refused(410,fn()=>$this->flow('second')->exchange($p,$this->verifier));
        $flow = $this->flow('first');
        self::assertSame('link',$flow->exchange($p,$this->verifier)['step']);
        $link = $p+['choice'=>'link','identity'=>$identity];
        $this->refused(403,fn()=>$flow->complete($link,$this->verifier));
        self::assertFalse($this->db->fetchOne('SELECT chat_id FROM telegram_links'));
        $result = $flow->complete($link+['currentPassword'=>$password],$this->verifier);
        self::assertArrayNotHasKey('chat',$result);
        self::assertArrayNotHasKey('session',$result);
        self::assertTrue($this->accounts->current([])['telegram']);
        self::assertSame('Ира',$this->accounts->overview()['user']['telegramProfile']['name']);
        self::assertSame(9876543210,$this->db->fetchOne('SELECT chat_id FROM telegram_links'));
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM sessions WHERE digest IN ('first','second')"));
        $this->refused(403,fn()=>$this->accounts->setTelegram(null,['identity'=>$identity]));
        $this->accounts->setTelegram(null,['identity'=>$identity,'currentPassword'=>$password]);
        self::assertFalse($this->accounts->current([])['telegram']);
        self::assertFalse($this->db->fetchOne('SELECT chat_id FROM telegram_links'));
        self::assertNull($this->db->fetchOne('SELECT telegram_profile FROM app_users WHERE id=?',[$identity]));

        $flow = $this->flow();
        $p = $this->begin($flow);
        self::assertSame('choose',$flow->exchange($p,$this->verifier)['step']);
        $connect = $p+['choice'=>'connect','login'=>'fixture'];
        $this->refused(401,fn()=>$flow->complete($connect+['password'=>'wrong'],$this->verifier));
        $flow->complete($connect+['password'=>$password],$this->verifier);
        self::assertSame($identity,$this->accounts->current([])['id']);
        self::assertSame(9876543210,$this->db->fetchOne('SELECT chat_id FROM telegram_links'));
        self::assertTrue($this->accounts->current([])['telegram']);
    }

    public function testProfileComesFromTheCompletedLoginAndUpdatesBySubject(): void
    {
        $this->enableRegistration();
        $flow = $this->flow(username:'Ira_Test');
        $p = $this->begin($flow);
        $info = $flow->exchange($p,$this->verifier);
        self::assertSame('Ira_Test',$info['username']);
        $flow->complete($p+['choice'=>'register','username'=>'forged','name'=>'Другое имя','chat_id'=>77],$this->verifier);
        $user = $this->accounts->overview()['user'];
        $profile = ['name'=>'Ира','username'=>'Ira_Test','id'=>9876543210];
        self::assertEquals($profile,$user['telegramProfile']);
        $installation = new Installation($this->db);
        $this->refused(403,fn()=>$installation->manage('installationRights',['identity'=>$user['id']],$this->accounts));
        $owner = new Accounts($this->db,'verified');
        $rights = $installation->manage('installationRights',['identity'=>$owner->current([])['id']],$owner);
        self::assertEquals($profile,array_column($rights['users'],'telegramProfile','id')[$user['id']]);
        self::assertStringNotContainsString('test-sub',json_encode($rights));
        $flow = $this->flow(name:'Ирина');
        $p = $this->begin($flow);
        $flow->exchange($p,$this->verifier);
        self::assertEquals($profile,json_decode($this->db->fetchOne('SELECT telegram_profile FROM app_users WHERE id=?',[$user['id']]),true));
        $flow->complete($p+['choice'=>'login'],$this->verifier);
        $updated = $this->accounts->overview()['user'];
        self::assertSame($user['id'],$updated['id']);
        self::assertEquals(['name'=>'Ирина','username'=>'','id'=>9876543210],$updated['telegramProfile']);
    }

    public function testSecondFactorRequiredAndOwnerRecoveryForbidden(): void
    {
        $this->db->executeStatement("UPDATE app_users SET telegram_sub=CASE WHEN launcher THEN 'owner-sub' ELSE 'test-sub' END");
        foreach (['owner-sub','test-sub'] as $sub) {
            $flow = $this->flow(sub:$sub);
            $p = $this->begin($flow,['intent'=>'recover']);
            $this->refused(403,fn()=>$flow->exchange($p,$this->verifier));
        }
        $this->db->executeStatement("UPDATE app_users SET otp_secret='fixture',otp_step=1 WHERE NOT launcher");
        foreach (['login','recover'] as $intent) {
            $p = $this->begin($flow,compact('intent'));
            $info = $flow->exchange($p,$this->verifier);
            self::assertSame($intent,$info['step']);
            self::assertTrue($info['otp']);
            $p += ['choice'=>$intent,'password'=>bin2hex(random_bytes(16))];
            $error = $this->refused(422,fn()=>$flow->complete($p,$this->verifier));
            self::assertSame('otp',$error->fields['step']);
            $this->refused(422,fn()=>$flow->complete($p+['otp'=>'bad'],$this->verifier));
            self::assertNull($this->accounts->current([],true));
        }
        self::assertSame(0,$this->db->fetchOne("SELECT otp_failures FROM app_users WHERE login='fixture'"));
        self::assertNull($this->db->fetchOne("SELECT telegram_profile FROM app_users WHERE login='fixture'"));
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM telegram_links'));
    }

    public function testExistingSessionCanOnlyConfirmItsOwnTelegramForChat(): void
    {
        $db = $this->db;
        $this->settings->handle('telegramSave',['version'=>$this->version,'botId'=>'100','login'=>true,'chat'=>true]);
        $db->executeStatement("UPDATE app_users SET telegram_sub=CASE WHEN launcher THEN 'owner-sub' ELSE 'test-sub' END");
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires)
            SELECT 'existing',id,now()+interval '1 day' FROM app_users WHERE login='fixture'");
        foreach (['owner-sub','unused'] as $sub) {
            $flow = $this->flow('existing',$sub);
            $identity = $this->accounts->current([])['id'];
            $p = $this->begin($flow,['intent'=>'link','identity'=>$identity]);
            $this->refused(409,fn()=>$flow->exchange($p,$this->verifier));
            self::assertFalse($db->fetchOne('SELECT chat_id FROM telegram_links'));
        }
        $flow = $this->flow('existing');
        $p = $this->begin($flow,['intent'=>'link','identity'=>$identity]);
        self::assertSame('login',$flow->exchange($p,$this->verifier)['step']);
        $this->refused(422,fn()=>$flow->complete($p+['choice'=>'link'],$this->verifier));
        $flow->complete($p+['choice'=>'login'],$this->verifier);
        self::assertSame($identity,$this->accounts->current([])['id']);
        self::assertSame(9876543210,$db->fetchOne('SELECT chat_id FROM telegram_links'));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM telegram_access'));
        $this->refused(409,fn()=>$this->begin($flow,['intent'=>'link','identity'=>$identity]));
    }

    public function testChatConsentBelongsToVerifiedAccountAndOneMembership(): void
    {
        $db = $this->db;
        $this->settings->handle('telegramSave',['version'=>$this->version,'botId'=>'100','login'=>true,'chat'=>true]);
        $password = bin2hex(random_bytes(16));
        Accounts::resetPassword($db,'fixture',$password);
        $flow = $this->flow();
        $p = $this->begin($flow);
        $flow->exchange($p,$this->verifier);
        $result = $flow->complete($p+['choice'=>'connect','login'=>'fixture','password'=>$password],$this->verifier);
        self::assertSame('TestBot',$result['chat']);
        self::assertEqualsCanonicalizing(['personal','other'],array_column($result['session']['books'],'book'));
        $identity = $this->accounts->current([])['id'];
        $access = new TelegramAccess($db);
        $settings = fn(string $book, ?array $input=null)=>Database::inBook($db,$book,
            fn()=>$access->settings($this->accounts,$this->budgets->viewer([]),$input??[],$input!==null),true);
        $initial = $settings('personal');
        self::assertFalse($initial['enabled']);
        $data = ['identity'=>$identity,'version'=>$initial['version'],'zone'=>'Europe/Podgorica','enabled'=>true];
        $this->refused(403,fn()=>$settings('personal',$data));
        $this->accounts->reauthenticate(['identity'=>$identity,'currentPassword'=>$password,'passwordOnly'=>true]);
        $this->refused(409,fn()=>$settings('personal',['version'=>'old']+$data));
        $granted = $settings('personal',$data);
        self::assertTrue($granted['enabled']);
        self::assertFalse($settings('other')['enabled']);
        self::assertTrue($settings('personal')['enabled']);
        $this->refused(422,fn()=>$this->budgets->preferences(['values'=>['telegram'=>true]]));
        $revoked = $settings('personal',['enabled'=>false,'version'=>$granted['version']]+$data);
        self::assertFalse($revoked['enabled']);
        $this->refused(409,fn()=>$settings('personal',['version'=>$granted['version']]+$data));
        $this->refused(409,fn()=>$settings('personal',$data));
        self::assertFalse($settings('personal')['enabled']);
        self::assertTrue($settings('personal',['version'=>$revoked['version']]+$data)['enabled']);
        $this->accounts->setTelegram(null,['identity'=>$identity,'currentPassword'=>$password]);
        self::assertFalse($settings('personal')['linked']);
        self::assertFalse($settings('personal')['enabled']);
        $this->refused(409,fn()=>$settings('personal',$data));
    }

    public function testPendingLoginCannotFollowChangedCredentialsOrBinding(): void
    {
        $this->db->executeStatement("UPDATE app_users SET telegram_sub='test-sub' WHERE login='fixture'");
        $flow = $this->flow();
        $p = $this->begin($flow);
        $flow->exchange($p,$this->verifier);
        $this->refused(409,fn()=>$flow->complete($p+['choice'=>'register'],$this->verifier));
        $this->db->executeStatement("UPDATE app_users SET password_hash='changed' WHERE login='fixture'");
        $this->refused(409,fn()=>$flow->complete($p+['choice'=>'login'],$this->verifier));
        $p = $this->begin($flow);
        $flow->exchange($p,$this->verifier);
        $this->db->executeStatement("UPDATE app_users SET telegram_sub=NULL WHERE login='fixture'");
        $this->db->executeStatement("UPDATE app_users SET telegram_sub='test-sub' WHERE launcher");
        $this->refused(409,fn()=>$flow->complete($p+['choice'=>'login'],$this->verifier));
        self::assertNull($this->accounts->current([],true));
    }

    public function testInvitationRegistersOnceAndOnlyFormerAccountCanReturn(): void
    {
        $invite = Database::inBook($this->db,'personal',fn()=>$this->budgets->invite(['profile'=>'Ира']),true,'me');
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$invite['token']]);
        $info = $flow->exchange($p,$this->verifier);
        self::assertTrue($info['canCreate']);
        self::assertSame('personal',$info['invite']['book']);
        self::assertStringNotContainsString($invite['token'],json_encode($info));
        $register = $p+['choice'=>'register'];
        $this->refused(422,fn()=>$flow->complete($register+['login'=>'old-form','password'=>bin2hex(random_bytes(16))],$this->verifier));
        $this->refused(422,fn()=>$flow->complete($register+['profile'=>'  '],$this->verifier));
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM app_users WHERE telegram_sub='test-sub'"));
        $result = $this->flow()->complete($register+['firstBook'=>['name'=>'Лишний','profile'=>'Автор']],$this->verifier);
        self::assertArrayNotHasKey('backup',$result);
        self::assertSame('personal',$result['book']);
        $overview = $this->accounts->overview();
        self::assertNull($overview['user']['login']);
        self::assertTrue($overview['user']['telegram']);
        self::assertTrue($this->db->fetchOne("SELECT password_hash IS NULL FROM app_users WHERE telegram_sub='test-sub'"));
        self::assertCount(1,$overview['books']);
        self::assertSame('Ира',$overview['books'][0]['profile']);
        self::assertFalse($overview['books'][0]['admin']);
        $this->refused(410,fn()=>$this->budgets->preview($invite));
        $member = $this->db->fetchOne('SELECT member FROM my_books');
        new Accounts($this->db,'verified');
        $return = Database::inBook($this->db,'personal',function () use ($member) {
            $this->budgets->access(['role'=>'leave','target'=>$member,'previous'=>'Ира','wasAdmin'=>false],
                $this->budgets->viewer([]));
            return $this->budgets->invite(['target'=>$member]);
        },true,'me');
        $other = $this->flow(sub:'different');
        $p = $this->begin($other,['token'=>$return['token']]);
        self::assertFalse($other->exchange($p,$this->verifier)['canCreate']);
        $this->refused(409,fn()=>$other->complete($p+['choice'=>'register'],$this->verifier));
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$return['token']]);
        self::assertTrue($flow->exchange($p,$this->verifier)['invite']['returning_member']);
        $flow->complete($p+['choice'=>'login'],$this->verifier);
        self::assertSame($member,$this->db->fetchOne('SELECT member FROM my_books'));
        $this->refused(410,fn()=>$this->budgets->preview($return));
    }

    public function testInstallationInvitationRegistersOnlyANewAccountWithoutJoiningABudget(): void
    {
        $links = new InstallationInvites($this->db);
        $grant = ['name'=>'Ира','canCreateBook'=>true,'canInviteUser'=>false];
        $link = $links->manage('createInstallationInvite',$grant);
        self::assertArrayNotHasKey('defaultRights',$link);
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$link['token']]);
        $info = $flow->exchange($p,$this->verifier);
        self::assertTrue($info['canCreate']);
        self::assertNull($info['invite']);
        self::assertSame($grant,$info['installationInvite']);
        self::assertFalse($info['firstBook']);
        self::assertStringNotContainsString($link['token'],json_encode($info));
        $this->refused(403,fn()=>$flow->complete($p+['choice'=>'connect'],$this->verifier));
        $result = $flow->complete($p+['choice'=>'register','canInviteUser'=>true,'book'=>'personal',
            'firstBook'=>['name'=>'Лишний','profile'=>'Автор']],$this->verifier);
        self::assertArrayNotHasKey('book',$result);
        self::assertArrayNotHasKey('backup',$result);
        $overview = $this->accounts->overview();
        self::assertNull($overview['user']['login']);
        self::assertTrue($overview['user']['telegram']);
        self::assertSame([],$overview['books']);
        self::assertTrue($overview['user']['canCreateBook']);
        self::assertFalse($overview['user']['canInviteUser']);
        self::assertFalse($overview['user']['installationOwner']);
        $this->refused(410,fn()=>$links->preview(InstallationInvites::digest($link['token'])));

        new Accounts($this->db,'verified');
        $next = $links->manage('createInstallationInvite',['canInviteUser'=>true]+$grant);
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$next['token']]);
        $this->refused(409,fn()=>$flow->exchange($p,$this->verifier));
        self::assertTrue($links->preview(InstallationInvites::digest($next['token']))['canInviteUser']);
    }

    public function testRevokedInstallationLinkBlocksAnAlreadyStartedTelegramRegistration(): void
    {
        $links = new InstallationInvites($this->db);
        $link = $links->manage('createInstallationInvite',['canCreateBook'=>true,'canInviteUser'=>true]);
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$link['token']]);
        self::assertTrue($flow->exchange($p,$this->verifier)['canCreate']);
        new Accounts($this->db,'verified');
        $links->manage('revokeInstallationInvite',['id'=>$link['invitations'][0]['id']]);
        $flow = $this->flow();
        $this->refused(410,fn()=>$flow->complete($p+['choice'=>'register'],$this->verifier));
        self::assertSame(2,$this->db->fetchOne('SELECT count(*) FROM app_users'));
    }

    public function testConcurrentBindingKeepsInstallationInvitationAndRightsIntact(): void
    {
        $links = new InstallationInvites($this->db);
        $grant = ['name'=>'Ира','canCreateBook'=>true,'canInviteUser'=>true];
        $link = $links->manage('createInstallationInvite',$grant);
        $version = $this->db->fetchOne('SELECT version FROM installation_rights');
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$link['token']]);
        $flow->exchange($p,$this->verifier);
        $this->db->executeStatement("UPDATE app_users SET telegram_sub='test-sub' WHERE login='fixture'");
        $this->refused(409,fn()=>$flow->complete($p+['choice'=>'register'],$this->verifier));
        self::assertSame($grant,$links->preview(InstallationInvites::digest($link['token'])));
        new Accounts($this->db,'verified');
        self::assertSame($version,$this->db->fetchOne('SELECT version FROM installation_rights'));
    }

    public function testInvitationPermissionIsCheckedAgainAfterTelegramExchange(): void
    {
        $db = $this->db;
        $member = $db->fetchOne("SELECT id FROM app_users WHERE login='fixture'");
        Database::inBook($db,'personal',function () use ($db) {
            self::assertTrue($db->fetchOne("SELECT change_access('u2','admin')"));
        },true,'me');
        $db->executeStatement("UPDATE installation_rights SET invite_mode='all'");
        $admin = new Accounts($db,'');
        $admin->start($member);
        $invite = Database::inBook($db,'personal',fn()=>$this->budgets->invite(['profile'=>'Ира']),true,'u2');
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$invite['token']]);
        self::assertTrue($flow->exchange($p,$this->verifier)['canCreate']);
        new Accounts($db,'verified');
        $db->executeStatement("UPDATE installation_rights SET invite_mode='owner'");
        $flow = $this->flow();
        $this->refused(403,fn()=>$flow->complete($p+['choice'=>'register'],$this->verifier));
        self::assertSame(2,$db->fetchOne('SELECT count(*) FROM app_users'));
        self::assertFalse($this->budgets->preview($invite)['canRegister']);
        $p = $this->begin($flow,['token'=>$invite['token']]);
        self::assertFalse($flow->exchange($p,$this->verifier)['canCreate']);
    }

    public function testConcurrentBindingRollsBackRegistrationAndInvitation(): void
    {
        $invite = Database::inBook($this->db,'personal',fn()=>$this->budgets->invite(['profile'=>'Ира']),true,'me');
        $flow = $this->flow();
        $p = $this->begin($flow,['token'=>$invite['token']]);
        $flow->exchange($p,$this->verifier);
        $this->db->executeStatement("UPDATE app_users SET telegram_sub='test-sub' WHERE login='fixture'");
        $this->refused(409,fn()=>$flow->complete($p+['choice'=>'register'],$this->verifier));
        self::assertSame(2,$this->db->fetchOne('SELECT count(*) FROM app_users'));
        self::assertSame('personal',$this->budgets->preview($invite)['book']);
    }
}

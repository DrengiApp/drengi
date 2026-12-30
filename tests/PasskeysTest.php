<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,Budgets,Database,InstallationInvites,InstallationRights,Passkeys,Problem,TelegramSettings};
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/PasskeyFixture.php';

final class PasskeysTest extends TestCase
{
    private Connection $db;
    private Accounts $accounts;
    private Budgets $budgets;
    private TelegramSettings $settings;
    private PasskeyFixture $device;
    private string $owner;

    protected function setUp(): void
    {
        $db = $this->db = Database::open();
        self::assertSame('drengi_test',$db->fetchOne('SELECT current_database()'));
        $db->beginTransaction();
        $this->budgets = new Budgets($db);
        $this->settings = new TelegramSettings($db,random_bytes(32));
        $this->device = new PasskeyFixture();
        $this->owner = $db->fetchOne("UPDATE app_users SET login='owner',password_hash='fixture',
            otp_secret='fixture',otp_step=1 WHERE launcher RETURNING id");
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT digest,id,now()+interval '1 day',now()+interval '10 minutes',kind FROM app_users
            CROSS JOIN (VALUES ('verified','app'),('backup','recovery')) proof(digest,kind) WHERE launcher");
        $this->keys('verified');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function keys(string $session): Passkeys
    {
        $this->accounts = new Accounts($this->db,$session);
        return new Passkeys($this->db,$this->accounts,$this->budgets,PasskeyFixture::ORIGIN);
    }

    private function refuse(int $status, Closure $action): Problem
    {
        try {
            $action();
            self::fail('Неожиданно разрешено');
        } catch (Problem $e) {
            self::assertSame($status,$e->getCode(),$e->getMessage());
            return $e;
        }
    }

    private function configure(string $mode, string $registration='open'): void
    {
        $this->keys('verified');
        $version = $this->settings->handle('telegramSettings',[])['version'];
        $saved = $this->settings->handle('registrationSave',['version'=>$version,'registration'=>$registration,'passkeys'=>$mode]);
        self::assertSame($mode,$saved['passkeys']);
    }

    public function testBoundToBrowserAndIntentWithVerifiedUserOnExactOrigin(): void
    {
        $this->configure('signup');
        $keys = $this->keys('visitor');
        $browser = $this->device->browser;
        $signup = ['intent'=>'signup'];
        foreach ([['uv'=>false],['origin'=>'https://other.drengi.example.com'],['rp'=>'example.com'],['crossOrigin'=>true]] as $bad) {
            $p = $this->device->response($keys,$signup,...$bad);
            $this->refuse(403,fn()=>$keys->finish($p,$browser));
            $this->refuse(410,fn()=>$keys->finish($p,$browser));
        }
        $changed = $this->device->response($keys,$signup);
        $this->refuse(410,fn()=>$keys->finish(['intent'=>'add']+$changed,$browser));
        $this->refuse(410,fn()=>$keys->finish($changed,$browser));
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM passkeys'));
        $valid = $this->device->response($keys,$signup);
        $this->refuse(410,fn()=>$keys->finish($valid,bin2hex(random_bytes(32))));
        $user = $keys->finish($valid,$browser)['user'];
        self::assertTrue($user['passkey']);
        self::assertNull($user['login']);
        self::assertFalse($user['telegram']);
        $keys = $this->keys('another-browser');
        $login = ['intent'=>'login'];
        foreach ([['uv'=>false],['origin'=>'https://other.drengi.example.com'],['rp'=>'example.com'],['crossOrigin'=>true]] as $bad) {
            $p = $this->device->response($keys,$login,...$bad);
            $this->refuse(403,fn()=>$keys->finish($p,$browser));
        }
        $wrong = $this->device->response($keys,$login);
        $wrong['credential']['response']['userHandle'] = 'YWJj';
        $this->refuse(403,fn()=>$keys->finish($wrong,$browser));
        $ok = $keys->finish($this->device->response($keys,$login),$browser);
        self::assertSame($user['id'],$ok['user']['id']);
    }

    public function testOwnerConfirmationWithPasskeyIsExplicitAndSeparateFromLoginOrRecovery(): void
    {
        $id = ['identity'=>$this->owner];
        $add = ['intent'=>'add','name'=>'Телефон']+$id;
        $browser = $this->device->browser;
        $this->refuse(403,fn()=>$this->keys('backup')->begin($add,$browser));
        $keys = $this->keys('verified');
        $enroll = $this->device->response($keys,$add);
        $this->refuse(410,fn()=>$this->keys('backup')->finish($enroll,$browser));
        $keys = $this->keys('verified');
        $added = $keys->finish($enroll,$browser);
        $this->db->executeStatement('UPDATE app_users SET password_hash=? WHERE launcher',[Accounts::DISABLED_PASSWORD]);
        $keys = $this->keys('locked');
        $blocked = $this->device->response($keys,['intent'=>'login']);
        self::assertSame(Accounts::RESET_MESSAGE,$this->refuse(403,fn()=>$keys->finish($blocked,$browser))->getMessage());
        $this->db->executeStatement("UPDATE app_users SET password_hash='fixture' WHERE launcher");
        $keys = $this->keys('other');
        $user = $keys->finish($this->device->response($keys,['intent'=>'login']),$browser)['user'];
        self::assertTrue($user['otp'] && $user['passkey'] && $user['installationOwner']);
        self::assertFalse($this->db->fetchOne('SELECT confirmed IS TRUE FROM installation_owner'));
        self::assertSame('reauth',$this->refuse(403,fn()=>$this->accounts->requireRecent($id))->fields['step']);
        $keys->finish($this->device->response($keys,['intent'=>'reauth']+$id),$browser);
        $this->accounts->requireRecent($id);
        self::assertTrue($this->db->fetchOne('SELECT confirmed IS TRUE FROM installation_owner'));
        self::assertSame('signup',$this->settings->handle('telegramSettings',[])['passkeys']);
        self::assertSame('passkey',$this->db->fetchOne("SELECT verified_by FROM sessions WHERE digest=current_setting('drengi.session')"));
        $login = $this->db->fetchOne("SELECT current_setting('drengi.session')");
        $this->configure('off');
        $keys = $this->keys($login);
        self::assertFalse($this->db->fetchOne('SELECT confirmed IS TRUE FROM installation_owner'));
        $this->refuse(403,fn()=>$this->accounts->requireRecent($id));
        $this->configure('login');
        $keys = $this->keys($login);
        $list = $keys->manage('passkeyList',$id)['keys'];
        self::assertSame('Телефон',$list[0]['name']);
        self::assertSame($list[0]['id'],$added['addedKeyId']);
        self::assertArrayNotHasKey('record',$list[0]);
        $keys->finish($this->device->response($keys,['intent'=>'reauth']+$id),$browser);
        $keys->manage('passkeyRevoke',$id+['id'=>$list[0]['id']]);
        self::assertFalse($this->db->fetchOne('SELECT confirmed IS TRUE FROM installation_owner'));
        $keys = $this->keys('visitor');
        $p = $this->device->response($keys,['intent'=>'login']);
        $this->refuse(403,fn()=>$keys->finish($p,$browser));
    }

    public function testPolicyAppliesAtStartAndFinishAndProtectsLastSignInMethod(): void
    {
        $browser = $this->device->browser;
        $signup = ['intent'=>'signup'];
        $this->refuse(403,fn()=>$this->keys('guest')->begin($signup,$browser));
        $this->configure('off');
        $this->refuse(403,fn()=>$this->keys('guest')->begin(['intent'=>'login'],$browser));
        $this->refuse(403,fn()=>$this->keys('verified')->begin(['identity'=>$this->owner,'intent'=>'add'],$browser));
        $this->configure('signup');
        $p = $this->device->response($this->keys('guest'),$signup);
        $this->configure('login');
        $this->refuse(403,fn()=>$this->keys('guest')->finish($p,$browser));
        $this->refuse(403,fn()=>$this->keys('guest')->begin($signup,$browser));
        $this->configure('signup');
        $keys = $this->keys('new');
        $user = $keys->finish($this->device->response($keys,$signup),$browser)['user'];
        $this->refuse(409,fn()=>$this->configure('off'));
        $this->configure('login');
        $rows = (new InstallationRights($this->db))->manage(['identity'=>$this->owner],false);
        $visible = array_column($rows['users'],null,'id');
        self::assertSame(['id'=>$user['id'],'login'=>null],$visible[$user['id']]);
        $keys = $this->keys('verified');
        $enroll = $this->device->response($keys,['intent'=>'add','identity'=>$this->owner]);
        $this->refuse(409,fn()=>$keys->finish($enroll,$browser));
        self::assertFalse($this->accounts->current([])['passkey']);
    }

    public function testOnlyCurrentAccountKeyCanAuthorizeDeletionInBothPhpAndPostgres(): void
    {
        $this->configure('signup');
        $db = $this->db;
        $db->executeStatement("UPDATE installation_rights SET create_mode='all'");
        $other = new PasskeyFixture();
        $signup = ['intent'=>'signup'];
        $keys = $this->keys('first');
        $otherUser = $keys->finish($other->response($keys,$signup),$other->browser)['user'];
        $keys = $this->keys('second');
        $p = $this->device->response($keys,$signup+['firstBook'=>['name'=>'Дом','profile'=>'Ира']]);
        $created = $keys->finish($p,$this->device->browser);
        $id = $created['user']['id'];
        $request = ['identity'=>$id,'access'=>$this->budgets->viewer([])['access_id']];
        $db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
            SELECT current_setting('drengi.book'),'expense-'||i,'2026-01-01','2026-01-01Z','UTC',
                'expense','cash','food','eur',-10,'','{}','me' FROM generate_series(1,21) i");
        $delete = fn(array $data=[])=>$this->budgets->deleteBook($request+$data,$this->accounts,'test');
        $auth = ['identity'=>$id,'intent'=>'reauth'];
        $this->refuse(401,fn()=>$keys->begin(['identity'=>$otherUser['id']]+$auth,$this->device->browser));
        $wrong = $other->response($keys,$auth);
        $this->refuse(403,fn()=>$keys->finish($wrong,$other->browser));
        self::assertSame('reauth',$this->refuse(403,$delete)->fields['step']);
        self::assertFalse($db->fetchOne('SELECT delete_book()'));
        $keys->finish($this->device->response($keys,$auth),$this->device->browser);
        $review = $delete();
        self::assertTrue($review['sensitive']);
        $this->refuse(422,fn()=>$delete(['confirm'=>$review['confirm']]));
        self::assertTrue($delete(['confirm'=>$review['confirm'],'allData'=>true])['deleted']);
    }

    public function testRevokedInvitationDoesNotLeaveAnAccountOrCredential(): void
    {
        $db = $this->db;
        $before = $db->fetchOne('SELECT count(*) FROM app_users');
        $invite = Database::inBook($db,'personal',fn()=>$this->budgets->invite([]),true,'me');
        $p = $this->device->response($this->keys('guest'),['intent'=>'signup','token'=>$invite['token']]);
        $this->keys('verified');
        Database::inBook($db,'personal',fn()=>$this->budgets->revoke($invite),true,'me');
        $this->refuse(410,fn()=>$this->keys('guest')->finish($p+['profile'=>'Гость'],$this->device->browser));
        self::assertSame($before,$db->fetchOne('SELECT count(*) FROM app_users'));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM passkeys'));
    }

    public function testBothInvitationKindsAreSingleUseAndRespectIssuersRights(): void
    {
        $grant = ['canCreateBook'=>true,'canInviteUser'=>false];
        $links = new InstallationInvites($this->db);
        $invite = $links->manage('createInstallationInvite',$grant);
        $budget = Database::inBook($this->db,'personal',fn()=>$this->budgets->invite(['profile'=>'Ира']),true,'me');
        foreach (['installation'=>$invite,'budget'=>$budget] as $kind=>$link) {
            $keys = $this->keys('guest-'.$kind);
            $device = new PasskeyFixture();
            $input = ['intent'=>'signup','token'=>$link['token']];
            $p = $device->response($keys,$input);
            // A token submitted at finish cannot replace the invitation bound to the challenge.
            $p['token'] = 'i_'.bin2hex(random_bytes(32));
            $result = $keys->finish($p+['firstBook'=>['name'=>'Лишний','profile'=>'Автор']],$device->browser);
            self::assertNull($result['user']['login']);
            if ($kind==='installation') {
                self::assertSame([],$result['books']);
                self::assertTrue($result['user']['canCreateBook']);
                self::assertFalse($result['user']['canInviteUser']);
            } else {
                self::assertSame('personal',$result['book']);
                self::assertSame('Ира',$result['books'][0]['profile']);
            }
            $this->refuse(410,fn()=>$this->keys('again')->begin($input,$device->browser));
        }
    }
}

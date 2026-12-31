<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,BookArchive,Budgets,Database,Editor,Installation,Problem,Reports,TransactionImport};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class InstallationTest extends TestCase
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

    public function testOnlyOwnersCurrentAppVerificationUnlocksAggregates(): void
    {
        $db = $this->db;
        $db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture' WHERE launcher");
        $db->executeStatement(<<<'SQL'
            INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT s.digest,u.id,now()+interval '1 day',now()+s.ttl,s.method
            FROM app_users u JOIN (VALUES
                ('owner',true,'app',interval '10 minutes'),
                ('other',false,'app',interval '10 minutes'),
                ('backup',true,'recovery',interval '10 minutes'),
                ('expired',true,'app',interval '-1 second')
            ) s(digest,launcher,method,ttl) ON u.launcher=s.launcher
            SQL);
        $owner = new Accounts($db,'owner');
        self::assertTrue($owner->overview()['user']['installationOwner']);
        self::assertFalse($db->fetchOne('SELECT 1 FROM installation_stats'));
        self::assertFalse($db->fetchOne('SELECT 1 FROM installation_activity'));
        self::assertFalse($db->fetchOne("SELECT has_table_privilege(current_user,'installation_events','SELECT')"));
        $db->executeStatement("UPDATE app_users SET otp_secret='fixture',otp_step=1");
        $stats = $db->fetchAssociative('SELECT * FROM installation_stats CROSS JOIN installation_activity');
        self::assertSame(2,$stats['users']);
        self::assertSame(2,$stats['books']);
        self::assertSame(391,$stats['operations']); // Neither openings nor the second line of a transfer count.
        self::assertGreaterThan(0,$stats['bytes']);
        self::assertSame([],array_filter($stats,static fn($value)=>!is_int($value)));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM books'));
        self::assertCount(1,$owner->overview()['books']);
        foreach (['other','backup','expired'] as $digest) {
            $user = (new Accounts($db,$digest))->overview()['user'];
            self::assertSame($digest!=='other',$user['installationOwner']);
            self::assertFalse($db->fetchOne('SELECT 1 FROM installation_stats'));
            self::assertFalse($db->fetchOne('SELECT 1 FROM installation_activity'));
        }
    }

    private function confirmOwner(): void
    {
        $this->db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture',
            otp_secret='fixture',otp_step=1 WHERE launcher");
        $this->db->executeStatement("INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT 'owner',id,now()+interval '1 day',now()+interval '10 minutes','app' FROM app_users WHERE launcher");
        new Accounts($this->db,'owner');
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true),set_config('drengi.member','me',true)");
    }

    private function denied(int $status,Closure $request): void
    {
        try {
            $request();
            self::fail('Unexpected installation access');
        } catch (Problem $e) {
            self::assertSame($status,$e->getCode(),$e->getMessage());
        }
    }

    public function testDirectoryAndUnlinkRequireTheVerifiedOwnerAndCurrentBinding(): void
    {
        $this->confirmOwner();
        $db = $this->db;
        $owner = new Accounts($db,'owner');
        $identity = $owner->current([])['id'];
        $panel = new Installation($db);
        $call = fn($action,$data=[])=>$panel->manage($action,['identity'=>$identity]+$data,$owner);
        $id = $db->fetchOne("UPDATE app_users SET telegram_sub='fixture-subject',telegram_profile=?
            WHERE login='fixture' RETURNING id",[json_encode(['name'=>'Лёна','username'=>'Test_User','id'=>1234])]);
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires) VALUES ('one',?,now()+interval '1 day'),
            ('two',?,now()+interval '1 day')",[$id,$id]);
        $member = new Accounts($db,'one');
        $books = $member->overview()['books'];
        $this->denied(403,fn()=>$panel->manage('installationUsers',['identity'=>$id],$member));
        $this->denied(403,fn()=>$panel->manage('installationUnlinkTelegram',['identity'=>$id,'id'=>$identity],$member));
        new Accounts($db,'owner');
        $db->fetchOne("SELECT create_service_account('Robot','robot')");
        self::assertSame(2,$call('installationUsers')['total']);
        $this->denied(422,fn()=>$call('installationUnlinkTelegram',['id'=>$identity]));
        foreach (['@test_user','1234','лЕна','fix',$id] as $search) {
            $list = $call('installationUsers',['search'=>$search,'telegram'=>true]);
            self::assertSame(1,$list['total']);
            $person = $list['users'][0];
            self::assertSame($id,$person['id']);
            self::assertTrue($person['canUnlink']);
            self::assertSame(2,$person['sessions']);
        }
        self::assertSame(['id','login','created','sessions','telegram','otp','passwordReset','passkey',
            'canUnlink','telegramProfile','version'],array_keys($person));
        $data = ['id'=>$id,'version'=>$person['version']];
        $db->executeStatement("UPDATE app_users SET telegram_sub='other-subject' WHERE id=?",[$id]);
        $this->denied(409,fn()=>$call('installationUnlinkTelegram',$data));
        self::assertSame(2,$db->fetchOne('SELECT count(*) FROM sessions WHERE user_id=?',[$id]));
        $data['version'] = $call('installationUsers',['search'=>$id])['users'][0]['version'];
        new Accounts($db,'one');
        $db->executeStatement('INSERT INTO telegram_links(user_id,bot_id,chat_id) VALUES (?,100,1234)',[$id]);
        new Accounts($db,'owner');
        self::assertTrue($call('installationUnlinkTelegram',$data)['ok']);
        $this->denied(409,fn()=>$call('installationUnlinkTelegram',$data));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM sessions WHERE user_id=?',[$id]));
        self::assertTrue($db->fetchOne('SELECT telegram_sub IS NULL AND telegram_profile IS NULL FROM app_users WHERE id=?',[$id]));
        self::assertSame($identity,$owner->current([])['id']);
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires) VALUES ('fresh',?,now()+interval '1 day')",[$id]);
        self::assertSame($books,(new Accounts($db,'fresh'))->overview()['books']);
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM telegram_links WHERE user_id=?',[$id]));
    }

    public function testDirectoryPagesAndFilters(): void
    {
        $this->confirmOwner();
        $owner = new Accounts($this->db,'owner');
        $identity = $owner->current([])['id'];
        $panel = new Installation($this->db);
        $list = fn($data)=>$panel->manage('installationUsers',['identity'=>$identity]+$data,$owner);
        $this->db->executeStatement("INSERT INTO app_users(login,password_hash)
            SELECT 'test-user-'||n,'fixture' FROM generate_series(1,61) n");
        $page = $list(['search'=>'test-user']);
        self::assertSame(61,$page['total']);
        self::assertCount(60,$page['users']);
        $last = $list(['search'=>'test-user','offset'=>60]);
        self::assertCount(1,$last['users']);
        self::assertNotContains($last['users'][0]['id'],array_column($page['users'],'id'));
        self::assertSame(0,$list(['search'=>'test-user','telegram'=>true])['total']);
        foreach ([['search'=>[]],['search'=>"\0"],['telegram'=>'false'],['offset'=>-1]] as $bad) {
            $this->denied(422,fn()=>$list($bad));
        }
    }

    public function testTelegramNeedsAUsableBackupAndFreshConfirmation(): void
    {
        $this->confirmOwner();
        $db = $this->db;
        $owner = new Accounts($db,'owner');
        $identity = $owner->current([])['id'];
        $panel = new Installation($db);
        $id = $db->fetchOne("INSERT INTO app_users(telegram_sub) VALUES ('only-telegram') RETURNING id");
        $db->executeStatement("UPDATE app_users SET otp_secret='fixture',otp_step=1 WHERE id=?",[$id]);
        $person = fn()=>$panel->manage('installationUsers',['identity'=>$identity,'search'=>$id],$owner)['users'][0];
        $unlink = fn($version)=>$panel->manage('installationUnlinkTelegram',['identity'=>$identity,'id'=>$id,'version'=>$version],$owner);
        self::assertFalse($person()['canUnlink']);
        $this->denied(409,fn()=>$unlink('unavailable'));
        $handle = $db->fetchOne('UPDATE app_users SET passkey_handle=gen_random_uuid() WHERE id=? RETURNING passkey_handle',[$id]);
        $db->executeStatement("INSERT INTO passkeys(credential,handle,name,record) VALUES ('fixture',?,'Ключ','{}')",[$handle]);
        $before = getenv('DRENGI_ORIGIN');
        try {
            putenv('DRENGI_ORIGIN=https://drengi.example.com');
            $db->executeStatement("UPDATE installation_telegram SET passkeys='login'");
            $version = $person()['version'];
            $db->executeStatement("UPDATE installation_telegram SET passkeys='off'");
            self::assertFalse($person()['canUnlink']);
            $this->denied(409,fn()=>$unlink($version));
            $db->executeStatement("UPDATE installation_telegram SET passkeys='login'");
            self::assertTrue($unlink($person()['version'])['ok']);
            self::assertTrue($db->fetchOne('SELECT passkey_handle=? AND telegram_sub IS NULL FROM app_users WHERE id=?',[$handle,$id]));
        } finally {
            putenv($before===false?'DRENGI_ORIGIN':'DRENGI_ORIGIN='.$before);
        }
        $db->executeStatement("UPDATE app_users SET password_hash=?,telegram_sub='reset' WHERE login='fixture'",[Accounts::DISABLED_PASSWORD]);
        $blocked = $panel->manage('installationUsers',['identity'=>$identity,'search'=>'fixture'],$owner)['users'][0];
        self::assertTrue($blocked['passwordReset']);
        self::assertFalse($blocked['canUnlink']);
        $db->executeStatement("DELETE FROM sessions WHERE digest='owner'");
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires) VALUES ('owner',?,now()+interval '1 day')",[$identity]);
        $this->denied(403,$person);
        $this->denied(403,fn()=>$unlink($version));
    }

    public function testNewBookCatalogBelongsToThatBook(): void
    {
        $this->confirmOwner();
        $db = $this->db;
        $budgets = new Budgets($db);
        $book = $budgets->create(['name'=>'Дом','profile'=>'Автор','main'=>'usdt'])['book'];
        $other = $budgets->create(['name'=>'Ещё','profile'=>'Автор','firstAccount'=>'Карточка','timezone'=>'UTC'],true)['book'];
        $ids = Database::inBook($db,$book,static function ($db) {
            $data = (new Reports($db,'UTC'))->catalog();
            self::assertSame(['USDT','EUR','USD','RUB','BTC'],array_column($data['assets'],'code'));
            self::assertSame('token:usdt',$data['assets'][0]['instrument']);
            self::assertSame(6,$data['assets'][0]['scale']);
            self::assertSame(0,$db->fetchOne('SELECT count(*) FROM entries'));
            self::assertTrue($db->fetchOne("SELECT preferences->'zeros'='true' FROM book_members"));
            $byId = array_column($data['objects'],null,'id');
            self::assertSame('Банковское обслуживание',$byId[$byId[$data['book']['fee_category']]['parent']]['name']);
            self::assertSame('Еда',$byId[$byId['food']['parent']]['name']);
            self::assertSame(['fiat'],$byId['cash']['allowed']);
            self::assertCount(14,array_unique($data['icons']));
            foreach (['cash','card','stash','crypto','wallet_btc','wallet_usdt'] as $id) {
                self::assertArrayHasKey($byId[$id]['icon'],$data['icons']);
            }
            foreach (['btc','usdt'] as $asset) {
                $wallet = $byId['wallet_'.$asset];
                self::assertSame(['crypto',$asset,[$asset]],[$wallet['parent'],$wallet['preferred'],$wallet['allowed']]);
            }
            self::assertSame(['Пёс','Кошка'],$db->fetchFirstColumn("SELECT c.name FROM objects c JOIN objects p
                ON p.id=c.parent WHERE p.name='Питомцы' AND p.kind='tag' ORDER BY c.position"));
            self::assertSame(10,$db->fetchOne("SELECT count(*) FROM objects WHERE kind='source' AND NOT is_default"));
            $free = array_diff_key($data['icons'],array_flip(array_filter(array_column($byId,'icon'))));
            Drengi\Icons::edit($db,['remove'=>array_key_first($free)]);
            self::assertSame(13,$db->fetchOne('SELECT count(*) FROM icons'));
            return array_keys($data['icons']);
        },true,'me');
        Database::inBook($db,$other,static function ($db) use ($ids) {
            self::assertSame(['Карточка','Наличные','Заначка'],$db->fetchFirstColumn(
                "SELECT name FROM objects WHERE kind='account' AND parent IS NULL ORDER BY position"));
            $icons = $db->fetchFirstColumn('SELECT id FROM icons');
            self::assertCount(14,$icons);
            self::assertSame([],array_intersect($ids,$icons));
        },true,'me');
    }

    public function testStandardBuildHasNoResourcePolicy(): void
    {
        $this->confirmOwner();
        $accounts = new Accounts($this->db,'owner');
        $budgets = new Budgets($this->db);
        $before = count($accounts->overview()['books']);
        for ($i=1; $i<=4; ++$i) $budgets->create(['name'=>"Проект $i",'profile'=>'Владелец']);
        $overview = $accounts->overview();
        self::assertCount($before+4,$overview['books']);
        self::assertArrayNotHasKey('bookQuota',$overview['user']);
        $this->expectException(Drengi\Problem::class);
        $this->expectExceptionCode(404);
        Drengi\ResourcePolicy::required();
    }

    public function testActivityUsesLocalWritesAndCountsEachBookOnce(): void
    {
        $this->confirmOwner();
        $db=$this->db;
        $db->fetchOne("SELECT create_service_account('Robot','robot')");
        $db->executeStatement("UPDATE books SET first_operation_at='-infinity',last_operation_at=now()-interval '8 days'");
        $db->fetchOne("SELECT set_config('drengi.book','other',true)");
        $db->executeStatement("UPDATE books SET first_operation_at=now()-interval '25 hours',last_operation_at=now()-interval '25 hours'");
        $db->fetchOne("SELECT set_config('drengi.book','personal',true)");
        $stats=$db->fetchAssociative('SELECT * FROM installation_activity');
        self::assertSame(1,$stats['newUsersDay']); // Fixture user only. Neither a service nor the pre-existing launcher.
        self::assertSame(2,$stats['newBooksWeek']);
        self::assertSame(0,$stats['activeBooksDay']);
        self::assertSame(1,$stats['activeBooksWeek']);
        self::assertSame(1,$stats['startedBooksWeek']);
        $editor=new Editor($db,'UTC');
        $request=fn()=>$db->fetchOne('SELECT gen_random_uuid()');
        $account=$editor->run('add',['kind'=>'account','name'=>'Wallet','request'=>$request()])['op'];
        $editor->run('saveOpenings',['account'=>$account,'request'=>$request(),'revision'=>(new Reports($db,'UTC'))->version(),
            'rows'=>[['asset'=>'eur','scale'=>2,'minor'=>'100']]]);
        self::assertSame($stats,$db->fetchAssociative('SELECT * FROM installation_activity'));
        $line=['kind'=>'expense','when'=>'2012-01-01 12:00:00','asset'=>'eur','minor'=>'-25','account'=>$account,'ref'=>'food'];
        $save=['lines'=>[$line],'request'=>$request()];
        $editor->run('save',$save);
        $editor->run('save',['request'=>$request()]+$save);
        self::assertSame([1,2,0,1],$db->fetchNumeric('SELECT "activeBooksDay","activeBooksWeek",
            "startedBooksDay","startedBooksWeek" FROM installation_activity'));
        $last=$db->fetchOne('SELECT last_operation_at FROM books');
        self::assertTrue($editor->run('save',$save)['replayed']);
        self::assertSame($last,$db->fetchOne('SELECT last_operation_at FROM books'));
        (new Budgets($db))->create(['name'=>'New','profile'=>'Owner']);
        $editor->run('save',['request'=>$request(),'lines'=>[['ref'=>'uncategorized','account'=>'cash']+$line]]);
        self::assertSame([3,2,1],$db->fetchNumeric('SELECT "newBooksDay","activeBooksDay","startedBooksDay" FROM installation_activity'));
    }

    public function testSuccessfulImportsCountFilesAndIgnoreHistoryDatesAndRetries(): void
    {
        $this->confirmOwner();
        $db=$this->db;
        $path=tempnam(sys_get_temp_dir(),'activity-');
        $counts=fn()=>$db->fetchNumeric('SELECT "importsDay","importsWeek","activeBooksDay","startedBooksWeek" FROM installation_activity');
        try {
            file_put_contents($path,"Дата;Сумма;Валюта;Счёт;Категория\n2012-01-01;-5;EUR;Наличные;Продукты\n2012-01-02;-4;EUR;Наличные;Продукты");
            $file=new UploadedFile($path,'sample.csv',test:true);
            $import=new TransactionImport($db,'UTC',(new Budgets($db))->viewer([]),'owner');
            $preview=$import->run($file,[]);
            self::assertSame([0,0,0,0],$counts());
            $save=['request'=>$db->fetchOne('SELECT gen_random_uuid()'),'selected'=>'[1,2]','confirm'=>$preview['confirm']];
            self::assertSame(2,$import->run($file,$save)['added']);
            self::assertTrue($import->run($file,$save)['replayed']);
            self::assertSame([1,1,1,1],$counts());
            $archive=new BookArchive($db);
            file_put_contents($path,$archive->export());
            $file=new UploadedFile($path,'copy.drengi',test:true);
            $db->beginTransaction();
            $preview=$archive->import($file,[],'owner');
            self::assertSame([1,1,1,1],$counts());
            $db->rollBack(); // Discard the preview's temporary tables.
            $db->beginTransaction();
            $archive->import($file,['destination'=>'new','confirm'=>$preview['createConfirm'],'name'=>'Copy','profile'=>'Owner'],'owner');
            self::assertSame([2,2,2,2],$counts());
            $db->rollBack();
            self::assertSame([1,1,1,1],$counts());
            $archive->import($file,['confirm'=>$preview['confirm']],'owner');
            self::assertSame([2,2,1,1],$counts()); // Replacing the original book does not start another one.
        } finally {
            unlink($path);
        }
    }
}

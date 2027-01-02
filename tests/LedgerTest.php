<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts, Api, ApiTransaction, Budgets, BulkEdit, Clock, Database, Editor, Icons, OperationLinks, Problem, Rates, Reports, Selection};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class LedgerTest extends TestCase
{
    private Connection $db;
    private Reports $read;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test', $this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true)");
        $this->read = new Reports($this->db, 'Europe/Berlin');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
    }

    private function line(string $account='bank',string $minor='-7500',string $asset='eur',string $kind='expense',
                          ?string $ref='food'): array
    {
        return compact('account','minor','asset','kind','ref') + ['when'=>'2020-02-29 16:23:05','tags'=>['t1']];
    }

    private function write(array $q, string $cmd='save'): array
    {
        $request = 'ab479470-6baa-4607-851c-'.bin2hex(random_bytes(6));
        return (new Editor($this->db,'Europe/Berlin'))->run($cmd,$q + compact('request'));
    }

    private function reject(array $q, int $status=422, string $cmd='save'): Problem
    {
        try {
            $this->write($q,$cmd);
            self::fail('Запрос прошёл неожиданно');
        } catch (Problem $p) {
            self::assertSame($status,$p->getCode(),$p->getMessage());
            return $p;
        }
    }

    public function testTransactionLinksAreScopedToAWholeOperationAndFollowChanges(): void
    {
        $a=$this->write(['lines'=>[$this->line(),$this->line()]]);
        $url=$this->read->operation($a['op'],false)['links']['web'];
        self::assertMatchesRegularExpression('~^#t/[\w-]+/[\w-]{12}/'.$a['op'].'$~',substr($url,strpos($url,'#')));
        self::assertNull(parse_url($url,PHP_URL_QUERY));
        $foreign=str_replace('127.0.0.1','other.invalid',$url);
        $b=$this->write(['lines'=>[$this->line()+['note'=>"До  еды $url после"],$this->line()+['note'=>"$foreign $url"]]]);
        $tx=$this->read->operation($b['op'],false);
        self::assertSame(['До  еды после',''],array_column($tx['lines'],'note'));
        self::assertSame([$foreign],array_column($tx['externalLinks'],'url'));
        self::assertSame([$a['op']],array_column($tx['related'],'transactionId'));
        self::assertSame('-15000',$tx['related'][0]['minor']);
        self::assertFalse($tx['related'][0]['incoming']);
        self::assertTrue($this->read->operation($a['op'])['related'][0]['incoming']);
        $this->reject(['related'=>[$url],'lines'=>[$this->line()]]+$a);
        $this->reject(['related'=>[$url.'x'],'lines'=>[$this->line()]]);
        $this->reject(['related'=>[$foreign],'lines'=>[$this->line()]]);
        $this->write(['lines'=>[['when'=>'2025-04-01 00:30:00']+$this->line()]]+$a);
        $utc=(new Reports($this->db,'UTC'))->operation($a['op'],false,true);
        self::assertSame($url,$utc['links']['web']);
        self::assertSame('2025-03-31',$utc['journal']['day']);
        self::assertSame('2025-04-01 00:30:00',$this->read->operation($b['op'])['related'][0]['when']);
        $b=$this->write(['lines'=>[$this->line()]]+$b);
        self::assertCount(1,$this->read->operation($b['op'])['related']);
        $b=$this->write(['lines'=>[$this->line()],'related'=>[]]+$b);
        self::assertCount(1,$this->read->operation($b['op'])['related']);
        $c=$this->write(['lines'=>[$this->line()]]);
        $second=$this->read->operation($c['op'])['links']['web'];
        $b=$this->write(['lines'=>[$this->line()],'related'=>[$second]]+$b);
        $b=$this->write(['lines'=>[$this->line()],'removeRelated'=>[$url]]+$b);
        self::assertSame([],$this->read->operation($a['op'])['related']);
        self::assertSame([$c['op']],array_column($this->read->operation($b['op'])['related'],'transactionId'));
        $b=$this->write(['lines'=>[$this->line()],'related'=>[$url]]+$b);
        $this->write($b+['reason'=>'Duplicate'],'void');
        self::assertSame([],$this->read->operation($a['op'])['related']);
    }

    public function testNamedWebLinksSurviveEditsUntilExplicitRemoval(): void
    {
        $url='https://example.com/tx/a(b)?a=2&b=3#details';
        $line=$this->line()+['note'=>"Заказ $url"];
        $a=$this->write(['lines'=>[$line,$this->line()+['note'=>"$url https://пример.рф/чек"]]]);
        $detail=fn()=>$this->read->operation($a['op'],false);
        $tx=$detail();
        self::assertSame(['Заказ',''],array_column($tx['lines'],'note'));
        self::assertSame([$url,'https://xn--e1afmkfd.xn--p1ai/%D1%87%D0%B5%D0%BA'],array_column($tx['externalLinks'],'url'));
        $named=[['url'=>$url,'title'=>'В обозревателе']];
        $b=$this->write(['lines'=>[],'externalLinks'=>$named]+$a);
        self::assertSame($tx['lines'],$detail()['lines']);
        self::assertSame($named[0],$detail()['externalLinks'][0]);
        $this->reject(['lines'=>[],'removeExternalLinks'=>[$url]]+$a,409);
        $this->reject(['lines'=>[$line],'removeExternalLinks'=>[$url]]+$b);
        $c=$this->write(['lines'=>[$line],'externalLinks'=>[]]+$b);
        self::assertSame($named[0],$detail()['externalLinks'][0]);
        $d=$this->write(['lines'=>[],'removeExternalLinks'=>[$url]]+$c);
        self::assertCount(1,$detail()['externalLinks']);
        $changes=$this->read->history(['op'=>$a['op']])['changes'];
        self::assertSame('В обозревателе',$changes[0]['prior'][0]->externalLinks[0]->title);
        $this->write(['reason'=>'Тест']+$d,'void');
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM operation_urls WHERE op=?',[$a['op']]));
    }

    public function testLinkSearchUsesCurrentAttachmentsOncePerOperationAndPreservesBalances(): void
    {
        $day=['from'=>'2020-02-29','to'=>'2020-02-29'];
        $q=$day+['account'=>'bank','target'=>'eur'];
        $url='https://пример.рф/чек';
        $this->write(['lines'=>[['when'=>'2020-02-29 12:00:00']+$this->line()]]);
        $pair=$this->write(['lines'=>[$this->line(),$this->line('bank','-2500')],'externalLinks'=>[
            ['url'=>$url,'title'=>'Платёж №1'],['url'=>'https://example.org/tx/ab_12','title'=>'Платёж №2']]]);
        $search=fn(string $text)=>$this->read->journal($day+compact('text'));
        $page=$search('ПЛАТЕЖ');
        self::assertSame(1,$page['total']);
        self::assertCount(2,$page['ops'][0]);
        self::assertSame('10000',$page['totals'][0]['outgoing']);
        self::assertSame('10000',$this->read->summary($day+['text'=>'платёж'])[0]['expense']);
        self::assertSame(0,$search('ab%12')['total']);
        self::assertSame(0,$search('title')['total']);
        $full=$this->read->statement($q);
        $found=$this->read->statement($q+['text'=>$url]);
        self::assertSame(2,$found['total']);
        self::assertSame($full['totals'],$found['totals']);
        self::assertSame($full['valuation'],$found['valuation']);
        self::assertSame($full['rows'][0]['running'],$found['rows'][0]['running']);
        $this->write($pair+['lines'=>[],'externalLinks'=>[['url'=>$url,'title'=>'Касса']]]);
        self::assertSame(0,$search('Платёж №1')['total']);
        self::assertSame(1,$search('Касса')['total']);
    }

    public function testWebLinksPreserveSurroundingTextAndBalancedUrlPunctuation(): void
    {
        $links=new OperationLinks($this->db,'UTC');
        $url='https://example.org/a(b)';
        $text='Чай  и кофе ('.$url.') после обеда «'.$url.'».';
        $preview=$links->preview($text,'');
        self::assertSame('Чай  и кофе после обеда.',$preview['note']);
        self::assertSame([['url'=>$url,'title'=>'']],$preview['externalLinks']);
        self::assertSame('Кофе, оплачен картой',$links->preview("Кофе $url, оплачен картой",'')['note']);
    }

    public function testUnsafeWebLinksCannotBecomeAttachments(): void
    {
        $base=['lines'=>[$this->line()]];
        foreach (['javascript:alert(1)','data:text/plain,abc','//example.com','file:///tmp/a','http://u:p@example.com',
            "https://example.com\n/","https://example.com\\@evil.example","https://exa mple.org",null,[]] as $url) {
            $this->reject($base+['externalLinks'=>[compact('url')]]);
        }
        $this->reject($base+['externalLinks'=>[['url'=>'https://example.org','title'=>str_repeat('я',161)]]]);
        $this->reject($base+['externalLinks'=>array_fill(0,33,['url'=>'https://example.org'])]);
    }

    public function testTransactionLinkSeeksTheCorrectJournalPage(): void
    {
        $a=$this->write(['lines'=>[$this->line(),$this->line()]]);
        for ($i=0;$i<61;$i++) $this->write(['lines'=>[$this->line()]]);
        $page=$this->read->operation($a['op'],false,true)['journal'];
        self::assertSame(60,$page['offset']);
        $journal=$this->read->journal(['from'=>$page['day'],'to'=>$page['day'],'offset'=>$page['offset']]);
        self::assertSame($a['op'],$journal['ops'][1][0]['op']);
    }

    public function testDraftChecksPostingRulesWithoutWritingOrBypassingAccountLimits(): void
    {
        $editor = new Editor($this->db,'Europe/Berlin');
        $before = $this->read->version();
        $editor->preview(['lines'=>[$this->line()]]);
        self::assertSame($before,$this->read->version());
        $this->expectExceptionMessage('Валюта вне списка счёта');
        $editor->preview(['lines'=>[$this->line('cash','-1','btc')],'once'=>true]);
    }

    public function testAdminCanInspectAndRevokeButNotIssueAnotherMembersKey(): void
    {
        $db = $this->db;
        $insert = "INSERT INTO api_keys(book,member,name,digest) VALUES ('personal','u2','Отчёт','fixture')";
        self::assertFalse($db->fetchOne("SELECT has_column_privilege(current_user,'api_keys','last_used_at','UPDATE')"));
        self::assertFalse($db->fetchOne("SELECT has_column_privilege(current_user,'api_keys','tracked_since','UPDATE')"));
        $db->fetchOne("SELECT set_config('drengi.member','u2',true)");
        $db->executeStatement($insert);
        $db->fetchOne("SELECT set_config('drengi.member','me',true)");
        self::assertSame('Отчёт',$db->fetchOne("SELECT name FROM api_keys WHERE member='u2'"));
        self::assertSame(1,$db->executeStatement("DELETE FROM api_keys WHERE member='u2'"));
        try {
            $db->executeStatement($insert);
            self::fail('Администратор выпустил ключ за участника');
        } catch (Doctrine\DBAL\Exception\DriverException $e) {
            self::assertSame('42501',$e->getSQLState());
        }
    }

    public function testLoginLimitIsSharedAcrossDevicesAndLoginCase(): void
    {
        $accounts = new Accounts($this->db,'','192.0.2.1');
        for ($i=0; $i<10; $i++) $accounts->limit(['login'=>'TestMember']);
        $accounts->limit(['login'=>'SomeoneElse']);
        $this->expectException(Problem::class);
        $this->expectExceptionCode(429);
        (new Accounts($this->db,'','192.0.2.2'))->limit(['login'=>'testmember']);
    }

    public function testConcurrentPasswordWorkAcrossConnections(): void
    {
        // Keep registration transactions open so the test does not depend on Argon2 timing.
        $pending = [];
        $hold = static function (string $ip) use (&$pending): void {
            $pending[] = $db = Database::open();
            $db->beginTransaction();
            (new Accounts($db,'',$ip))->credentials(['login'=>'pending'.count($pending),'password'=>bin2hex(random_bytes(16))],null);
        };
        $signIn = static function (string $ip): int {
            $origin = 'http://127.0.0.1:'.(getenv('DRENGI_PORT') ?: '43187');
            $request = Request::create($origin.'/api/signIn','POST',server:[
                'REMOTE_ADDR'=>$ip,'HTTP_ORIGIN'=>$origin,'HTTP_X_DRENGI'=>'1','CONTENT_TYPE'=>'application/json',
            ],content:'{"login":"missing-user","password":"incorrect"}');
            return (new Api())->call($request,'signIn')->getStatusCode();
        };
        try {
            $hold('192.0.2.1');
            $hold('192.0.2.1');
            self::assertSame(429,$signIn('192.0.2.1'));
            self::assertSame(401,$signIn('192.0.2.2'));
            $hold('192.0.2.2');
            $hold('192.0.2.2');
            self::assertSame(429,$signIn('192.0.2.3'));
            array_pop($pending)->rollBack();
            self::assertSame(401,$signIn('192.0.2.2'));
            self::assertSame(401,$signIn('192.0.2.3'));
        } finally {
            foreach ($pending as $db) $db->rollBack();
        }
    }

    public function testExpiredInvitationCannotBeOpened(): void
    {
        $this->db->fetchOne("SELECT set_config('drengi.member','me',true)");
        $token = bin2hex(random_bytes(32));
        $this->db->executeStatement("INSERT INTO book_invitations(book,digest,issuer,expires)
            VALUES ('personal',?,'me',now()-interval '1 second')",[hash('sha256',$token)]);
        $this->expectException(Problem::class);
        $this->expectExceptionCode(410);
        (new Budgets($this->db))->preview(compact('token'));
    }

    public function testEmptyDayPreviewsSixCompleteOperationsWithoutChangingItsTotals(): void
    {
        $yesterday=substr($this->read->lines('transfer1')[0]['when'],0,10);
        $today=(new DateTimeImmutable($yesterday))->modify('+1 day')->format('Y-m-d');
        $query=['from'=>$today,'to'=>$today,'nearby'=>true];
        $empty=$this->read->journal($query);
        self::assertArrayNotHasKey('recent',$empty);
        $preview=$this->read->journal($query+['recent'=>true]);
        $previous=$this->read->journal(['from'=>$yesterday,'to'=>$yesterday]);
        self::assertSame(array_slice($previous['ops'],0,6),$preview['recent']);
        self::assertCount(2,$preview['recent'][0]);
        unset($preview['recent']);
        self::assertSame($empty,$preview);
    }

    public function testReceiptIsARevisionAndReplayIdempotent(): void
    {
        $q = ['lines'=>[$this->line()],'request'=>'b0cd6a00-54bf-485e-ad63-735757d7e010'];
        $saved = $this->write($q);
        $key = $saved['op'];
        self::assertTrue($this->write($q)['replayed']);
        $this->reject(['lines'=>[$this->line('cash')]] + $q,409);
        $before = Reports::balances($this->db,'2020-03-01','Europe/Berlin');
        $old = $this->read->lines($key)[0];
        $row = ['minor'=>'-5000','note'=>'МОЛОКО <svg onload=1>']+$old;
        $update = ['lines'=>[$row,$this->line('bank','-2000','eur','expense','home'),
                             $this->line('bank','-500','eur','expense','hobby')]] + $saved;
        $second = $this->write($update);
        $this->reject($update,409);
        self::assertEqualsCanonicalizing($before,Reports::balances($this->db,'2020-03-01','Europe/Berlin'));
        $period = ['from'=>'2020-02-29','to'=>'2020-02-29'];
        $page = $this->read->journal($period+['text'=>'молоко','tag'=>'t1']);
        self::assertCount(1,$page['ops']);
        self::assertCount(3,$page['ops'][0]);
        self::assertSame('5000',$page['totals'][0]['outgoing']);
        $this->reject($second,422,'void');
        $this->write($second+['reason'=>'Дубль'],'void');
        self::assertCount(0,$this->read->lines($key));
        self::assertSame(3,$this->read->history(['op'=>$key])['changeCount']);
    }

    public function testConversionKeepsArchiveIdentityAndAnnotationsWithoutDuplicatingTheOriginal(): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,original,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
            VALUES('personal','atm','legacy','2020-03-01 10:00:27','2020-03-01 10:00:27+04','archive',
                'expense','bank','food','eur',-400,'Карта','{t1}',NULL)");
        $edit = function (array $lines) {
            return (new Editor($this->db,'Europe/Berlin'))->run('save',['op'=>'atm','version'=>$this->read->version('atm'),
                'request'=>$this->db->fetchOne('SELECT gen_random_uuid()'),'lines'=>$lines],
                prepareLines:new ApiTransaction($this->db,'Europe/Berlin'));
        };
        $old=$this->read->lines('atm')[0];
        $edit([['id'=>$old['id'],'type'=>'transfer'],['add'=>true,'type'=>'transfer','accountId'=>'cash',
            'note'=>'Кошелёк [Зимняя поездка]','tagIds'=>[]]]);
        [$from,$to]=$this->read->lines('atm');
        self::assertSame(['legacy',null],[$from['original'],$to['original']]);
        foreach (['wall','moment','zone','author'] as $key) {
            self::assertSame([$old[$key],$old[$key]],[$from[$key],$to[$key]]);
        }
        $this->reject(['op'=>'atm','version'=>$this->read->version('atm'),'lines'=>[
            ['kind'=>'expense','ref'=>'food']+$from,['kind'=>'expense','minor'=>'-400','ref'=>'food']+$to]]);
        $edit([['id'=>$from['id'],'type'=>'expense','categoryId'=>'food'],['id'=>$to['id'],'remove'=>true]]);
        $expense=$this->read->lines('atm')[0];
        self::assertSame("Карта\nКошелёк [Зимняя поездка]",$expense['note']);
        self::assertSame(['t1','t2'],$expense['tags']);
        self::assertSame(['t1'],$expense['mentions']['manual']);
        foreach (['original','wall','moment','zone','author','account','minor','asset'] as $key) self::assertSame($old[$key],$expense[$key]);
        self::assertSame(['edit','edit'],array_column($this->read->history(['op'=>'atm'])['changes'],'action'));
    }

    public function testArchiveOperationZeroHasItsOwnHistory(): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,asset,minor,note,tags,author)
            SELECT 'personal','0','2020-03-01 10:00','2020-03-01 10:00+01','archive','transfer',a,'eur',v,'  Текст  ','{}',null
            FROM (VALUES ('bank',-400),('cash',400)) t(a,v)");
        $this->write(['lines'=>[$this->line()]]);
        $op=$this->read->operation('0',false);
        self::assertArrayNotHasKey('changes',$op);
        self::assertSame(0,$op['version']);
        self::assertSame(0,$this->read->history(['op'=>'0'])['changeCount']);
        $op['lines'][0]['note']='Проверка';
        $saved=$this->write($op);
        self::assertSame('0',$saved['op']);
        $untouched=$this->read->lines('0')[1];
        self::assertNull($untouched['author']);
        self::assertSame('  Текст  ',$untouched['note']);
        $this->reject($op+['reason'=>'Дубль'],409,'void');
        $this->write($saved+['reason'=>'Дубль'],'void');
        self::assertSame([],$this->read->lines('0'));
        self::assertSame(['void','edit'],array_column($this->read->history(['op'=>'0'])['changes'],'action'));
    }

    public function testPairFeeAndReporting(): void
    {
        $a = $this->line('stellar','-121234567','mtl','transfer',null);
        $b = $this->line('cash','1212','eur','transfer',null);
        $fee = $this->line('bank','-101','mtl','expense','fee');
        $this->reject(['lines'=>[$a]]);
        $this->reject(['lines'=>[$a,['asset'=>'mtl','account'=>'bank']+$b]]);
        $this->reject(['lines'=>[$a,['account'=>'stellar']+$b]]);
        $this->write(['lines'=>[$a,$b,$fee]]);
        $dates = ['from'=>'2020-02-29','to'=>'2020-02-29'];
        foreach (['eur','mtl'] as $asset) {
            $rows = $this->read->journal($dates+compact('asset'));
            self::assertSame(1,$rows['total']);
            self::assertCount(3,$rows['ops'][0]);
        }
        self::assertSame(0,$this->read->journal($dates+['account'=>'stellar','asset'=>'eur'])['total']);
        $report = $this->read->report($dates+['asset'=>'mtl']);
        self::assertSame('-101',array_column($report['groups'],'minor','kind')['expense']);
        $q=$dates+['account'=>'cash','asset'=>'eur'];
        $s=$this->read->statement($q);
        self::assertArrayNotHasKey('otherLines',$s);
        $preview=$this->read->statement($q,preview:true);
        self::assertSame($s['rows'],$preview['rows']);
        self::assertSame($s['totals'],$preview['totals']);
        $other=$preview['otherLines']->{$s['rows'][0]['op']};
        self::assertEqualsCanonicalizing(['stellar','bank'],array_column($other,'account'));
        self::assertSame('1212',$s['totals'][0]['incoming']);
        self::assertSame('13662',$s['rows'][0]['running']);
        self::assertSame($s['totals'][0]['closing'],$s['rows'][0]['running']);
    }

    public function testStatementPreviewNeverTruncatesGroupsOrCrowdsOutSmallOnes(): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
            SELECT 'personal',CASE WHEN i<=182 THEN 'large' ELSE 'small' END,'2020-02-29 12:00','2020-02-29 12:00Z',
                'UTC','expense','cash','food','eur',-i,CASE WHEN i IN (1,183) THEN 'Видно' ELSE 'Другое' END,'{}','me'
            FROM generate_series(1,184) i");
        $q=['from'=>'2020-02-29','to'=>'2020-02-29','account'=>'cash','text'=>'Видно'];
        $s=$this->read->statement($q,preview:true);
        self::assertCount(2,$s['rows']);
        self::assertNull($s['otherLines']->large);
        self::assertSame(['-184'],array_column($s['otherLines']->small,'minor'));
    }

    public function testJournalBalancesFollowWholeOperationsDespiteFiltersAndEdits(): void
    {
        $day=['from'=>'2020-02-29','to'=>'2020-02-29'];
        $this->write(['lines'=>[['when'=>'2020-02-28 20:00:00']+$this->line('cash','-1000')]]);
        $this->write(['lines'=>[
            ['when'=>'2020-02-29 12:00:00','note'=>'Чек']+$this->line('cash','-100'),
            ['when'=>'2020-02-29 11:00:00']+$this->line('cash','-200'),
        ]]);
        $hidden=$this->write(['lines'=>[$this->line('cash','-100')]]);
        $this->write(['lines'=>[
            ['note'=>'Перевод']+$this->line('cash','-1000','eur','transfer',null),
            $this->line('bank','1000','eur','transfer',null),
            $this->line('cash','-25','eur','expense','fee'),
        ]]);
        $this->write(['lines'=>[
            $this->line('cash','-1000','eur','exchange',null),
            $this->line('cash','1100','usd','exchange',null),
            $this->line('cash','-1','usd','expense','fee'),
        ]]);
        $plain=$this->read->journal($day);
        self::assertArrayNotHasKey('running',$plain['ops'][0][0]);
        $q=$day+['running'=>true];
        $page=$this->read->journal($q);
        self::assertEqualsCanonicalizing($plain['totals'],$page['totals']);
        $balances=fn($lines)=>array_column($lines,'running');
        self::assertSame([['9025','1099','1099'],['10025','235000','10025'],['11050'],['11150','11150']],
            array_map($balances,$page['ops']));
        $filtered=$this->read->journal($q+['account'=>'cash','text'=>'Перевод','target'=>'usd'])['ops'][0];
        self::assertSame([true,false,false],array_column($filtered,'matched'));
        self::assertSame(['10025','235000','10025'],$balances($filtered));
        self::assertSame(['11150','11150'],$balances($this->read->journal($q+['text'=>'Чек'])['ops'][0]));

        $this->write($hidden+['lines'=>[['when'=>'2020-02-29 18:30:00']+$this->line('cash','-300')]]);
        $after=$this->read->journal($q+['asc'=>true,'offset'=>1]);
        self::assertSame([['10125','235000','10125'],['9125','1099','1099'],['8825']],array_map($balances,$after['ops']));
    }

    public function testJournalBalancesMatchStatementBeyondFirstPage(): void
    {
        $today=new DateTimeImmutable('today',new DateTimeZone('Europe/Berlin'));
        $q=['from'=>$today->modify('-300 days')->format('Y-m-d'),'to'=>$today->modify('-100 days')->format('Y-m-d'),
            'account'=>'bank','asset'=>'eur','offset'=>60];
        foreach ([true,false] as $asc) {
            $statement=$this->read->statement($q+compact('asc'))['rows'];
            $journal=$this->read->journal($q+compact('asc')+['running'=>true])['ops'];
            self::assertCount(60,$journal);
            self::assertSame(array_column($statement,'running','id'),array_column(array_merge(...$journal),'running','id'));
        }
    }

    public function testIndependentFeeOnTransferAndExchange(): void
    {
        $day=['from'=>'2020-02-29','to'=>'2020-02-29'];
        $before=Reports::balances($this->db,$day['to'],'Europe/Berlin');
        $fee=$this->line('stellar','-7','xlm','expense','fee');
        foreach (['transfer','exchange'] as $kind) {
            $a=$this->line('bank','-1000','eur',$kind,null);
            $b=$this->line($kind==='transfer'?'cash':'bank','1100','usd',$kind,null);
            $this->reject(['lines'=>[$a,$b,$this->line('bank','7','xlm','income','gift')]]);
            $this->reject(['lines'=>[$a,$b,['when'=>'2020-02-29 16:23:06']+$fee]]);
            $this->reject(['lines'=>[$a,$b,['account'=>'secret']+$fee]]);
            $this->reject(['lines'=>[$a,$b,['account'=>'other']+$fee]],409);
            $saved=$this->write(['lines'=>[$a,$b,$fee]]);
            $q=$day+['asset'=>'xlm','account'=>'stellar'];
            $journal=$this->read->journal($q);
            self::assertSame(1,$journal['total']);
            self::assertSame([false,false,true],array_column($journal['ops'][0],'matched'));
            self::assertSame('-7',$this->read->report($q+['tree'=>true])['tree'][0]['minor']);
            self::assertSame('7',$this->read->statement($q)['totals'][0]['outgoing']);
            $lines=$this->read->lines($saved['op']);
            $lines[2]=['asset'=>'usd','account'=>'bank','minor'=>'-15']+$lines[2];
            $edited=$this->write($saved+['lines'=>$lines]);
            self::assertSame(0,$this->read->journal($q)['total']);
            self::assertSame('-15',$this->read->report($day+['asset'=>'usd','kind'=>'expense'])['groups'][0]['minor']);
            $this->write($edited+['reason'=>'Проверка отмены'],'void');
            self::assertEqualsCanonicalizing($before,Reports::balances($this->db,$day['to'],'Europe/Berlin'));
        }
    }

    public function testFeeCategoryBelongsToTheBook(): void
    {
        $this->db->fetchOne("SELECT set_config('drengi.member','me',true)");
        $default=fn()=>$this->read->catalog()['book']['fee_category'];
        self::assertNull($default());
        foreach (['bank','secret','gift','missing'] as $id) {
            $this->reject(['feeCategory'=>$id],422,'settings');
        }
        $a=$this->line('bank','-1000','eur','transfer',null);
        $b=$this->line('cash','1000','eur','transfer',null);
        $fee=$this->line('stellar','-7','xlm','expense','fee');
        $this->reject(['previousFee'=>null,'lines'=>[$a,$b]]);
        $this->reject(['previousFee'=>null,'lines'=>[$fee,$fee,$fee]]);
        $this->reject(['previousFee'=>null,'lines'=>[$a,$b,['account'=>'other']+$fee]],409);
        self::assertNull($default());
        $saved=$this->write(['previousFee'=>null,'lines'=>[$a,$b,$fee]]);
        self::assertSame('fee',$default());
        $this->reject(['feeCategory'=>'home','previous'=>null],409,'settings');
        $setting=$this->write(['feeCategory'=>'home','previous'=>'fee'],'settings');
        $change=$this->read->history($setting)['changes'][0];
        self::assertSame('Комиссия',$change['prior']->name);
        self::assertSame('Для дома',$change['result']->name);
        $this->write($saved+['lines'=>$this->read->lines($saved['op'])]);
        $this->write(['previousFee'=>null,'lines'=>[$a,$b,$fee]]);
        self::assertSame('home',$default());
        $this->db->fetchOne("SELECT set_config('drengi.member','u2',true)");
        $this->write(['previousFee'=>'home','lines'=>[$a,$b,$fee]]);
        self::assertSame('home',$default());
        $this->db->fetchOne("SELECT set_config('drengi.member','me',true)");
        $this->write(['previousFee'=>'home','lines'=>[$a,$b,$fee]]);
        self::assertSame('fee',$default());
        $this->db->fetchOne("SELECT set_config('drengi.book','other',true)");
        self::assertNull($default());
        $this->reject(['feeCategory'=>'fee'],422,'settings');
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true)");
        $this->write(['feeCategory'=>null,'previous'=>'fee'],'settings');
        self::assertNull($default());
    }

    public function testReportExceptionsFollowIndividualLinesAndBulkSelection(): void
    {
        $day=['from'=>'2020-02-29','to'=>'2020-02-29'];
        $q=$day+['target'=>'eur','tree'=>true,'exceptions'=>'exclude'];
        $receipt=$this->write(['lines'=>[
            ['tags'=>[]]+$this->line('bank','-120'),
            ['tags'=>['t1','t2']]+$this->line('bank','-5000'),
        ]]);
        $this->write(['lines'=>[['tags'=>['t2']]+$this->line('bank','4500','eur','income','wage')]]);
        $before=$this->read->summary($day);
        $balances=Reports::balances($this->db,$day['to'],'Europe/Berlin');
        self::assertArrayNotHasKey('excluded',$this->read->report($q));
        $this->db->executeStatement("UPDATE books SET exception_tags=ARRAY['t1','t2']");
        $report=$this->read->report($q);
        self::assertSame('-5000',$report['excluded']['expense']);
        self::assertSame('4500',$report['excluded']['income']);
        self::assertSame(['-120'],array_column($report['groups'],'minor'));
        self::assertSame(['-120'],array_column($report['tree'],'minor'));
        self::assertSame([true,false],array_column($this->read->journal($q)['ops'][0],'matched'));
        self::assertSame('5120',array_column($this->read->journal($day)['totals'],'outgoing','kind')['expense']);
        self::assertSame('5120',$this->read->statement($day+['account'=>'bank'])['totals'][0]['outgoing']);
        self::assertSame($before,$this->read->summary($day));
        self::assertEqualsCanonicalizing($balances,Reports::balances($this->db,$day['to'],'Europe/Berlin'));
        $only=$this->read->report(['exceptions'=>'only']+$q);
        self::assertSame('-5000',array_column($only['groups'],'minor','kind')['expense']);
        self::assertArrayNotHasKey('excluded',$only);
        $this->batch(['filter'=>$day+['exceptions'=>'exclude'],'field'=>'comment','value'=>'Обычное']);
        self::assertSame(['Обычное',''],array_column($this->read->lines($receipt['op']),'note'));
    }

    public function testMissingPriceForFeeOnNeutralTransfer(): void
    {
        $this->write(['lines'=>[$this->line('bank','-800','gel','transfer',null),
            $this->line('cash','800','gel','transfer',null),$this->line('bank','-1','gel','expense','fee')]]);
        $missing=$this->read->report(['from'=>'2020-02-29','to'=>'2020-02-29'])['missing'];
        self::assertSame('gel',$missing[0]['asset']);
        self::assertSame(1,$missing[0]['n']);
        $this->db->executeStatement("UPDATE books SET exception_tags=ARRAY['t1']");
        $day=['from'=>'2020-02-29','to'=>'2020-02-29'];
        $report=$this->read->report($day+['exceptions'=>'exclude']);
        self::assertSame(['expense'=>null],$report['excluded']);
        self::assertSame([],$report['missing']);
        self::assertSame([],$report['groups']);
        $lines=$this->read->journal($day+['exceptions'=>'exclude'])['ops'][0];
        self::assertSame([true,true,false],array_column($lines,'matched'));
    }

    public function testOpeningBalancesAreAtomicAndSeparateFromIncome(): void
    {
        $account = $this->write(['kind'=>'account','name'=>'Кошелёк'],'add')['op'];
        $day = '2020-02-29';
        $this->write(['lines'=>[['when'=>$day.' 00:00:00']+$this->line($account,'-50')]]);
        $eur = ['asset'=>'eur','scale'=>2,'minor'=>'12345'];
        $btc = ['asset'=>'btc','scale'=>8,'minor'=>'-9007199254740993'];
        $q = compact('account')+['revision'=>$this->read->version()];
        foreach ([$eur,['minor'=>'-9223372036854775808']+$btc,['minor'=>1]+$btc,['scale'=>2]+$btc,
            ['day'=>$day]+$btc,['asset'=>'unknown']+$btc] as $wrong) {
            $this->reject(['rows'=>[$eur,$wrong]]+$q,422,'saveOpenings');
        }
        self::assertSame([],$this->read->openings($account)['rows']);
        $q += ['rows'=>[$eur,$btc],'request'=>'0e01273b-9127-42e4-9fc8-e057ea9fccec'];
        $saved = $this->write($q,'saveOpenings');
        self::assertTrue($this->write($q,'saveOpenings')['replayed']);
        $this->reject(['rows'=>[$eur]]+$q,409,'saveOpenings');
        $this->reject(['request'=>'0e01273b-9127-42e4-9fc8-e057ea9fcced']+$q,409,'saveOpenings');
        self::assertSame($saved['version'],$this->read->version());
        $rows = array_column($this->read->openings($account)['rows'],null,'asset');
        self::assertSame($btc['minor'],$rows['btc']['minor']);
        self::assertSame('me',$rows['btc']['author']);
        self::assertSame('create',$this->read->history(['op'=>$rows['eur']['op']])['changes'][0]['action']);
        $period = compact('account')+['from'=>$day,'to'=>$day];
        self::assertSame(1,$this->read->journal($period)['total']);
        self::assertSame('0',$this->read->summary($period)[0]['income']);
        $statement = $this->read->statement($period+['asset'=>'eur','target'=>'eur']);
        self::assertSame(['12295'],array_column($statement['rows'],'running'));
        self::assertSame(['asset'=>'eur','initial'=>'12345','incoming'=>'0','outgoing'=>'50','closing'=>'12295'],$statement['totals'][0]);
        self::assertSame('12345',$statement['valuation']['initial']);
        self::assertSame('0',$statement['valuation']['incoming']);
        self::assertSame('12295',$statement['valuation']['closing']);
        $balances = fn($date)=>array_column(array_filter(Reports::balances($this->db,$date,'Europe/Berlin'),
            fn($r)=>$r['account']===$account),'minor','asset');
        self::assertSame($btc['minor'],$balances('1900-01-01')['btc']);
        self::assertSame('12345',$balances('2020-02-28')['eur']);
        self::assertSame('12295',$balances($day)['eur']);
        $this->write(compact('account')+['revision'=>$saved['version'],'rows'=>[
            ['id'=>$rows['eur']['id'],'minor'=>'54321']+$eur,
            ['id'=>$rows['btc']['id'],'remove'=>true],
        ]],'saveOpenings');
        self::assertSame(['eur'=>'54321'],$balances('2020-02-28'));
        self::assertSame(['eur'=>'54271'],$balances($day));
        self::assertSame('edit',$this->read->history(['op'=>$rows['eur']['op']])['changes'][0]['action']);
        self::assertSame('void',$this->read->history(['op'=>$rows['btc']['op']])['changes'][0]['action']);
    }

    public function testImportedOpeningsPrecedeEveryPeriodAndNeverCountAsMovements(): void
    {
        // The archive puts both balances in 2001. Test before, during and after that year.
        foreach (['America/New_York','Asia/Tokyo'] as $zone) {
            $reports = new Reports($this->db,$zone);
            $account = 'friend';
            $expected = ['eur'=>'4550','usd'=>'-6030'];
            $byAsset = fn($rows)=>array_column(array_filter($rows,fn($r)=>$r['account']===$account),'minor','asset');
            self::assertEquals($expected,$byAsset($reports->atCutoff('1999-01-01T00:00:00Z')));
            self::assertEquals($expected,$byAsset(Drengi\BookData::sourceBalances($this->db,'1999-01-01')));
            foreach (['1900-01-01','2000-12-31','2001-01-01','2020-02-29'] as $date) {
                $q = compact('account')+['from'=>$date,'to'=>$date];
                $s = $reports->statement($q);
                self::assertSame(0,$s['total']);
                self::assertSame($expected,array_column($s['totals'],'initial','asset'));
                self::assertSame($expected,array_column($s['totals'],'closing','asset'));
                self::assertSame(['0','0'],array_column($s['totals'],'incoming'));
                self::assertSame(['0','0'],array_column($s['totals'],'outgoing'));
            }
        }
        $value = $this->read->balanceValue(['accounts'=>['bank'],'day'=>'1999-01-01','target'=>'eur']);
        self::assertSame('234000',$value['minor']);
        // A change of exchange rate on the archive date is revaluation, not a payment.
        $this->db->executeStatement("INSERT INTO manual_rates VALUES ('personal','usd','2000-12-31',0.5),('personal','usd','2001-01-01',1)");
        $v = $this->read->statement(['account'=>'friend','asset'=>'usd','from'=>'2001-01-01','to'=>'2001-01-01','target'=>'eur'])['valuation'];
        self::assertSame(['-3015','0','0','-6030','-3015'],[$v['initial'],$v['incoming'],$v['outgoing'],$v['closing'],$v['difference']]);
    }

    public function testOpeningEditKeepsArchiveDataAndRespectsAccountFreeze(): void
    {
        $request = fn($rows,$account='friend')=>compact('account','rows')+['revision'=>$this->read->version()];
        $this->db->executeStatement("UPDATE entries SET note='Из архива',tags=ARRAY['t1'] WHERE op='o11'");
        [$old,$other] = $this->read->openings('friend')['rows'];
        $edit = ['id'=>$old['id'],'asset'=>'eur','scale'=>2,'minor'=>'-100'];
        $this->reject($request([$edit],'secret'),404,'saveOpenings');
        $this->reject($request([$edit],'family'),404,'saveOpenings');
        $this->reject($request([$edit],'cash'),409,'saveOpenings');
        $this->reject($request([['id'=>$this->read->lines('d1')[0]['id']]+$edit],'cash'),409,'saveOpenings');
        $this->reject($request([$edit,$edit]),409,'saveOpenings');
        $add = ['asset'=>'btc','scale'=>8,'minor'=>'1'];
        self::assertTrue($this->reject($request([$add],'cash'),409,'saveOpenings')->fields['allowOnce']);
        (new Editor($this->db,'America/New_York','u2'))->run('saveOpenings',$request([$edit])+
            ['request'=>'0e01273b-9127-42e4-9fc8-e057ea9fccdf']);
        $now = $this->read->lines($old['op'])[0];
        self::assertSame(array_replace($old,['minor'=>'-100']),$now);
        self::assertSame([$other],$this->read->lines($other['op']));
        $this->reject(['op'=>$now['op'],'version'=>$this->read->version(),'reason'=>'Тест'],422,'void');
        $through = '1999-01-01T00:00:00Z';
        $this->write(['account'=>'friend','through'=>$through,'revision'=>$this->read->version()],'settings');
        self::assertSame($through,$this->read->openings('friend')['through']);
        $after = $this->read->statement(['account'=>'friend','asset'=>'eur','after'=>$through,'from'=>'1999-01-01','to'=>'2002-01-01']);
        self::assertSame('-100',$after['totals'][0]['initial']);
        self::assertSame([],$after['rows']);
        foreach ([$add,['minor'=>'500']+$edit,['id'=>$now['id'],'remove'=>true]] as $change) {
            $rejected = $this->reject($request([$change])+['once'=>true,'through'=>null],409,'saveOpenings');
            self::assertSame('account_reconciled',$rejected->fields['code']);
        }
        self::assertSame([$now],$this->read->lines($old['op']));
        $this->write(['account'=>'friend','through'=>null,'reason'=>'Исправление','revision'=>$this->read->version()],'settings');
        $this->write($request([$add]),'saveOpenings');
        self::assertCount(3,$this->read->openings('friend')['rows']);
    }

    public function testOverlappingImportedOpeningsCanBeCorrectedIndividually(): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,original,wall,moment,zone,kind,account,asset,minor,note,tags)
            VALUES('personal','0','old-1','2001-01-01','2001-01-01','archive','opening','reserve','eur',0,'','{}')");
        [$first,$second] = $this->read->openings('reserve')['rows'];
        $save = fn($rows)=>['revision'=>$this->read->version(),'account'=>'reserve','rows'=>$rows];
        $edit = ['id'=>$second['id'],'minor'=>'100','asset'=>'eur','scale'=>2];
        $this->write($save([$edit]),'saveOpenings');
        $this->reject($save([['minor'=>'25','asset'=>'eur','scale'=>2]]),422,'saveOpenings');
        $this->write($save([['asset'=>'usd']+$edit]),'saveOpenings');
        self::assertSame([$first],$this->read->lines($first['op']));
        self::assertSame(array_replace($second,['minor'=>'100','asset'=>'usd']),$this->read->lines('0')[0]);
    }

    public function testCutoffAndOneTimeException(): void
    {
        $wrong=['lines'=>[$this->line('cash','-123','mtl')]];
        self::assertTrue($this->reject($wrong,409)->fields['allowOnce']);
        $this->write($wrong+['once'=>true]);
        $this->reject($wrong,409);
        $saved=$this->write(['lines'=>[$this->line()]]);
        $version=$this->read->version();
        $params=['account'=>'bank','through'=>'2020-02-29T22:59:59Z','revision'=>$version];
        $this->write($params,'settings');
        $this->reject($params,409,'settings');
        $this->reject(['lines'=>[$this->line()],'once'=>true],409);
        $this->reject(['lines'=>[$this->line('cash')]]+$saved,409);
        $this->reject($saved+['reason'=>'Тест'],409,'void');
        $a=$this->line('cash','-100','eur','transfer',null);
        $b=$this->line('stellar','100','eur','transfer',null);
        $this->reject(['lines'=>[$a,$b,$this->line('bank','-16','eur','expense','fee')]],409);
        $this->reject(['once'=>true,'lines'=>[$this->line('stellar','-500','eur','exchange',null),
            $this->line('stellar','550','usd','exchange',null),$this->line('bank','-1','xlm','expense','fee')]],409);
        $this->write(['lines'=>[$a,$b]]);
        $reopen=['through'=>null,'revision'=>$this->read->version()]+$params;
        $this->reject($reopen,422,'settings');
        $this->write($reopen+['reason'=>'Исправление'],'settings');
        self::assertNotEmpty($this->write($saved+['reason'=>'Тест'],'void'));
    }

    public function testBoundariesAndAmounts(): void
    {
        foreach (['-1.50','0','150','-9223372036854775808','-3e5'] as $n) {
            $this->reject(['lines'=>[$this->line('cash',$n)]]);
        }
        $this->reject(['lines'=>[$this->line('secret')]]);
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM objects WHERE book='other'"));
        self::assertFalse($this->db->fetchOne("SELECT has_table_privilege(current_user, 'history', 'DELETE')"));
        $this->write(['lines'=>[$this->line('bank','-9007199254740993')]]);
        $this->write(['lines'=>[$this->line('bank','-1')]]);
        $page=$this->read->journal(['from'=>'2020-02-29','to'=>'2020-02-29']);
        self::assertSame('9007199254740994',$page['totals'][0]['outgoing']);
    }

    public function testTimezone(): void
    {
        [$wall,$moment] = Clock::at('2026-12-21 00:30:00','Europe/Helsinki');
        self::assertSame('2026-12-21 00:30:00',$wall);
        self::assertSame('2026-12-20T22:30:00Z', Clock::utc($moment));
        [$one,$t1]=Clock::at('2026-10-25 02:30:00','Europe/Berlin',null,0);
        [$two,$t2]=Clock::at('2026-10-25 02:30:00','Europe/Berlin',null,1);
        self::assertSame($one,$two);
        self::assertSame(3600,strtotime($t2)-strtotime($t1));
        $this->reject(['lines'=>[['when'=>'2026-10-25 02:30:00']+$this->line()]],409);
        $this->reject(['lines'=>[['when'=>'2026-03-29 02:30:00']+$this->line()]]);
        $this->reject(['lines'=>[['when'=>'2026-02-29 10:00:00']+$this->line()]]);
    }

    public function testPersonalDayAndSharedInstant(): void
    {
        $helsinki = new Reports($this->db,'Europe/Helsinki');
        $editor = new Editor($this->db,'Europe/Helsinki','u2','Другой участник');
        $row = ['when'=>'2020-03-01 00:30:00']+$this->line();
        $save = fn()=>$editor->run('save',['request'=>'ab479470-6baa-4607-851c-'.bin2hex(random_bytes(6)),'lines'=>[$row]]);
        $op = $save()['op'];
        self::assertSame('u2',$this->read->lines($op)[0]['author']);
        self::assertSame('Другой участник',$this->read->history(['op'=>$op])['changes'][0]['actor']);
        foreach ([[$this->read,'2020-02-29','23:30:00'],[$helsinki,'2020-03-01','00:30:00']] as [$view,$day,$time]) {
            $q = ['from'=>$day,'to'=>$day,'account'=>'bank','asset'=>'eur'];
            self::assertSame("$day $time",$view->journal($q)['ops'][0][0]['when']);
            self::assertSame('7500',$view->statement($q)['totals'][0]['outgoing']);
            self::assertSame(substr($day,0,7),$view->report($q)['groups'][0]['period']);
        }
        $bank = fn(string $zone)=>array_column(array_filter(Reports::balances($this->db,'2020-02-29',$zone),
            fn($r)=>$r['account']==='bank'),'minor','asset')['eur'];
        self::assertSame('7500',bcsub($bank('Europe/Helsinki'),$bank('Europe/Berlin')));
        $this->write(['revision'=>$this->read->version(),'account'=>'bank','through'=>'2020-02-29T22:59:59Z'],'settings');
        try { $save(); self::fail('Личная зона обошла дату сверки'); }
        catch (Problem $e) { self::assertSame(409,$e->getCode()); }
        foreach (['2026-03-29'=>23,'2026-10-25'=>25] as $day=>$hours) {
            [$start, $stop]=Clock::range($day,$day,'Europe/Helsinki');
            self::assertSame($hours*3600,strtotime($stop)-strtotime($start));
        }
    }

    public function testTimezonesArePrivateToEachMembership(): void
    {
        $context=function(string $book,string $member) {
            $this->db->fetchOne("SELECT set_config('drengi.book',?,true),set_config('drengi.member',?,true)",[$book,$member]);
            return $this->db->fetchFirstColumn('SELECT timezone FROM book_members');
        };
        self::assertSame([null],$context('personal','u2'));
        self::assertSame(1,$this->db->executeStatement("UPDATE book_members SET timezone='Europe/Helsinki'"));
        self::assertSame([null],$context('personal','me'));
        self::assertSame([],$context('other','me'));
        self::assertSame([null],$context('other','u2'));
        self::assertSame(['Europe/Helsinki'],$context('personal','u2'));
        self::assertFalse($this->db->fetchOne("SELECT has_table_privilege(current_user,'book_members','INSERT')"));
        self::assertFalse($this->db->fetchOne("SELECT has_column_privilege(current_user,'book_members','admin','UPDATE')"));
        self::assertFalse($this->db->fetchOne("SELECT has_column_privilege(current_user,'book_members','user_id','UPDATE')"));
    }

    public function testArchivedTransferKeepsItsActualTimeWhenAddingFee(): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,asset,minor,note,tags,author)
            SELECT 'personal','legacy','2014-01-01 08:00:15','2014-01-01 08:00:15+04','archive','transfer',a,'eur',v,'','{}','u2'
            FROM (VALUES ('bank',-400),('cash',400)) t(a,v)");
        $op=$this->read->operation('legacy');
        $fee=['when'=>$op['lines'][0]['when']]+$this->line('bank','-12','eur','expense','fee');
        $saved=$this->write(['op'=>'legacy','lines'=>[...$op['lines'],$fee],'version'=>0]);
        $after=$this->read->lines($saved['op']);
        self::assertSame(['u2','u2','me'],array_column($after,'author'));
        self::assertSame([$op['lines'][0]['moment']],array_values(array_unique(array_column($after,'moment'))));
        $this->reject(['op'=>'legacy','version'=>0,'lines'=>$op['lines']],409);
        $q=['from'=>'2014-01-01','to'=>'2014-01-01','account'=>'bank'];
        $stmt=$this->read->statement($q+['asc'=>true]);
        self::assertSame('412',$stmt['totals'][0]['outgoing']);
        self::assertSame('233588',$stmt['rows'][1]['running']);
        $onlyFee=$this->read->statement($q+['text'=>'КОМИССИЯ']);
        self::assertSame(1,$onlyFee['total']);
        self::assertSame($stmt['totals'],$onlyFee['totals']);
        self::assertSame('233588',$onlyFee['rows'][0]['running']);
        self::assertSame('233600',$this->read->statement($q+['text'=>'наличные'])['rows'][0]['running']);
    }

    public function testRecordedTimeAndOffsetUseThePostingDateAcrossAllPagesAndZones(): void
    {
        $this->db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,asset,ref,minor,note,tags,author)
            SELECT 'personal',op,wall::timestamp,moment::timestamptz,zone,'expense','bank','eur','food',-100,'','{}','me'
            FROM (VALUES
              ('winter','2017-01-15 00:00:15','2017-01-15 00:00:15+01','Europe/Podgorica'),
              ('summer','2017-07-15 00:00:15','2017-07-15 00:00:15+02','Europe/Podgorica'),
              ('unknown','2017-07-15 00:00:16','2017-07-15 00:00:16+02','archive')
            ) t(op,wall,moment,zone)");
        $q=['timeBasis'=>'wall','fromAt'=>'2017-01-15T00:00:15','beforeAt'=>'2017-07-15T00:00:17',
            'recordedZone'=>'Europe/Podgorica','timeDetails'=>true];
        $viewer=new Reports($this->db,'America/New_York');
        $hits=$viewer->journal($q);
        self::assertSame(2,$hits['total']);
        self::assertSame('2017-07-14 18:00:15',$hits['ops'][0][0]['when']);
        self::assertSame(['+01:00','+02:00'],array_column($hits['timeCounts']['recordedOffset'],'value'));
        $summer=$this->read->journal($q+['recordedOffset'=>'+02:00']);
        self::assertSame('summer',$summer['ops'][0][0]['op']);
        self::assertSame(1,$summer['total']);
        self::assertSame(['Europe/Podgorica','unnamed','archive'],array_column($summer['timeCounts']['recordedZone'],'value'));
        $all=['recordedZone'=>'unnamed,Europe/Podgorica','recordedOffset'=>'+02:00,+01:00']+$q;
        self::assertSame(3,count(iterator_to_array($viewer->batchLines($all,null,''))));
        $archive=$viewer->journal(['recordedZone'=>'unnamed']+$q)['ops'][0][0];
        self::assertSame($archive,$viewer->journal(['recordedZone'=>'archive']+$q)['ops'][0][0]);
        self::assertSame(2,$viewer->journal(['recordedZone'=>'archive,Europe/Podgorica','recordedOffset'=>'+02:00']+$q)['total']);
        self::assertSame(['wall'=>'2017-07-15T00:00:16','recordedZone'=>null,'recordedOffset'=>'+02:00',
            'calculatedOffset'=>true],Drengi\TimeFilter::details($archive));
        $cut=['timeBasis'=>'instant','fromAt'=>'2017-07-14T22:00:15Z','beforeAt'=>'2017-07-15T00:00:16+02:00'];
        self::assertSame(1,$viewer->journal($cut)['total']);
        self::assertSame('-100',$viewer->journal($cut)['totals'][0]['minor']);
    }

    public function testIndependentCurrencyAndTimeFilters(): void
    {
        $q=['from'=>'2020-02-29','to'=>'2020-02-29'];
        $this->write(['lines'=>[$this->line('bank','-350','eur','expense','milk'),$this->line('bank','-500')]]);
        $this->write(['lines'=>[$this->line('bank','-1000','rub')]]);
        $f=$q+['asset'=>'eur','ref'=>'food','account'=>'family'];
        self::assertSame('850',$this->read->journal($f)['totals'][0]['outgoing']);
        self::assertSame('500',$this->read->journal($f+['exactRef'=>true])['totals'][0]['outgoing']);
        $selected=$this->read->journal($q+['asset'=>'eur','max'=>'400']);
        self::assertSame('350',$selected['totals'][0]['outgoing']);
        self::assertSame([true,false],array_column($selected['ops'][0],'matched'));
        $this->write(['lines'=>[['when'=>'2020-02-29 23:30:00']+$this->line('bank','-1')]]);
        $helsinki=new Reports($this->db,'Europe/Helsinki');
        self::assertSame(3,$this->read->journal($q)['total']);
        self::assertSame(2,$helsinki->journal($q)['total']);
        $tomorrow=$helsinki->journal(['from'=>'2020-03-01','to'=>'2020-03-01']);
        self::assertSame('2020-03-01 00:30:00',$tomorrow['ops'][0][0]['when']);
    }

    public function testStatementOmitsOnlyDormantZeroBalances(): void
    {
        $this->write(['lines'=>[$this->line('cash','100','amd','income','wage')]]);
        $this->write(['lines'=>[$this->line('cash','-100','amd')]]);
        $day=['from'=>'2020-02-29','to'=>'2020-02-29','account'=>'cash'];
        $period=$this->read->statement($day);
        self::assertSame(['amd','eur'],array_column($period['totals'],'asset'));
        self::assertSame('100',$period['totals'][0]['incoming']);
        self::assertSame('100',$period['totals'][0]['outgoing']);
        self::assertSame('0',$period['totals'][0]['closing']);
        $later=$this->read->statement(['account'=>'cash','from'=>'2020-03-01','to'=>'2020-03-31']);
        self::assertSame(['eur'],array_column($later['totals'],'asset'));
        self::assertSame('12450',$later['totals'][0]['closing']);
    }

    public function testHistoricalValuationAndPaymentFilter(): void
    {
        $line=$this->line('coins','-1000000000','btc');
        $this->write(['lines'=>[['when'=>'2016-01-02 16:00:00']+$line]]);
        $this->write(['lines'=>[$line]]);
        $this->write(['lines'=>[$this->line('bank','-5')]]);
        $range=['from'=>'2016-01-01','to'=>'2020-03-01','asset'=>'btc','step'=>'year'];
        // 0.05 EUR × 1.10 is exactly 5.5 US cents. Never round the reciprocal rate first.
        $half=$this->read->report(['asset'=>'eur','target'=>'usd']+$range);
        self::assertSame('-6',$half['groups'][0]['minor']);
        self::assertSame('eur',$this->read->report(['from'=>$range['from'],'to'=>$range['to']])['target']);
        $report=$this->read->report($range+['target'=>'eur']);
        self::assertSame('eur',$report['target']);
        self::assertSame([],$report['missing']);
        self::assertSame(['-320000','-7727273'],array_column($report['groups'],'minor'));
        $dollars=$this->read->report($range+['target'=>'usd']);
        self::assertSame(['-400000','-8500000'],array_column($dollars['groups'],'minor'));
        self::assertSame(['-1000000000','-1000000000'],
            array_column($this->read->report($range+['target'=>'btc'])['groups'],'minor'));
        self::assertArrayNotHasKey('btc',Rates::at($this->db,'2016-01-01'));
        self::assertSame('2016-01-02',Rates::at($this->db,'2016-01-03')['btc']['asof']);
        self::assertArrayNotHasKey('btc',Rates::at($this->db,'2016-01-04'));
        self::assertSame('2016-01-02',Rates::at($this->db,'2016-01-09')['usd']['asof']);
        self::assertArrayNotHasKey('usd',Rates::at($this->db,'2016-01-10'));
        self::assertArrayNotHasKey('btc',Rates::at($this->db,'2016-01-10'));
        $this->write(['lines'=>[['when'=>'2016-01-01 16:00:00']+$line]]);
        $partial=$this->read->report($range+['target'=>'eur']);
        self::assertSame($report['groups'],$partial['groups']);
        self::assertSame([['asset'=>'btc','n'=>1,'first'=>'2016-01-01','last'=>'2016-01-01']],$partial['missing']);
    }

    public function testSharedDailyQuoteStillRoundsEveryLineAndKeepsUnpricedNativeAmounts(): void
    {
        $day=['from'=>'2020-02-29','to'=>'2020-02-29'];
        foreach (['eur','eur','usd'] as $asset) {
            $this->write(['lines'=>[$this->line('bank',$asset==='eur'?'-5':'-1',$asset)]]);
        }
        // Two amounts of 5.5 cents round to six each, then the native cent is added.
        $report=$this->read->report($day+['target'=>'usd']);
        self::assertSame(['-13'],array_column($report['groups'],'minor'));
        self::assertSame([],$report['missing']);
        $this->write(['lines'=>[$this->line('cash','-79','gel')]]);
        $native=$this->read->report($day+['target'=>'gel','asset'=>'gel']);
        self::assertSame(['-79'],array_column($native['groups'],'minor'));
        self::assertSame([],$native['missing']);
    }

    public function testOneValuationDateOrEachPaymentDate(): void
    {
        $year=['from'=>'2020-01-01','to'=>'2020-12-31','target'=>'eur','asset'=>'rub','account'=>'other'];
        foreach (['2020-01-02'=>'0.0125','2020-12-18'=>'0.01'] as $date=>$price) {
            $this->db->executeStatement("INSERT INTO manual_rates VALUES ('personal','rub',?,?)",[$date,$price]);
            $this->write(['lines'=>[['when'=>"$date 12:00:00",'note'=>$date]+$this->line('other','-1000000','rub','expense','milk')]]);
        }
        $this->db->executeStatement("INSERT INTO manual_rates VALUES ('personal','rub',timezone('Europe/Berlin',now())::date,0.008)");
        $this->db->executeStatement("INSERT INTO manual_rates VALUES ('personal','rub','2019-12-31',0.01),('personal','rub','2020-12-31',0.02)");
        foreach (['historical'=>['-12500','-10000'],'current'=>['-8000','-8000']] as $mode=>$amounts) {
            $q=$year+compact('mode')+['asc'=>true];
            $r=$this->read->report($q+['ref'=>'food']);
            self::assertSame(['2020-01','2020-12'],array_column($r['groups'],'period'));
            self::assertSame($amounts,array_column($r['groups'],'minor'));
            self::assertSame([], $r['missing']);
            $s=$this->read->statement($q);
            self::assertSame($amounts,array_column($s['rows'],'converted'));
            $journal=$this->read->journal($q+['ref'=>'food']);
            self::assertSame($amounts,array_map(fn($lines)=>$lines[0]['converted'],$journal['ops']));
            self::assertSame($mode==='current'?'-16000':'-22500',$journal['totals'][0]['converted']);
            self::assertSame(['-1000000','-1000000'],array_column($s['rows'],'minor'));
            self::assertSame($mode==='current'?'16000':'22500',$s['valuation']['outgoing']);
            self::assertSame($mode==='current'?'6896':'8620',$s['valuation']['initial']);
            self::assertSame($mode==='current'?'-9104':'-22760',$s['valuation']['closing']);
            self::assertSame($mode==='current'?'0':'-8880',$s['valuation']['difference']);
            self::assertSame($s['valuation']['closing'],$this->read->balanceValue(
                ['day'=>$q['to'],'target'=>'eur','mode'=>$mode,'accounts'=>['other']])['minor']);
            $one=$this->read->statement($q+['text'=>'2020-12']);
            self::assertSame($s['valuation'],$one['valuation']);
            self::assertSame([$amounts[1]],array_column($one['rows'],'converted'));
            self::assertSame($s['rows'][1]['running'],$one['rows'][0]['running']);
        }
        self::assertArrayNotHasKey('valuation',$this->read->statement(['target'=>'']+$year));
        $this->expectException(Problem::class);
        $this->read->report($year+['mode'=>'end']);
    }

    private function assetEdit(string $id): array
    {
        $row=$this->db->fetchAssociative('SELECT name,code,scale,crypto,main,hidden,auto_rate FROM assets WHERE id=?',[$id]);
        return ['asset'=>$id,'revision'=>$this->read->version()]+$row;
    }

    public function testAccountBalancesAddUpAfterConversion(): void
    {
        $q=['day'=>'2016-01-02','target'=>'usd'];
        // 124.50 and 285.50 EUR at 1.25 USD/EUR both land on a half-cent.
        $result=$this->read->balanceValue($q+['accounts'=>['cash','joint1']]);
        self::assertSame('51251',$result['minor']);
        self::assertSame('51251',$result['parts'][0]['converted']);
        self::assertSame('41000',$result['parts'][0]['minor']);
        $friend=$this->read->balanceValue(['day'=>$q['day'],'target'=>'eur','accounts'=>['friend']]);
        self::assertSame('-274',$friend['minor']);
    }

    public function testBalancePanelUsesExportRoundingAndKeepsUnpricedAccounts(): void
    {
        $day = '2016-01-02';
        $rows = iterator_to_array($this->read->balanceRows($day,null,'usd'));
        $forExport = iterator_to_array($this->read->balanceRows($day,['cash','joint1'],'usd'));
        $converted = [];
        foreach ($forExport as $row) {
            self::assertContains($row,$rows);
            if ($row['asset']==='eur') $converted[$row['account']] = $row['converted'];
        }
        self::assertSame('15563',$converted['cash']);
        self::assertSame('35688',$converted['joint1']);
        $rows = iterator_to_array($this->read->balanceRows('2020-02-29',null,'eur'));
        $rub = array_find($rows,fn($row)=>$row['account']==='other' && $row['asset']==='rub');
        self::assertSame('862000',$rub['minor']);
        self::assertNull($rub['converted']);
        self::assertSame('rub',$rub['missing']);
        self::assertFalse($rub['missingTarget']);
    }

    public function testBranchTotalsAndCrossCurrencyBalances(): void
    {
        $uah=$this->write(['kind'=>'asset','instrument'=>'iso:UAH','code'=>'UAH','name'=>'₴','scale'=>2],'add')['op'];
        $this->write($this->assetEdit($uah)+['day'=>'2020-02-29','price'=>'0.025'],'asset');
        $this->write(['lines'=>[$this->line('bank','-500','eur'),$this->line('bank','-550','usd','expense','milk')]]);
        $q=['from'=>'2020-02-29','to'=>'2020-02-29','target'=>$uah,'tree'=>true];
        $r=$this->read->report($q);
        $tree=array_column($r['tree'],null,'ref');
        self::assertSame('-40000',$tree['food']['minor']);
        self::assertSame('-20000',$tree['food']['direct']);
        self::assertSame(2,$tree['food']['n']);
        self::assertSame('-20000',$tree['milk']['minor']);
        self::assertSame('food',$tree['milk']['parent']);
        self::assertNull($this->read->report($q+['ref'=>'milk'])['tree'][0]['parent']);
        self::assertSame('-20000',$this->read->report($q+['ref'=>'food','exactRef'=>true])['tree'][0]['minor']);
        $hits=$this->read->journal($q+['ref'=>'milk'])['ops'][0];
        self::assertArrayNotHasKey('converted',$hits[0]);
        self::assertSame('-20000',$hits[1]['converted']);
        $totals=$this->read->balanceValue(['day'=>$q['to'],'target'=>$uah,'accounts'=>['bank']]);
        self::assertSame('9320000',$totals['minor']);
        self::assertSame([],$totals['missing']);
        $unknown=$this->read->balanceValue(['day'=>$q['from'],'target'=>$uah,'accounts'=>['other']]);
        self::assertNull($unknown['minor']);
        self::assertSame(['rub'],$unknown['missing']);
        $native=$this->read->balanceValue(['day'=>$q['from'],'target'=>'rub','accounts'=>['other']]);
        self::assertSame('862000',$native['minor']);
        $this->expectException(Problem::class);
        $this->read->balanceValue(['day'=>$q['to'],'target'=>'eur','accounts'=>['secret']]);
    }

    public function testBankIsExplicitAndSourceCannotBeSelectedByTicker(): void
    {
        $rule=['day'=>'2020-02-29','method'=>'bank'];
        $this->write($this->assetEdit('usd')+['rule'=>$rule],'asset');
        self::assertSame('ECB',Rates::at($this->db,'2020-02-29')['usd']['source']);
        self::assertSame('fiat',Rates::at($this->db,'2016-01-02')['usd']['source']);
        $this->write($this->assetEdit('rub')+['rule'=>$rule],'asset');
        self::assertArrayNotHasKey('rub',Rates::at($this->db,gmdate('Y-m-d')));
        $private=$this->write(['name'=>'Свой доллар','kind'=>'asset','code'=>'USD','scale'=>2],'add')['op'];
        $this->reject($this->assetEdit($private)+['rule'=>$rule],422,'asset');
        $this->reject($this->assetEdit('btc')+['rule'=>$rule],422,'asset');
        $this->reject(['kind'=>'asset','instrument'=>'iso:USD','code'=>'UAH','name'=>'Проверка','scale'=>2],422,'add');
        self::assertFalse($this->db->fetchOne("SELECT has_table_privilege(current_user,'live_rates','UPDATE')"));
    }

    public function testMoneroUsesSharedPricesOnlyWhenSelectedFromCatalog(): void
    {
        $local=$this->write(['kind'=>'asset','name'=>'Своя XMR','code'=>'XMR','scale'=>12,'crypto'=>true],'add')['op'];
        $id=$this->write(['kind'=>'asset','instrument'=>'native:monero'],'add')['op'];
        $asset=$this->assetEdit($id);
        self::assertSame('XMR',$asset['code']);
        self::assertSame(12,$asset['scale']);
        self::assertTrue($asset['crypto']);
        self::assertTrue($asset['auto_rate']);
        $this->write(['lines'=>[$this->line('coins','-500000000000',$id)]]);
        $q=['from'=>'2020-02-29','to'=>'2020-02-29','asset'=>$id,'target'=>'eur'];
        self::assertSame('-2500',$this->read->report($q)['groups'][0]['minor']);
        self::assertSame('-5000',$this->read->report($q+['mode'=>'current'])['groups'][0]['minor']);
        self::assertArrayNotHasKey($local,Rates::at($this->db,'2020-02-29'));
    }

    public function testTokenIdentityInceptionGoldAndLivePrice(): void
    {
        self::assertArrayNotHasKey('mtl',Rates::at($this->db,'2021-05-31'));
        self::assertSame('peg',Rates::at($this->db,'2021-06-01')['mtl']['source']);
        $token=$this->db->fetchOne("SELECT id FROM instruments WHERE code='AUMTL'");
        $new=['kind'=>'asset','code'=>'AUMTL','crypto'=>true,'scale'=>7];
        $id=$this->write($new+['name'=>'Золото','instrument'=>$token],'add')['op'];
        $other=$this->write($new+['name'=>'Другой эмитент'],'add')['op'];
        $quotes=Rates::at($this->db,'2021-11-29');
        self::assertSame('gold',$quotes[$id]['source']);
        self::assertSame('100.0000000',bcdiv($quotes[$id]['n'],$quotes[$id]['d'],7));
        self::assertArrayNotHasKey($other,$quotes);
        self::assertArrayNotHasKey($id,Rates::at($this->db,'2021-11-28'));
        $day=$this->db->fetchOne("SELECT timezone('Europe/Berlin',now())::date");
        $live=Rates::at($this->db,$day,'Europe/Berlin')['gel'];
        self::assertNotNull($live['observed']);
        self::assertSame('0.33333333',bcdiv($live['n'],$live['d'],8));
        self::assertArrayNotHasKey('gel',Rates::at($this->db,Clock::day($day)->modify('-1 day')->format('Y-m-d'),'Europe/Berlin'));
    }

    public function testDatedPegsCsvAndIsolation(): void
    {
        $private=$this->write(['name'=>'Частная','code'=>'USD','kind'=>'asset','scale'=>2],'add')['op'];
        $this->assertArrayNotHasKey($private,Rates::at($this->db,'2020-02-29'));
        $dates=['from'=>'2020-02-28','to'=>'2020-03-02','asset'=>$private,'target'=>'usd'];
        $csv="\xEF\xBB\xBFДата;Курс\r\n2020-02-28;2\r\n2020-02-29;3,25";
        $rules=new Drengi\RateRules($this->db);
        self::assertSame(2,$rules->preview($private,$csv)['added']);
        self::assertArrayNotHasKey($private,Rates::at($this->db,'2020-02-29'));
        $this->write($this->assetEdit($private)+compact('csv'),'asset');
        self::assertSame(2,$rules->preview($private,$csv)['same']);
        foreach (['2020-02-29,0','2020-02-30,1.5',"2020-02-28,3\n2020-02-28,1",'2020-02-28,1e8'] as $bad) {
            $this->reject($this->assetEdit($private)+['csv'=>$bad],422,'asset');
        }
        $this->reject($this->assetEdit($private)+['csv'=>'2020-02-28,9'],409,'asset');
        $this->write($this->assetEdit($private)+['csv'=>'2020-02-28,9','replace'=>true],'asset');
        $peg=['method'=>'peg','day'=>'2020-03-01','anchor'=>'usd','factor'=>'2.5'];
        $this->write($this->assetEdit($private)+['rule'=>$peg],'asset');
        $this->write($this->assetEdit('gel')+['rule'=>['anchor'=>$private,'factor'=>'0.4']+$peg],'asset');
        $history=Rates::history($this->db,'Europe/Berlin',$dates);
        self::assertCount(4,$history);
        self::assertNull($history[0]['n']);
        self::assertSame('3.5750',bcdiv($history[1]['n'],$history[1]['d'],4));
        self::assertSame('2.5000',bcdiv($history[2]['n'],$history[2]['d'],4));
        $chain=Rates::at($this->db,'2020-03-01')['gel'];
        self::assertSame('0.90909090',bcdiv($chain['n'],$chain['d'],8));
        // A same-day exception in an intermediate anchor changes the entire chain.
        $this->write($this->assetEdit($private)+['day'=>'2020-03-01','price'=>'5'],'asset');
        $chain=Rates::at($this->db,'2020-03-01')['gel'];
        self::assertSame('2',bcdiv($chain['n'],$chain['d']));
        $this->write($this->assetEdit($private)+['rule'=>['method'=>'none','day'=>'2020-03-02']],'asset');
        self::assertArrayNotHasKey('gel',Rates::at($this->db,'2020-03-02'));
        $this->db->fetchOne("SELECT set_config('drengi.book','other',true)");
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM rate_rules'));
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM manual_rates'));
        self::assertSame([],Rates::at($this->db,'2020-03-01'));
    }

    public function testBackdatedCycleAndDisjointPegs(): void
    {
        $peg=['method'=>'peg','day'=>'2020-04-01','factor'=>'1','anchor'=>'rub'];
        $this->write($this->assetEdit('gel')+['rule'=>$peg],'asset');
        $this->write($this->assetEdit('rub')+['rule'=>['method'=>'market','day'=>'2020-04-01']],'asset');
        $this->write($this->assetEdit('rub')+['rule'=>['anchor'=>'gel','day'=>'2020-01-01']+$peg],'asset');
        // Removing the April boundary retroactively would make the two intervals overlap.
        $this->db->beginTransaction();
        $this->reject($this->assetEdit('rub')+['rule'=>['method'=>'remove','day'=>'2020-04-01']],422,'asset');
        $this->db->rollBack();
        self::assertCount(2,(new Drengi\RateRules($this->db))->list('rub'));
        $this->reject($this->assetEdit('rub')+['rule'=>$peg],422,'asset');
        $this->reject($this->assetEdit('rub')+['rule'=>['anchor'=>'secret']+$peg],422,'asset');
    }

    public function testVoidingLastUseDoesNotUnlockAssetPrecision(): void
    {
        self::assertFalse($this->read->assetUsed('gel'));
        $saved=$this->write(['lines'=>[$this->line('bank','-900','gel')]]);
        $this->write($saved+['reason'=>'Дубль'],'void');
        self::assertTrue($this->read->assetUsed('gel'));
        $error=$this->reject(['scale'=>3]+$this->assetEdit('gel'),422,'asset');
        self::assertStringContainsString('точность фиксированы',$error->getMessage());
    }

    public function testManualRatesAndAssetChanges(): void
    {
        $date='2020-02-29';
        $q=['day'=>$date,'asset'=>'btc','name'=>'₿','code'=>'BTC','scale'=>8,'crypto'=>true,'main'=>false,
            'auto_rate'=>true,'hidden'=>false,'price'=>'0.5'];
        $edit=fn()=>['revision'=>$this->read->version()]+$q;
        $this->reject(['scale'=>7]+$edit(),422,'asset');
        $this->reject(['previous'=>['name'=>'Устаревшая версия']]+$edit(),409,'asset');
        $this->reject(['hidden'=>true,'main'=>true]+$edit(),422,'asset');
        $this->reject(['price'=>'1e3']+$edit(),422,'asset');
        $stale=$edit();
        $this->write($stale,'asset');
        $this->reject($stale,409,'asset');
        $r=Rates::at($this->db,$date)['btc'];
        self::assertSame('manual',$r['source']);
        self::assertSame('500000000000000000000000',$r['n']);
        self::assertSame('crypto',Rates::at($this->db,'2020-03-01')['btc']['source']);
        $this->write(['lines'=>[$this->line('coins','-1000000','btc')]]);
        $report=$this->read->report(['from'=>$date,'to'=>$date]);
        self::assertSame('-1',$report['groups'][0]['minor']);
        $this->write(['auto_rate'=>false,'main'=>true]+$edit(),'asset');
        self::assertSame('btc',$this->db->fetchOne('SELECT id FROM assets WHERE main'));
        self::assertSame('manual',Rates::at($this->db,'2020-03-21')['btc']['source']);
        $this->write(['main'=>true,'price'=>null]+$edit(),'asset');
        self::assertSame('crypto',Rates::at($this->db,$date)['btc']['source']);
        self::assertSame('0.5',$this->read->history([])['changes'][0]['prior']->price);
        self::assertFalse($this->db->fetchOne("SELECT has_table_privilege(current_user,'market_rates','UPDATE')"));
    }

    public function testMissingPriceFallsBackToSameDayExchangeOnly(): void
    {
        $this->write(['lines'=>[$this->line('bank','-900','gel','exchange',null),
            $this->line('bank','300','eur','exchange',null)]]);
        $this->write(['lines'=>[$this->line('bank','-900','gel')]]);
        $r=$this->read->report(['from'=>'2020-02-29','to'=>'2020-02-29','kind'=>'expense']);
        self::assertTrue($r['trade']);
        self::assertSame('-300',$r['groups'][0]['minor']);
        self::assertArrayNotHasKey('gel',Rates::at($this->db,'2020-03-01'));
        self::assertArrayNotHasKey('gel2',Rates::at($this->db,'2020-02-29'));
    }

    public function testValuationThroughQuotedLegAndNeutralTransfers(): void
    {
        $range=['from'=>'2020-02-29','to'=>'2020-02-29'];
        $this->write(['lines'=>[$this->line('bank','-800','gel','transfer',null),
            $this->line('cash','800','gel','transfer',null)]]);
        self::assertSame([],$this->read->report($range)['missing']);
        self::assertSame('gel',$this->read->report($range+['account'=>'cash'])['missing'][0]['asset']);
        $this->write(['lines'=>[$this->line('bank','-800','gel','exchange',null),
            $this->line('bank','110','usd','exchange',null)]]);
        $this->write(['lines'=>[$this->line('bank','-1600','gel')]]);
        $r=$this->read->report($range+['kind'=>'expense']);
        self::assertSame('-200',$r['groups'][0]['minor']);
        self::assertSame('trade',Rates::at($this->db,'2020-02-29')['gel']['source']);
        $this->write(['lines'=>[
            ['when'=>'2020-02-29 23:30:00']+$this->line('bank','-800','amd','exchange',null),
            ['when'=>'2020-02-29 23:30:00']+$this->line('bank','110','usd','exchange',null)]]);
        self::assertArrayNotHasKey('amd',Rates::at($this->db,'2020-02-29','Europe/Helsinki'));
        self::assertSame('trade',Rates::at($this->db,'2020-03-01','Europe/Helsinki')['amd']['source']);
    }

    public function testReconciliationIsInclusiveToTheSecondAcrossTimezones(): void
    {
        self::assertArrayNotHasKey('timezone',$this->read->catalog()['book']);
        $this->write(['lines'=>[$this->line()]]);
        $settings=['revision'=>$this->read->version(),'account'=>'bank'];
        foreach (['2020-02-29','2020-02-29T15:23:05','2020-02-29T15:23:05+01:00','2020-02-30T00:00:00Z','2099-12-31T00:00:00Z'] as $bad) {
            $this->reject(['through'=>$bad]+$settings,422,'settings');
        }
        $cut='2020-02-29T15:23:05Z';
        $this->write(['through'=>$cut]+$settings,'settings');
        self::assertSame($cut,array_column($this->read->catalog()['objects'],'through','id')['bank']);
        $this->reject(['lines'=>[$this->line()]],409);
        $this->write(['lines'=>[['when'=>'2020-02-29 16:23:06']+$this->line('bank','-90')]]);
        $q=['account'=>'bank','after'=>$cut,'target'=>'eur'];
        foreach (['Europe/Berlin'=>'2020-02-29','Asia/Tokyo'=>'2020-03-01'] as $zone=>$day) {
            $r=new Reports($this->db,$zone);
            $live=Selection::resolve($this->db,$zone,['account'=>'bank','period'=>'after']);
            self::assertSame([$day,$cut],[$live['from'],$live['after']]);
            $filter=$q+['from'=>$day,'to'=>$day];
            $s=$r->statement($filter);
            self::assertSame(1,$s['total']);
            self::assertSame('90',$s['totals'][0]['outgoing']);
            self::assertSame('226500',$s['totals'][0]['initial']);
            self::assertSame('226410',$s['totals'][0]['closing']);
            self::assertSame('226500',$s['valuation']['initial']);
            self::assertSame(1,$r->journal($filter)['total']);
            $bank=array_filter($r->atCutoff($cut),fn($v)=>$v['account']==='bank');
            self::assertSame('226500',array_column($bank,'minor','asset')['eur']);
        }
        $this->write(['account'=>'bank','through'=>'2020-02-29T15:23:06Z','revision'=>$this->read->version()],'settings');
        $live=Selection::resolve($this->db,'Europe/Berlin',['account'=>'bank','period'=>'after']);
        self::assertSame('2020-02-29T15:23:06Z',$live['after']);
        self::assertSame(0,$this->read->statement(['to'=>'2020-02-29']+$live)['total']);
        $frozen=['account'=>'bank','since'=>$cut,'from'=>'2020-02-29','to'=>'2020-02-29'];
        self::assertSame(1,$this->read->statement($frozen)['total']);
        self::assertSame(1,$this->read->journal($frozen)['total']);
    }

    public function testCurrencyOrder(): void
    {
        $ids=fn()=>array_column($this->read->catalog()['assets'],'id');
        $move=fn($id,$anchor=null,$after=false)=>['kind'=>'asset','parent'=>null,'revision'=>$this->read->version()]+compact('id','anchor','after');
        $before=$this->read->catalog();
        $q=$move('btc','rub')+['request'=>'85401eea-b511-4bbe-b318-634fbfacff4f'];
        $this->write($q,'move');
        self::assertTrue($this->write($q,'move')['replayed']);
        self::assertSame(['eur','btc','rub','usd','mtl','xlm','gel','gel2','amd'],$ids());
        $change=$this->read->history([])['changes'][0];
        self::assertSame(4,$change['prior']->position);
        self::assertSame(2,$change['result']->position);
        $this->reject(['revision'=>$q['revision']]+$move('rub'),409,'move');
        foreach ([$move('eur'),$move('rub','eur'),$move('rub','cash'),$move('cash'),$move('usd','usd'),
            $move('btc','rub'),['parent'=>'rub']+$move('usd')] as $bad) {
            $this->reject($bad,422,'move');
        }
        $this->write($move('gel2','btc',true),'move');
        $this->write($move('rub'),'move');
        self::assertSame(['eur','btc','gel2','usd','mtl','xlm','gel','amd','rub'],$ids());
        $after=$this->read->catalog();
        self::assertEqualsCanonicalizing($before['assets'],$after['assets']);
        self::assertSame($before['objects'],$after['objects']);
        $new=$this->write(['kind'=>'asset','name'=>'Тест','code'=>'TEST','scale'=>2],'add');
        self::assertSame($new['op'],array_slice($ids(),-1)[0]);
        $stale=$move('rub','usd');
        $this->write(['main'=>true]+$this->assetEdit('usd'),'asset');
        $this->reject($stale,409,'move');
        self::assertSame('usd',$ids()[0]);
        $this->reject($move('usd'),422,'move');
    }

    public function testAccountPlacementAndOrdering(): void
    {
        $children=fn($folder)=>$this->db->fetchFirstColumn("SELECT id FROM objects WHERE parent=? ORDER BY position,id",[$folder]);
        $move=fn($id,$parent,$anchor=null,$after=false)=>['revision'=>$this->read->version()]+compact('id','parent','anchor','after');
        $balances=Reports::balances($this->db,'2099-12-31','Europe/Berlin');
        $this->write($move('reserve','family','cash'),'move');
        self::assertSame(['reserve','cash','bank','other'],$children('family'));
        $q=$move('reserve','digital','stellar',true);
        $this->write($q,'move');
        self::assertSame(['stellar','reserve','coins'],$children('digital'));
        $this->reject($q,409,'move');
        $this->reject($move('cash','bank'),422,'move');
        $this->reject($move('bank','family','stellar'),422,'move');
        $this->reject($move('friend','family'),422,'move');
        $this->reject($move('store','family'),422,'move');
        $this->reject($move('food','family'),422,'move');
        $this->write($move('digital','family','cash',true),'move');
        self::assertSame(['cash','digital','bank','other'],$children('family'));
        $this->reject($move('family','digital'),422,'move');
        $this->reject($move('family','family'),422,'move');
        $this->write($move('digital',null,'family'),'move');
        $this->write(['revision'=>$this->read->version(),'account'=>'reserve','parent'=>null],'settings');
        self::assertNull($this->db->fetchOne("SELECT parent FROM objects WHERE id='reserve'"));
        $this->write(['revision'=>$this->read->version(),'account'=>'reserve','parent'=>'family'],'settings');
        self::assertSame(['cash','bank','other','reserve'],$children('family'));
        $this->write(['kind'=>'account','parent'=>'digital','name'=>'Наличные'],'add');
        $this->reject($move('cash','digital'),422,'move');
        self::assertEqualsCanonicalizing($balances,Reports::balances($this->db,'2099-12-31','Europe/Berlin'));
    }

    public function testAccountRenameKeepsBothAccountsAndChecksPreviousName(): void
    {
        $edit=fn($name)=>['account'=>'bank','name'=>$name,'revision'=>$this->read->version()];
        $this->reject($edit('   '),422,'settings');
        $this->reject($edit(str_repeat('я',65)),422,'settings');
        $this->write($edit(' Наличные '),'settings');
        $this->reject($edit('Забытое имя')+['previous'=>['name'=>'Основная карта']],409,'settings');
        $matches=fn($parent,$name)=>$this->db->fetchFirstColumn(
            "SELECT id FROM objects WHERE kind='account' AND parent=? AND name=? ORDER BY id",[$parent,$name]);
        self::assertSame(['bank','cash'],$matches('family','Наличные'));
        $this->write($edit('Биржа')+['parent'=>'digital'],'settings');
        self::assertSame(['bank','coins'],$matches('digital','Биржа'));
    }

    public function testOnlyChildCanMoveToEmptyGroup(): void
    {
        $this->write(['id'=>'milk','parent'=>'cafe','revision'=>$this->read->version()],'move');
        self::assertSame('cafe',$this->db->fetchOne("SELECT parent FROM objects WHERE id='milk'"));
    }

    public function testDefaultArticlesArePinnedAndUsableAfterRenaming(): void
    {
        foreach (['category'=>'food','source'=>'wage'] as $kind=>$other) {
            $id=$this->db->fetchOne('SELECT id FROM objects WHERE kind=? AND is_default',[$kind]);
            $revision=$this->read->version();
            $name='Разобрать';
            $edit=['object'=>$id]+compact('name','revision');
            $this->reject($edit+['hidden'=>true],422,'settings');
            $this->reject($edit+['parent'=>$other],422,'settings');
            $this->reject(compact('kind','id','revision'),422,'remove');
            $this->reject(['id'=>$id,'parent'=>null,'revision'=>$revision],422,'move');
            $this->reject(['id'=>$other,'parent'=>null,'anchor'=>$id,'revision'=>$revision],422,'move');
            $this->reject(['id'=>$other,'parent'=>$id,'revision'=>$revision],422,'move');
            $this->reject(['kind'=>$kind,'name'=>'Дочерняя','parent'=>$id],422,'add');
            $this->write($edit,'settings');
            $list=array_values(array_filter($this->read->catalog()['objects'],fn($o)=>$o['kind']===$kind));
            self::assertTrue($list[0]['is_default']);
            self::assertSame($name,$list[0]['name']);
            self::assertSame($id,$list[0]['id']);
            $expense=$kind==='category';
            $line=$this->line(kind:$expense?'expense':'income',minor:$expense?'-10':'10');
            unset($line['ref']);
            $this->write(['lines'=>[$line,['ref'=>$other]+$line]]);
            $filter=['from'=>'2020-02-29','to'=>'2020-02-29','ref'=>$id];
            self::assertSame(1,$this->read->journal($filter)['total']);
            self::assertSame($line['minor'],$this->read->report($filter+['tree'=>true])['tree'][0]['minor']);
            $this->reject(['lines'=>[['ref'=>'unknown']+$line]]);
        }
        $this->expectExceptionMessage('Нельзя заменить служебную статью');
        (new BulkEdit($this->db,'UTC'))->preview(['field'=>'category','merge'=>'uncategorized','value'=>'food']);
    }

    public function testTagNamesAreUniqueAcrossBranchesAndHiddenTags(): void
    {
        $this->write(['kind'=>'tag','name'=>'Общий тег','parent'=>'t1','hidden'=>true],'add');
        $this->reject(['kind'=>'tag','name'=>' общий  ТЕГ '],422,'add');
        $this->reject(['kind'=>'tag','name'=>'[Общий]'],422,'add');
        $other=$this->write(['kind'=>'tag','name'=>'Другой'],'add')['op'];
        $edit=['object'=>$other,'revision'=>$this->read->version()];
        $this->reject($edit+['name'=>'ОБЩИЙ ТЕГ'],422,'settings');
        $this->write($edit+['name'=>'другой'],'settings');
        $this->write(['kind'=>'category','name'=>'Общий тег'],'add');
    }

    public function testTreeEditsPreserveReferencesAndStayInsideOneCatalog(): void
    {
        $edit=fn($object,$name,$parent)=>compact('object','name','parent')+['revision'=>$this->read->version()];
        $move=fn($id,$parent,$anchor=null)=>compact('id','parent','anchor')+['revision'=>$this->read->version()];
        $rows=fn($kind)=>$this->db->fetchFirstColumn('SELECT id FROM objects WHERE kind=? AND parent IS NULL ORDER BY position,id',[$kind]);
        $folders=$rows('folder');
        $entries=$this->db->fetchAllAssociative('SELECT id,account,ref,tags FROM entries ORDER BY id');
        foreach ([['category','cafe','food'],['source','gift','wage'],['tag','t2','t1']] as [$kind,$id,$target]) {
            $this->write($move($id,null,$target),'move');
            self::assertSame($id,$rows($kind)[$kind==='tag'?0:1]);
            $this->write($move($id,$target),'move');
            $this->reject($move($target,$id),422,'move');
            $this->reject($move($id,$id),422,'move');
            $this->reject($edit($target,'Тест',$id),422,'settings');
            $this->reject($edit($id,'   ',null),422,'settings');
            $this->reject($edit($id,'Тест','family'),422,'settings');
            $q=$edit($id,'Новое имя',null);
            $this->write($q,'settings');
            $this->reject($q,409,'settings');
            self::assertSame('Новое имя',$this->db->fetchOne('SELECT name FROM objects WHERE id=? AND parent IS NULL',[$id]));
        }
        $this->reject($edit('gift','зАРпЛАТА',null),422,'settings');
        $this->reject($move('food',null,'wage'),422,'move');
        $this->reject($move('food','wage'),422,'move');
        $this->reject($move('family','food'),422,'move');
        $this->reject($edit('me','Смена автора',null),422,'settings');
        $this->reject($edit('bank','Другой счёт',null),422,'settings');
        $this->reject($edit('secret','Чужой объект',null),422,'settings');
        $this->write($edit('food','Еда','cafe'),'settings');
        self::assertSame('food',$this->db->fetchOne("SELECT parent FROM objects WHERE id='milk'"));
        self::assertSame($folders,$rows('folder'));
        self::assertSame($entries,$this->db->fetchAllAssociative('SELECT id,account,ref,tags FROM entries ORDER BY id'));
    }

    public function testAccountAndFolderDescriptions(): void
    {
        $description="Первая строка\n<текст> & [метка]  ";
        foreach (['account'=>'account','folder'=>'object'] as $kind=>$key) {
            $name='Новый '.$kind;
            $id=$this->write(compact('kind','name','description'),'add')['op'];
            $settings=fn()=>[$key=>$id,'name'=>$name,'revision'=>$this->read->version()];
            $this->write(['hidden'=>true]+$settings(),'settings');
            $item=array_column($this->read->catalog()['objects'],null,'id')[$id];
            self::assertSame($description,$item['description']);
            foreach ([null,[],42,"a\0b",str_repeat('я',10001)] as $bad) {
                $this->reject(['description'=>$bad]+$settings(),422,'settings');
            }
            if ($kind==='account') {
                $this->reject(['description'=>'','previous'=>['description'=>'другое']]+$settings(),409,'settings');
            }
            $change=$this->write(['description'=>'']+$settings(),'settings');
            self::assertSame([$description,''],$this->db->fetchNumeric(
                "SELECT prior->>'description',result->>'description' FROM history WHERE version=?",[$change['version']]));
            self::assertSame('',$this->db->fetchOne('SELECT description FROM objects WHERE id=?',[$id]));
        }
        $this->reject(['kind'=>'tag','name'=>'Тег','description'=>'Текст'],422,'add');
        $this->reject(['object'=>'food','name'=>'Еда','description'=>'Текст','revision'=>$this->read->version()],422,'settings');
    }

    public function testFolderIconAndSubtree(): void
    {
        $icon=$this->write(['pixels'=>base64_encode(str_repeat("\xff\xff\x88\xff",4096))],'icon')['op'];
        $folder=$this->write(['kind'=>'folder','name'=>'Карты','icon'=>$icon],'add')['op'];
        $this->reject(['remove'=>$icon],409,'icon');
        $edit=fn($object,$name,$parent,$icon)=>compact('object','name','parent','icon')+['revision'=>$this->read->version()];
        $this->write($edit('family','Карты',$folder,$icon),'settings');
        $this->reject($edit($folder,'Круг','family',null),422,'settings');
        $this->reject($edit('family','Карты',null,$icon),422,'settings');
        $this->write($edit($folder,'Банки',null,null),'settings');
        $this->reject(['remove'=>$icon],409,'icon');
        $this->write($edit('family','Счета',null,null),'settings');
        self::assertSame('family',$this->db->fetchOne("SELECT parent FROM objects WHERE id='bank'"));
        $this->write(['remove'=>$icon],'icon');
        $this->reject($edit($folder,'Тест',null,$icon),422,'settings');
        $this->reject(['kind'=>'folder','name'=>'Тест','icon'=>$icon],422,'add');
    }

    public function testExcludedAccountRequiresExplicitSettings(): void
    {
        $q=fn($account,$parent,$excluded)=>compact('account','parent','excluded')+['revision'=>$this->read->version()];
        $stored=fn()=> $this->db->fetchAssociative("SELECT parent,excluded,hidden FROM objects WHERE id='store'");
        $before=Reports::balances($this->db,'2099-12-31','Europe/Berlin');
        $this->write($q('store',null,false),'settings');
        self::assertSame(['parent'=>null,'excluded'=>false,'hidden'=>false],$stored());
        $this->write($q('store',null,true),'settings');
        $this->write($q('store','family',false),'settings');
        self::assertSame(['parent'=>'family','excluded'=>false,'hidden'=>false],$stored());
        $this->reject($q('store','family',true),422,'settings');
        $this->reject($q('friend',null,true),422,'settings');
        $this->reject($q('store',null,true)+['id'=>'store'],422,'move');
        $this->write($q('store',null,true),'settings');
        self::assertSame(['parent'=>null,'excluded'=>true,'hidden'=>false],$stored());
        $this->reject(['kind'=>'account','name'=>'Долг','debt'=>true,'excluded'=>true],422,'add');
        $this->reject(['kind'=>'folder','name'=>'Группа','excluded'=>true],422,'add');
        $id=$this->write(['kind'=>'account','name'=>'Вне итогов','excluded'=>true],'add')['op'];
        self::assertTrue($this->db->fetchOne('SELECT excluded FROM objects WHERE id=?',[$id]));
        self::assertEqualsCanonicalizing($before,Reports::balances($this->db,'2099-12-31','Europe/Berlin'));
    }

    public function testArchivePreservesTreeHistoryAndBalances(): void
    {
        $objects=fn()=>array_column($this->read->catalog()['objects'],null,'id');
        $before=$objects();
        $balances=Reports::balances($this->db,'2099-01-01','Europe/Berlin');
        $lines=$this->read->lines('group1');
        foreach (['bank','store','family','food','wage','t1'] as $id) {
            $target=$before[$id]['kind']==='account'?['account'=>$id]:['object'=>$id,'name'=>$before[$id]['name']];
            $q=$target+['revision'=>$this->read->version(),'hidden'=>true];
            $this->reject(['hidden'=>'false']+$q,422,'settings');
            $change=$this->write($q,'settings');
            $this->reject($q,409,'settings');
            $entry=$this->read->history(['op'=>$change['op']])['changes'][0];
            self::assertFalse($entry['prior']->hidden);
            self::assertTrue($entry['result']->hidden);
            self::assertSame(array_replace_recursive($before,[$id=>['hidden'=>true]]),$objects());
            self::assertSame($lines,$this->read->lines('group1'));
            self::assertEqualsCanonicalizing($balances,Reports::balances($this->db,'2099-01-01','Europe/Berlin'));
            $this->write($target+['revision'=>$change['version'],'hidden'=>false],'settings');
            self::assertSame($before,$objects());
        }
        $this->reject(['account'=>'bank','hidden'=>true,'previous'=>['hidden'=>true],'revision'=>$this->read->version()],409,'settings');
    }

    private function batch(array $q): array
    {
        $plan=(new BulkEdit($this->db,'Europe/Berlin'))->preview($q);
        $this->write($q+['token'=>$plan['token']],'bulk');
        return $plan;
    }

    private function blockedBatch(array $q,string $why): void
    {
        try {
            (new BulkEdit($this->db,'Europe/Berlin'))->preview($q);
            self::fail('Недопустимая выборка принята');
        } catch (Problem $p) {
            self::assertStringContainsString($why,$p->getMessage());
        }
    }

    public function testMentionsBelongToOneLineFollowNamesAndKeepHistory(): void
    {
        $line=['note'=>'[Кино] и [КИНО] для [Поездка]']+$this->line();
        $draft=['lines'=>[$line,['tags'=>[]]+$this->line()]];
        (new Editor($this->db,'Europe/Berlin'))->preview($draft);
        self::assertFalse($this->db->fetchOne("SELECT id FROM objects WHERE name='Кино'"));
        $saved=$this->write($draft);
        $id=$this->db->fetchOne("SELECT id FROM objects WHERE name='Кино'");
        [$first,$second]=$this->read->lines($saved['op']);
        self::assertSame(['t1',$id],$first['tags']);
        self::assertSame(['',$id,' и ',$id,' для ','t1',''],$first['mentions']['parts']);
        self::assertSame(['t1'],$first['mentions']['manual']);
        self::assertSame([],$second['tags']);
        $this->reject(['kind'=>'tag','id'=>$id,'revision'=>$this->read->version()],422,'remove');
        $this->write(['object'=>$id,'name'=>'Театр','revision'=>$this->read->version()],'settings');
        $filter=['from'=>'2020-02-29','to'=>'2020-02-29','tag'=>$id];
        self::assertSame(0,$this->read->journal($filter+['text'=>'[Кино]'])['total']);
        $hit=$this->read->journal($filter+['text'=>'[Театр]']);
        self::assertSame('-7500',$hit['totals'][0]['minor']);
        self::assertSame([true,false],array_column($hit['ops'][0],'matched'));
        $op=$this->read->operation($saved['op']);
        self::assertSame('[Театр] и [Театр] для [Поездка]',$op['lines'][0]['note']);
        self::assertSame('Кино',$op['changes'][0]['result'][0]->tagNames->$id);
        self::assertSame('[Кино] и [Кино] для [Поездка]',$op['changes'][0]['result'][0]->note);
        $this->reject(['lines'=>[['previousNote'=>$first['note']]+$first,$second]]+$saved,409);
        $this->write(['lines'=>[['note'=>'Остался ручной тег']+$op['lines'][0],$second]]+$saved);
        self::assertSame(['t1'],$this->read->lines($saved['op'])[0]['tags']);
    }

    public function testBulkRemovesOnlyTheLinkInProseAndMergesEveryOccurrence(): void
    {
        $draft=fn($note)=>['note'=>$note,'tags'=>[]]+$this->line();
        $op=$this->write(['lines'=>[$draft('[Книга]  [Поездка]'),$draft('[Книга] для [Книга].'),
            $draft('[Книга]'),$draft('Без тега')]])['op'];
        $id=$this->db->fetchOne("SELECT id FROM objects WHERE name='Книга'");
        $filter=['from'=>'2020-02-29','to'=>'2020-02-29','tag'=>$id];
        $preview=$this->batch(compact('filter')+['field'=>'tagRemove','value'=>$id]);
        self::assertSame(3,$preview['lines']);
        $lines=$this->read->lines($op);
        self::assertSame(['[Поездка]','［Книга］ для ［Книга］.','','Без тега'],array_column($lines,'note'));
        self::assertSame([['t1'],[],[],[]],array_column($lines,'tags'));
        $filter['tag']='t1';
        $this->batch(compact('filter')+['field'=>'comment','value'=>'[Чтение] [Чтение]']);
        $other=$this->db->fetchOne("SELECT id FROM objects WHERE name='Чтение'");
        $this->batch(['field'=>'tag','merge'=>$other,'value'=>'t1']);
        $row=$this->read->lines($op)[0];
        self::assertSame(['t1'],$row['tags']);
        self::assertSame("[Поездка]\n[Поездка] [Поездка]",$row['note']);
        self::assertSame('Чтение',$this->read->history(compact('op'))['changes'][0]['prior'][0]->tagNames->$other);
    }

    public function testBulkUsesMatchedPositionsAcrossPagesAndRechecksPreview(): void
    {
        $filter=['from'=>'1900-01-01','to'=>'2100-12-31','ref'=>'food','min'=>'1','asset'=>'eur'];
        $q=compact('filter')+['field'=>'tagAdd','value'=>'t2'];
        $bulk=new BulkEdit($this->db,'Europe/Berlin');
        $plan=$bulk->preview($q);
        $total=$this->read->journal($filter)['total'];
        self::assertGreaterThan(60,$total);
        self::assertSame($total,$plan['operations']);
        self::assertCount(60,$plan['rows']);
        $params=$q+['token'=>$plan['token'],'request'=>'77d81ffa-362a-4fff-bb81-f27d6451c609'];
        $more=$bulk->preview($params+['offset'=>60]);
        self::assertNotSame($plan['rows'][0][0]['id'],$more['rows'][0][0]['id']);
        self::assertSame(0,$this->read->version());
        $this->reject(['value'=>'t1']+$params,409,'bulk');
        $this->reject(['filter'=>['text'=>'Кофе']+$filter]+$params,409,'bulk');
        $this->reject($q,409,'bulk');
        $before=$this->read->lines('group1');
        $this->write($params,'bulk');
        self::assertTrue($this->write($params,'bulk')['replayed']);
        $op=$this->read->operation('group1');
        self::assertGreaterThan(0,$op['version']);
        self::assertSame($before[1],$op['lines'][1]);
        self::assertSame(['t2'],$op['lines'][0]['tags']);
        self::assertSame($before[0]['id'],$op['lines'][0]['id']);
        self::assertSame($total,$this->read->journal(['tag'=>'t2']+$filter)['total']);
        self::assertSame(0,$bulk->preview($q)['lines']);
        $this->reject($q+['token'=>$plan['token']],409,'bulk');
        $this->batch(['field'=>'tagRemove']+$q);
        self::assertSame($before,$this->read->lines('group1'));
        $this->batch(['field'=>'category','value'=>'cafe']+$q);
        self::assertSame(['cafe','home'],array_column($this->read->lines('group1'),'ref'));
    }

    public function testCurrencyMergeMovesPricesSettingsOpeningAndKeepsAudit(): void
    {
        $db=$this->db;
        $db->executeStatement("UPDATE assets SET scale=4 WHERE id='gel'");
        $db->executeStatement("UPDATE objects SET allowed=ARRAY['gel2','gel','eur'],preferred='gel2' WHERE id='bank'");
        $db->executeStatement("INSERT INTO manual_rates VALUES ('personal','gel2','2020-01-01',0.3)");
        $db->executeStatement("INSERT INTO rate_rules VALUES ('personal','amd','2020-01-01','peg','gel2',1),
            ('personal','gel2','2020-01-02','manual',NULL,NULL)");
        $db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,asset,minor,note,tags)
            VALUES('personal','initial','2000-01-01','2000-01-01','archive','opening','bank','gel2',1234,'','{}')");
        $op=$this->write(['lines'=>[$this->line('bank','-123','gel2')]]);
        $old=$this->read->lines($op['op'])[0];
        $plan=$this->batch(['field'=>'asset','merge'=>'gel2','value'=>'gel']);
        self::assertSame(1,$plan['openings']);
        self::assertSame(2,$plan['operations']);
        self::assertSame(['prices'=>1,'rules'=>2,'accounts'=>1],$plan['links']);
        self::assertFalse($db->fetchOne("SELECT 1 FROM assets WHERE id='gel2'"));
        self::assertSame('gel',$db->fetchOne("SELECT preferred FROM objects WHERE id='bank'"));
        self::assertSame('{gel,eur}',$db->fetchOne("SELECT allowed FROM objects WHERE id='bank'"));
        self::assertSame('gel',$db->fetchOne("SELECT anchor FROM rate_rules WHERE asset='amd'"));
        self::assertSame('manual',$db->fetchOne("SELECT method FROM rate_rules WHERE asset='gel'"));
        self::assertSame('0.3',$db->fetchOne("SELECT trim_scale(eur)::text FROM manual_rates WHERE asset='gel'"));
        self::assertSame('123400',$this->read->lines('initial')[0]['minor']);
        self::assertSame(array_replace($old,['minor'=>'-12300','asset'=>'gel']),$this->read->lines($op['op'])[0]);
        self::assertSame('gel2',$this->read->operation($op['op'])['changes'][0]['prior'][0]->asset);
        self::assertSame(2,$this->read->catalog()['merged'][0]->scale);
        self::assertSame('gel',$this->read->catalog()['merged'][0]->into);
        self::assertSame(3,$db->fetchOne("SELECT count(*) FROM history WHERE action IN ('edit','merge') AND actor_id='me'"));
        $this->reject($op+['reason'=>'Старая версия'],409,'void');
    }

    public function testBatchKeepsTheSelectionAndRejectsConflictingRates(): void
    {
        $filter=['from'=>'1900-01-01','to'=>'2100-12-31','text'=>'Пополнение наличных','account'=>'cash'];
        $q=['field'=>'tagAdd','value'=>'t2','filter'=>$filter];
        $plan=(new BulkEdit($this->db,'Europe/Berlin','session1'))->preview($q);
        self::assertSame(1,$plan['lines']);
        $this->reject($q+['token'=>$plan['token']],409,'bulk');
        $this->batch($q);
        self::assertSame([[],['t2']],array_column($this->read->lines('transfer1'),'tags'));
        $op=$this->write(['lines'=>[$this->line('bank','-123','gel2')]]);
        $this->batch(['field'=>'asset','value'=>'gel','filter'=>['asset'=>'gel2','from'=>'2020-02-29','to'=>'2020-02-29']]);
        self::assertSame('gel',$this->read->lines($op['op'])[0]['asset']);
        self::assertTrue($this->db->fetchOne("SELECT hidden FROM assets WHERE id='gel2'"));
        $this->db->executeStatement("INSERT INTO rate_rules VALUES ('personal','gel2','2021-01-01','peg','gel',1)");
        $this->blockedBatch(['field'=>'asset','merge'=>'gel2','value'=>'gel'],'Замкнутая цепочка');
        $copy=$this->write(['kind'=>'asset','name'=>'Евро','code'=>'EUR','scale'=>2],'add')['op'];
        $this->db->executeStatement("INSERT INTO manual_rates VALUES ('personal',?,'2021-01-01',0.9)",[$copy]);
        $this->blockedBatch(['field'=>'asset','merge'=>$copy,'value'=>'eur'],'ручных цен');
    }

    public function testMergeTreeTagAndFee(): void
    {
        $op=$this->write(['lines'=>[['tags'=>['t1','t2']]+$this->line()]]);
        $this->blockedBatch(['field'=>'tag','merge'=>'t1','value'=>'t2'],'вложенным');
        $this->batch(['field'=>'tag','merge'=>'t2','value'=>'t1']);
        self::assertSame(['t1'],$this->read->lines($op['op'])[0]['tags']);
        $this->db->fetchOne("SELECT set_config('drengi.member','me',true)");
        $this->write(['feeCategory'=>'food','previous'=>null],'settings');
        $this->db->fetchOne("SELECT set_config('drengi.member','u2',true)");
        $this->blockedBatch(['field'=>'category','merge'=>'food','value'=>'cafe'],'администратор');
        $this->db->fetchOne("SELECT set_config('drengi.member','me',true)");
        $this->batch(['field'=>'category','merge'=>'food','value'=>'cafe']);
        self::assertSame('cafe',$this->db->fetchOne('SELECT fee_category FROM books'));
        self::assertSame('cafe',$this->db->fetchOne("SELECT parent FROM objects WHERE id='milk'"));
        self::assertSame(['cafe','home'],array_column($this->read->lines('group1'),'ref'));
        $this->batch(['field'=>'folder','merge'=>'digital','value'=>'family']);
        self::assertSame('family',$this->db->fetchOne("SELECT parent FROM objects WHERE id='stellar'"));
        $this->batch(['field'=>'source','merge'=>'wage','value'=>'gift']);
        self::assertSame('gift',$this->read->lines('d2')[0]['ref']);
        $this->batch(['field'=>'account','merge'=>'reserve','value'=>'bank']);
        self::assertSame('bank',$this->read->lines('o3')[0]['account']);
    }

    public function testBulkConflictsAndSides(): void
    {
        $q=['filter'=>['from'=>'1900-01-01','to'=>'2100-12-31','text'=>'Пополнение наличных']];
        $this->blockedBatch(['field'=>'account','merge'=>'cash','value'=>'bank'],'разных счёта');
        $this->blockedBatch(['field'=>'asset','merge'=>'usd','value'=>'eur'],'разные инструменты');
        $this->blockedBatch(['field'=>'assetIn','value'=>'eur','filter'=>['text'=>'Обмен']+$q['filter']],'разных валют');
        $this->blockedBatch(['field'=>'asset','merge'=>'eur','value'=>'usd'],'основную');
        $this->blockedBatch(['field'=>'account','merge'=>'cash','value'=>'secret'],'не найден');
        $this->blockedBatch(['field'=>'asset','value'=>'usd','filter'=>['account'=>'bank']+$q['filter']],'одна сторона');
        $this->batch(['field'=>'accountIn','value'=>'reserve']+$q);
        $this->batch(['field'=>'assetIn','value'=>'usd']+$q);
        self::assertSame(['bank','reserve'],array_column($this->read->lines('transfer1'),'account'));
        self::assertSame(['eur','usd'],array_column($this->read->lines('transfer1'),'asset'));
        $this->batch(['field'=>'comment','value'=>'Тест']+$q);
        self::assertSame("Пополнение наличных\nТест",$this->read->lines('transfer1')[0]['note']);
        $this->db->executeStatement("UPDATE objects SET through=(SELECT max(moment) FROM entries WHERE op='transfer1') WHERE id='reserve'");
        $this->blockedBatch(['field'=>'accountOut','value'=>'cash']+$q,'Период закрыт');
        $this->db->executeStatement("UPDATE assets SET scale=0 WHERE id='gel2'");
        $this->blockedBatch(['field'=>'asset','value'=>'gel2','filter'=>['text'=>'на неделю']+$q['filter']],'точности');
        $this->db->executeStatement("INSERT INTO manual_rates VALUES ('personal','gel','2020-01-01',1),('personal','gel2','2020-01-01',2)");
        $this->blockedBatch(['field'=>'asset','merge'=>'gel2','value'=>'gel'],'Разные ручные курсы');
    }

    public function testRemoveUnusedCatalogItems(): void
    {
        $before = $this->read->catalog();
        $ids = [];
        foreach (['folder','account','category','source','tag','asset'] as $kind) {
            $ids[$kind] = $this->write(['kind'=>$kind,'name'=>'Тест','code'=>'TEST','scale'=>2,
                'parent'=>$kind==='account'?$ids['folder']:null],'add')['op'];
        }
        $query = fn($kind)=>['kind'=>$kind,'id'=>$ids[$kind],'revision'=>$this->read->version()];
        $stale = $query('account');
        $this->write(['account'=>$ids['account'],'hidden'=>true,'revision'=>$this->read->version()],'settings');
        $this->reject($stale,409,'remove');
        $this->reject($query('folder'),422,'remove'); // Hidden children count too.
        foreach (['account','folder','category','source','tag','asset'] as $kind) {
            $request = 'b3ec22ce-c78b-490e-8d07-'.bin2hex(random_bytes(6));
            $q = $query($kind)+compact('request');
            $saved = $this->write($q,'remove');
            self::assertTrue($this->write($q,'remove')['replayed']);
            $event = $this->read->history(['op'=>$saved['op']])['changes'][0];
            self::assertSame('remove',$event['action']);
            self::assertSame($kind,$event['prior']->kind);
            self::assertNull($event['result']);
            $this->reject($query($kind),404,'remove');
        }
        self::assertSame($before,$this->read->catalog());
    }

    public function testProtectCatalogReferences(): void
    {
        $blocked = fn($kind,$id,$code=422)=>$this->reject(compact('kind','id')+
            ['revision'=>$this->read->version()],$code,'remove');
        $blocked('author','me');
        $blocked('account','secret',404); // Other book.
        $blocked('category','gift',404); // Wrong kind.
        $blocked('account','reserve'); // Opening balance only.
        $blocked('source','wage');
        $blocked('asset','eur');
        $this->write(['feeCategory'=>'fee','previous'=>null],'settings');
        $blocked('category','fee');
        $this->write(['account'=>'bank','allowed'=>['gel','fiat'],'preferred'=>'gel2','revision'=>$this->read->version()],'settings');
        $blocked('asset','gel');
        $blocked('asset','gel2');
        $this->write(['account'=>'bank','allowed'=>[],'preferred'=>null,'revision'=>$this->read->version()],'settings');
        $this->db->executeStatement("INSERT INTO rate_rules VALUES ('personal','gel',current_date,'peg','gel2',1)");
        $blocked('asset','gel');
        $blocked('asset','gel2');
        $this->db->executeStatement("INSERT INTO manual_rates VALUES ('personal','amd',current_date,1)");
        $blocked('asset','amd');
        $id=$this->write(['kind'=>'account','name'=>'Пустой'],'add')['op'];
        $asset=$this->write(['kind'=>'asset','name'=>'Тест','code'=>'TEST','scale'=>2],'add')['op'];
        $q=['kind'=>'tag','id'=>'t2','revision'=>$this->read->version()];
        $op=$this->write(['lines'=>[['tags'=>['t2']]+$this->line($id,'-100',$asset,'expense','milk')]]);
        $this->reject($q,422,'remove'); // A new transaction after opening the editor.
        $this->write($op+['reason'=>'Тест'],'void');
        $blocked('tag','t2');
        $blocked('category','milk');
        $blocked('account',$id);
        $blocked('asset',$asset);
        self::assertSame(0,$this->db->executeStatement("DELETE FROM objects WHERE id='me'"));
        self::assertSame(0,$this->db->executeStatement("DELETE FROM assets WHERE main"));
    }

    public function testIconLibraryAndReferences(): void
    {
        $this->reject(['pixels'=>'bad'],422,'icon');
        $this->reject(['pixels'=>str_repeat('!',21848)],422,'icon');
        $pixels=base64_encode(str_repeat("\x12\x56\x78\xff",64*64));
        $id=$this->write(compact('pixels'),'icon')['op'];
        self::assertSame($id,$this->reject(compact('pixels'),409,'icon')->fields['existing']);
        $png=base64_decode($this->read->catalog()['icons'][$id]);
        self::assertSame([64,64],array_slice(getimagesizefromstring($png),0,2));
        $token=fn()=>$this->db->fetchOne('SELECT public_id FROM icons WHERE id=?',[$id]);
        $rotate=['rotate'=>$id,'previous'=>$token()];
        $this->db->fetchOne("SELECT set_config('drengi.member','u2',true)");
        $this->reject($rotate,403,'icon');
        $this->db->fetchOne("SELECT set_config('drengi.member','me',true)");
        $this->write($rotate,'icon');
        $this->reject($rotate,409,'icon');
        $new=$token();
        self::assertNotSame($rotate['previous'],$new);
        self::assertStringNotContainsString($new,json_encode($this->read->history([])));
        self::assertSame(base64_encode($png),$this->db->fetchOne('SELECT public.icon_png(?)',[$new]));
        $a=$this->write(['kind'=>'account','name'=>'Иконка','icon'=>$id],'add')['op'];
        $change=fn($account,$icon)=>$this->write(compact('account','icon')+['revision'=>$this->read->version()],'settings');
        $change('cash',$id);
        $this->reject(['remove'=>$id],409,'icon');
        $change($a,null);
        $this->reject(['remove'=>$id],409,'icon');
        $change('cash',null);
        self::assertSame('{fiat}',$this->db->fetchOne("SELECT allowed FROM objects WHERE id='cash'"));
        $this->write(['remove'=>$id],'icon');
        self::assertArrayNotHasKey($id,$this->read->catalog()['icons']);
        self::assertNull($this->db->fetchOne('SELECT public.icon_png(?)',[$new]));
        $this->reject(['kind'=>'account','name'=>'Дубль','icon'=>$id],422,'add');
        self::assertStringNotContainsString($pixels,json_encode($this->read->history([])));
    }

    public function testApiIconsFitInsideTransparentSquare(): void
    {
        $source = imagecreatetruecolor(4,2);
        $id = null;
        foreach (['png','jpeg','webp'] as $type) {
            ob_start();
            ('image'.$type)($source);
            $url = "data:image/$type;base64,".base64_encode(ob_get_clean());
            [$id] = Icons::edit($this->db,['id'=>$id,'fields'=>compact('url')],true);
            $image = imagecreatefromstring(base64_decode($this->read->catalog()['icons'][$id]));
            self::assertSame([64,64],[imagesx($image),imagesy($image)]);
            self::assertSame(127,imagecolorat($image,32,15)>>24);
            self::assertSame(0,imagecolorat($image,32,16)>>24);
            self::assertSame(0,imagecolorat($image,32,47)>>24);
            self::assertSame(127,imagecolorat($image,32,48)>>24);
        }
    }

    public function testSettingsAndCatalog(): void
    {
        $a=$this->write(['kind'=>'account','parent'=>'family','name'=>'Второй счёт'],'add');
        $this->reject(['kind'=>'account','parent'=>'family','name'=>'Второй счёт'],422,'add');
        $currency=['name'=>'Грош','kind'=>'asset','scale'=>7,'code'=>'GR','crypto'=>true];
        $this->reject(['scale'=>19]+$currency,422,'add');
        $u=$this->write($currency,'add');
        $opts=['revision'=>$this->read->version(),'account'=>$a['op'],'preferred'=>$u['op'],'allowed'=>['crypto']];
        $this->reject(['allowed'=>['fiat']]+$opts,422,'settings');
        $this->write($opts,'settings');
        $this->reject(['revision'=>$this->read->version(),'previous'=>['preferred'=>null,'through'=>null,'allowed'=>[]]]+$opts,409,'settings');
        $this->write(['lines'=>[$this->line($a['op'],'-1234567',$u['op'])]]);
        $this->reject(['lines'=>[$this->line($a['op'])]],409);
        self::assertSame('1234567',$this->read->statement(['account'=>$a['op'],'from'=>'2020-02-29','to'=>'2020-02-29'])['totals'][0]['outgoing']);
    }
}

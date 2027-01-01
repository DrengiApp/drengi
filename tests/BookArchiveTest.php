<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{ApiKeys, ApiV1, BookArchive, BookData, Budgets, BulkEdit, CatalogTree, Database, Editor, Problem, Reports, SnapshotFixture};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

require_once __DIR__.'/SnapshotFixture.php';

final class BookArchiveTest extends TestCase
{
    private Connection $db;
    private BookArchive $archive;
    private string $path;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true),set_config('drengi.member','me',true)");
        $this->path = tempnam(sys_get_temp_dir(),'fixture-');
        $this->archive = new BookArchive($this->db);
    }

    protected function tearDown(): void
    {
        if (isset($this->path)) unlink($this->path);
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function load(?string $confirm=null, bool $undo=false, bool $convert=false, ?string $sourceZone=null,
                          string $tagMode='link'): array|string
    {
        $p = $undo?['undo'=>'1']:[];
        $p['tagMode']=$tagMode;
        if ($sourceZone!==null) $p['sourceZone']=$sourceZone;
        if ($confirm!==null) $p['confirm']=$confirm;
        $file = $undo?null:new UploadedFile($this->path,'books.zip',test:true);
        $out = $this->archive->import($file,$p,'synthetic',$convert);
        // Normally ON COMMIT DROP does this at the end of each HTTP request.
        $this->db->executeStatement('DROP TABLE pg_temp.archive_users');
        foreach (BookData::COLUMNS as $table=>$fields) $this->db->executeStatement("DROP TABLE pg_temp.$table");
        return $out;
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (BookData::COLUMNS as $table=>$cols) {
            $order = match ($table) {
                'history'=>'version', 'manual_rates','rate_rules'=>'asset,day', 'book_sources'=>'section,key',
                'debt_marks'=>'account,created,through,amounts','operation_links'=>'op,target_op','operation_urls'=>'op',default=>'id',
            };
            $where = $table==='receipt_files' ? ' WHERE NOT previous' : '';
            $result[$table] = $this->db->fetchAllAssociative("SELECT $cols FROM $table$where ORDER BY $order");
        }
        $result['users'] = $this->db->fetchAllAssociative('SELECT * FROM archive_users ORDER BY id');
        $result['book'] = $this->db->fetchAssociative('SELECT name,default_timezone,fee_category,exception_tags,imported_through,controls,movements FROM books');
        return $result;
    }

    public function testOnlyOurDebtMarksTravelWithTheAccount(): void
    {
        $db=$this->db;
        $values=json_encode([['key'=>'eur','scale'=>2,'name'=>'€','code'=>'EUR','minor'=>'4550']],JSON_THROW_ON_ERROR);
        $db->executeStatement("INSERT INTO debt_marks(account,through,amounts) VALUES ('friend','2025-03-16 13:00:00Z',?)",[$values]);
        $old=$db->fetchOne('SELECT request FROM debt_marks');
        $link=(new Drengi\DebtLinks($db,'https://drengi.example.com'))->change(['account'=>'friend','action'=>'invite','scope'=>'notes']);
        $partial=$this->contents($this->archive->export(true));
        self::assertArrayNotHasKey('debt_marks.jsonl',$partial);
        $files=$this->contents($this->archive->export());
        self::assertSame('drengi-book/5',json_decode($files['manifest.json'],true)['format']);
        self::assertSame('4550',json_decode($files['debt_marks.jsonl'],true)['amounts'][0]['minor']);
        self::assertArrayNotHasKey('link_id',json_decode($files['debt_marks.jsonl'],true));
        self::assertArrayNotHasKey('debt_links.jsonl',$files);
        self::assertStringNotContainsString($old,$files['debt_marks.jsonl']);
        self::assertStringNotContainsString($link['id'],implode('',$files));
        $review=$this->load();
        self::assertStringContainsString('взаиморасчёты',implode(' ',$review['replacementWarnings']));
        self::assertTrue($this->load($review['confirm'])['applied']);
        self::assertFalse($db->fetchOne('SELECT 1 FROM debt_links'));
        self::assertNotSame($old,$db->fetchOne('SELECT request FROM debt_marks'));
        self::assertSame('4550',$db->fetchOne("SELECT amounts->0->>'minor' FROM debt_marks WHERE account='friend'"));
    }

    public function testLocalLinksSurviveRestoreButOldUrlsDoNot(): void
    {
        $editor=new Editor($this->db,'UTC');
        $read=new Reports($this->db,'UTC');
        $add=fn($note)=>$editor->run('save',['request'=>$this->db->fetchOne('SELECT gen_random_uuid()'),
            'lines'=>[['when'=>'2024-12-20 11:00:00','account'=>'cash','ref'=>'food','kind'=>'expense',
                'asset'=>'rub','minor'=>'-20','note'=>$note]]])['op'];
        $first=$add('');
        $url=$read->operation($first)['links']['web'];
        $second=$add($url.' https://example.org/tx/1');
        $files=$this->contents($this->archive->export());
        self::assertSame(['op'=>$second,'target_op'=>$first],json_decode($files['operation_links.jsonl'],true));
        self::assertSame('drengi-book/7',json_decode($files['manifest.json'],true)['format']);
        $this->load($this->load()['confirm']);
        self::assertSame('https://example.org/tx/1',$read->operation($second)['externalLinks'][0]['url']);
        $link=$read->operation($second)['related'][0];
        self::assertSame($first,$link['transactionId']);
        self::assertNotSame($url,$link['links']['web']);
    }

    public function testArchivePreservesMentionIdsAndManualTagsAfterRenaming(): void
    {
        $editor=new Editor($this->db,'UTC');
        $run=fn($action,$p)=>$editor->run($action,$p+['request'=>$this->db->fetchOne('SELECT gen_random_uuid()')]);
        $op=$run('save',['lines'=>[['when'=>'2024-12-20 11:00:00','account'=>'cash','ref'=>'food','kind'=>'expense',
            'asset'=>'rub','minor'=>'-20','tags'=>['t2'],'note'=>'Билет [Поездка]']]])['op'];
        $read=new Reports($this->db,'UTC');
        $run('settings',['object'=>'t1','name'=>'Отдых','revision'=>$read->version()]);
        file_put_contents($this->path,$this->archive->export());
        $this->load($this->load()['confirm']);
        $run('settings',['object'=>'t1','name'=>'Каникулы','revision'=>$read->version()]);
        $line=$read->lines($op)[0];
        self::assertSame('Билет [Каникулы]',$line['note']);
        self::assertSame(['t2'],$line['mentions']['manual']);
        self::assertSame(['Билет ','t1',''],$line['mentions']['parts']);
        self::assertSame('Поездка',$read->history(compact('op'))['changes'][0]['result'][0]->tagNames->t1);
    }

    public function testOnlyUndoCanRestoreDuplicateTagNamesFromBeforeMentions(): void
    {
        file_put_contents($this->path,$this->archive->export());
        $this->db->executeStatement("UPDATE objects SET name='Поездка' WHERE id='t2'");
        $before=$this->snapshot();
        $this->load($this->load()['confirm']);
        self::assertSame('Зимняя поездка',$this->db->fetchOne("SELECT name FROM objects WHERE id='t2'"));
        $this->load($this->load(undo:true)['confirm'],true);
        self::assertSame($before,$this->snapshot());

        file_put_contents($this->path,$this->archive->export());
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('несколько тегов с именем');
        $this->load();
    }

    public function testNewMentionRequiresCatalogCreateRight(): void
    {
        $keys=new ApiKeys($this->db);
        $key=$keys->issue(['owner'=>'me','name'=>'Integration','scope'=>'catalog','writes'=>['create'],'catalogWrites'=>[]],
            ['member'=>'me','admin'=>true]);
        $api=new ApiV1($this->db,'https://drengi.example.com',$keys->authenticate('Bearer '.$key['token']));
        $send=fn($note)=>$api->write('transactions',null,Request::create('/','POST',server:['CONTENT_TYPE'=>'application/json',
            'HTTP_IDEMPOTENCY_KEY'=>$this->db->fetchOne('SELECT gen_random_uuid()')],content:json_encode(['lines'=>[
                ['accountId'=>'cash','assetId'=>'eur','categoryId'=>'food','type'=>'expense','amount'=>'-1.00',
                    'occurredAt'=>'2025-12-15T13:00:00Z','note'=>$note]]])));
        $send('[Поездка]');
        try {
            $send('[Другой тег]');
            self::fail('Создан тег без права на изменение справочника');
        } catch (Problem $e) {
            self::assertSame(403,$e->getCode());
        }
        self::assertFalse($this->db->fetchOne("SELECT id FROM objects WHERE name='Другой тег'"));
    }

    public function testKeysStayOutOfArchivesAndCannotSurviveUndo(): void
    {
        $db = $this->db;
        $budgets = new Budgets($db);
        $name = $db->fetchOne('SELECT name FROM books');
        $budgets->rename(['name'=>$name,'previous'=>$name,'bookId'=>'family-first','previousId'=>'personal']);
        $budgets->rename(['name'=>$name,'previous'=>$name,'bookId'=>'family-next','previousId'=>'family-first']);
        $keys = new ApiKeys($db);
        self::assertFalse($db->fetchOne("SELECT has_column_privilege(current_user,'api_keys','digest','SELECT')"));
        $issue = static fn()=>$keys->issue(['owner'=>'me','name'=>'Integration','scope'=>'catalog',
            'writes'=>['create'],'catalogWrites'=>['create']],['member'=>'me','admin'=>true]);
        $first = $issue();
        $identity = $keys->authenticate('Bearer '.$first['token']);
        self::assertSame('me',$identity['member']);
        $uuid = '9325ab38-56ca-4faa-b20a-84c404eaac6f';
        $request = Request::create('/','POST',server:['CONTENT_TYPE'=>'application/json','HTTP_IDEMPOTENCY_KEY'=>$uuid],
            content:json_encode(['lines'=>[['accountId'=>'cash','assetId'=>'eur','categoryId'=>'food',
                'type'=>'expense','amount'=>'-1.00','occurredAt'=>'2025-12-15T13:00:00Z']]]));
        $api = new ApiV1($db,'https://drengi.example.com',$identity);
        $api->write('transactions',null,$request);
        self::assertSame($first['id'],$db->fetchOne('SELECT api_key_id FROM history WHERE request=?',[$uuid]));
        $catalogId = 'd1907746-422a-4bec-8137-cc4ac2c9ddf9';
        $account = $api->write('accounts',null,Request::create('/','POST',
            server:['CONTENT_TYPE'=>'application/json','HTTP_IDEMPOTENCY_KEY'=>$catalogId],
            content:json_encode(['name'=>'Копилка','allowed'=>['eur'],'preferredAssetId'=>'eur'])));
        self::assertSame($first['id'],$db->fetchOne('SELECT api_key_id FROM history WHERE request=?',[$catalogId]));
        $receiptRequest = $db->fetchOne('SELECT gen_random_uuid()');
        $receipt = $api->mcpWrite('receipts',null,$receiptRequest,['source'=>'Кафе 1 EUR']);
        file_put_contents($this->path,$this->archive->export());
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->path));
        for ($i=0;$i<$zip->numFiles;$i++) {
            self::assertFalse(str_contains($zip->getNameIndex($i),'api_keys'));
            $file = $zip->getFromIndex($i);
            foreach ([$first['token'],hash('sha256',$first['token']),$first['id'],'Integration',$uuid,$catalogId,$receiptRequest,'family-first','family-next'] as $private) {
                self::assertFalse(str_contains($file,$private));
            }
        }
        $zip->close();
        $this->load($this->load()['confirm']);
        self::assertSame('personal',$db->fetchOne("SELECT resolve_book('family-first')"));
        self::assertSame([],$keys->listing('me',$identity)['keys']);
        self::assertSame('eur',$db->fetchOne('SELECT preferred FROM objects WHERE id=?',[$account['resourceId']]));
        self::assertSame('Кафе 1 EUR',$db->fetchOne('SELECT source FROM receipts WHERE id=? AND due IS NULL',[$receipt['receiptId']]));
        self::assertSame(1,$db->fetchOne("SELECT count(*) FROM history WHERE action='receipt' AND receipt_id IS NULL"));
        $issue();
        $this->load($this->load(undo:true)['confirm'],true);
        self::assertSame(['personal','family-first','family-next'],$db->fetchFirstColumn('SELECT address FROM book_addresses ORDER BY slot'));
        self::assertSame([],$keys->listing('me',$identity)['keys']);
    }

    public function testDeleteImportedBudgetAlsoRemovesUndoCopyAndOnlyItsServiceAccounts(): void
    {
        $db = $this->db;
        $accounts = new Drengi\Accounts($db,'');
        $books = new Budgets($db);
        $owner = $db->fetchOne('SELECT id FROM app_users WHERE launcher');
        $accounts->start($owner);
        self::assertFalse($db->fetchOne("SELECT has_table_privilege(current_user,'books','DELETE')"));
        self::assertFalse($db->fetchOne('SELECT delete_book()')); // More than 20 rows, no recent verification.
        SnapshotFixture::create($this->path);
        $this->load($this->load()['confirm']);
        self::assertTrue($db->fetchOne('SELECT EXISTS(SELECT FROM book_copies)'));
        self::assertTrue($db->fetchOne('SELECT EXISTS(SELECT FROM book_sources)'));
        $db->executeStatement("UPDATE books SET fee_category=(SELECT id FROM objects WHERE kind='category' LIMIT 1)");
        $service = $books->createServiceAccount(['name'=>'Помощник']);
        $viewer = $books->viewer([]);
        (new ApiKeys($db))->issue(['name'=>'Загрузка','owner'=>$service['id']],$viewer);
        $books->invite([]);
        $accounts->start($db->fetchOne("SELECT id FROM app_users WHERE login='fixture'"));
        self::assertFalse($db->fetchOne('SELECT delete_book()')); // Stale 'me' does not confer administrator access.
        $accounts->start($owner);
        $p = ['identity'=>$owner,'access'=>$viewer['access_id']];
        $review = $books->deleteBook($p,$accounts,'test');
        self::assertFalse($review['sensitive']);
        self::assertSame($db->fetchOne("SELECT count(*) FROM entries WHERE kind<>'opening'"),$review['entries']);
        self::assertTrue($books->deleteBook($p+['confirm'=>$review['confirm']],$accounts,'test')['deleted']);
        $db->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
        foreach (['books','book_members','book_addresses','book_copies',...array_keys(BookData::COLUMNS)] as $table) {
            self::assertSame(0,$db->fetchOne("SELECT count(*) FROM $table WHERE book='personal'"),$table);
        }
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM app_users WHERE service'));
        self::assertSame(2,$db->fetchOne('SELECT count(*) FROM app_users'));
        self::assertSame([],$accounts->overview()['books']);
        $db->fetchOne("SELECT set_config('drengi.book','other',true)");
        self::assertSame('Чужая книга',$db->fetchOne("SELECT name FROM objects WHERE id='secret'"));
    }

    public function testTransferIsPrivateAndInvalidatedByBudgetReplacement(): void
    {
        $exports = new Drengi\BookExports($this->db);
        $job = $exports->request(null);
        self::assertTrue($job['pending']);
        self::assertSame($job,$exports->request($job['id']));
        $this->db->fetchOne("SELECT set_config('drengi.member','u2',true)");
        self::assertNull($exports->status());
        $this->db->fetchOne("SELECT set_config('drengi.member','me',true)");
        file_put_contents($this->path,$this->archive->export());
        $this->load($this->load()['confirm']);
        self::assertNull($exports->status());
        self::assertNotSame($job['id'],$exports->request(null)['id']);
    }

    public function testReceiptOriginalsInFullAndSeparateArchivesAndRollback(): void
    {
        $inbox = new Drengi\Receipts($this->db,'UTC','me','Demo');
        $files = new Drengi\ReceiptFiles($this->db);
        $png = (new BaconQrCode\Writer(new BaconQrCode\Renderer\GDLibRenderer(240)))->writeString('Example');
        $pages = [$png,"%PDF-1.6\n%%EOF"];
        $add = fn()=>$inbox->add(['request'=>$this->db->fetchOne('SELECT gen_random_uuid()')],$pages);
        $receipt = $add()['receipt'];
        self::assertSame($receipt['id'],$add()['receipt']['id']);
        self::assertSame(['image/png','application/pdf'],array_column($receipt['files'],'mime'));
        $photo = $receipt['files'][0]['id'];
        $batch = $files->export(array_key_first($files->batches()))->getContent();
        $full = $this->archive->export();
        $meta = $this->archive->export(originals:false);
        file_put_contents($this->path,$meta);
        $preview = $this->load();
        self::assertStringContainsString('оригиналов',implode(' ',$preview['warnings']));
        $this->load($preview['confirm']);
        self::assertFalse($files->listing($receipt['id'])[0]['stored']);
        $this->load($this->load(null,true)['confirm'],true);
        self::assertSame($png,$files->content($photo));
        $this->load($this->load(null,true)['confirm'],true);
        self::assertFalse($files->listing($receipt['id'])[0]['stored']);
        file_put_contents($this->path,$batch);
        $zip = new UploadedFile($this->path,'receipts.zip',test:true);
        self::assertSame(2,$files->restore($zip)['added']);
        self::assertSame(0,$files->restore($zip)['added']);
        self::assertSame($png,$files->content($photo));
        file_put_contents($this->path,$full);
        $this->load($this->load()['confirm']);
        self::assertSame($png,$files->content($photo));
        $this->db->fetchOne("SELECT set_config('drengi.book','other',true)");
        $this->expectException(Problem::class);
        $files->content($photo);
    }

    public function testReleaseOnlyConfirmedArchiveOfCompletedReceiptsAndRestoreIt(): void
    {
        $inbox = new Drengi\Receipts($this->db,'UTC','me','Demo');
        $files = new Drengi\ReceiptFiles($this->db);
        $writer = new BaconQrCode\Writer(new BaconQrCode\Renderer\GDLibRenderer(240));
        $photos = [];
        foreach (['2026-02-01','2026-02-02','2026-02-02'] as $i=>$day) {
            $png = $writer->writeString('Photo '.$i);
            $row = $inbox->add(['request'=>$this->db->fetchOne('SELECT gen_random_uuid()')],[$png])['receipt'];
            $photos[] = $row['files'][0]['id'];
            if ($i===2) continue;
            $data = ['when'=>$day.' 12:00:00','total'=>'1','account'=>'bank','asset'=>'eur','currency'=>'EUR',
                'items'=>[['name'=>'Хлеб','ref'=>'food','amount'=>'1']]]+$row['data'];
            $inbox->change(['action'=>'confirm','id'=>$row['id'],'version'=>$row['revision'],'data'=>$data]);
        }
        $period = ['from'=>'2026-02-02','to'=>'2026-02-02'];
        $all = array_key_first($files->batches());
        $list = $files->batches(null,$period);
        $token = array_key_first($list);
        self::assertSame(1,$list[$token]['count']);
        self::assertSame('2026-02-02',$list[$token]['first']);
        file_put_contents($this->path,$files->export($token,$period)->getContent());
        $original = $files->content($photos[1]);
        foreach ([[$token,false],[$all,true]] as [$id,$confirm]) {
            try {
                $files->release($id,$period,$confirm);
                self::fail('A general export or a missing confirmation cannot clear originals');
            } catch (Problem $failure) {
                self::assertSame($original,$files->content($photos[1]));
            }
        }
        self::assertSame(1,$files->release($token,$period,true)['removed']);
        self::assertSame(1,$this->db->fetchOne('SELECT count(*) FROM receipt_files WHERE payload IS NULL'));
        self::assertSame($writer->writeString('Photo 0'),$files->content($photos[0]));
        self::assertSame($writer->writeString('Photo 2'),$files->content($photos[2]));
        self::assertSame(1,$inbox->count());
        $zip = new UploadedFile($this->path,'receipts.zip',test:true);
        self::assertSame(1,$files->restore($zip)['added']);
        self::assertSame($original,$files->content($photos[1]));
        $this->expectException(Problem::class);
        $this->expectExceptionCode(409);
        $files->release($token,$period,true);
    }

    public function testImportFillsOnlyUnambiguousInstrumentsAndUndoPreservesEmptyLinks(): void
    {
        $db=$this->db;
        $db->executeStatement(<<<'SQL'
            INSERT INTO assets(book,id,name,code,scale,crypto,hidden,position,auto_rate) VALUES
                ('personal','monero','Монеро','XMR',12,true,false,10,true),
                ('personal','wrong','Баллы','XMR',4,false,false,11,true),
                ('personal','private','Своя','ABC',5,true,false,12,true),
                ('personal','unknown','Без сети','USDT',6,true,false,13,true),
                ('personal','uah','Гривны','UAH',3,false,false,14,false),
                ('personal','ton','Монеты','TON',9,true,false,15,true),
                ('personal','maltese','Лира','MTL',2,false,false,16,false),
                ('personal','stellar','Фонд','MTL',7,true,false,17,true);
            INSERT INTO assets(book,id,name,code,scale,crypto,hidden,position,auto_rate,instrument)
                SELECT 'personal','tron','Tether',code,scale,true,false,18,false,id FROM instruments
                WHERE code='USDT' AND id LIKE 'tron:%';
            INSERT INTO manual_rates VALUES ('personal','uah','2020-02-28',0.028);
            INSERT INTO rate_rules VALUES ('personal','uah','2020-03-01','peg','eur',0.03);
            SQL);
        (new Editor($db,'UTC'))->run('save',['request'=>$db->fetchOne('SELECT gen_random_uuid()'),'lines'=>[
            ['when'=>'2020-02-29 12:00:00','account'=>'coins','ref'=>'food','kind'=>'expense','asset'=>'monero','minor'=>'-1'],
        ]]);
        $original=$this->snapshot();
        $files=$this->contents($this->archive->export());
        self::assertSame('drengi-book/3',json_decode($files['manifest.json'],true)['format']);
        $expected=$original;
        $links=['monero'=>'native:monero','uah'=>'iso:UAH','ton'=>'native:ton','maltese'=>'iso:MTL',
            'stellar'=>$db->fetchOne("SELECT id FROM instruments WHERE code='MTL' AND kind='token'")];
        foreach ($expected['assets'] as &$asset) $asset['instrument']=$links[$asset['id']]??$asset['instrument'];
        unset($asset);
        $preview=$this->load();
        self::assertSame($original,$this->snapshot());
        $this->load($preview['confirm']);
        self::assertSame($expected,$this->snapshot());
        self::assertSame('crypto',Drengi\Rates::at($db,'2020-02-29')['monero']['source']);
        $this->load($this->load(undo:true)['confirm'],true);
        self::assertSame($original,$this->snapshot());
        for ($i=0;$i<2;$i++) {
            $this->load($this->load()['confirm']);
            self::assertSame($expected,$this->snapshot());
        }
    }

    public function testRoundTripAndUndo(): void
    {
        $db = $this->db;
        $db->executeStatement("INSERT INTO receipts(id,buyer,queued_by,source,data,due)
            VALUES(gen_random_uuid(),'me','me','Test',jsonb_build_object('items','[]'::jsonb,'zone','UTC'),now())");
        $db->executeStatement("INSERT INTO receipt_rules(id,shop,name,unit,ref,template)
            VALUES(repeat('a',64),'Demo','Kefir','l','food','Кефир, ___ л')");
        $db->executeStatement("UPDATE book_members SET timezone='device'");
        $db->executeStatement("UPDATE objects SET through='2020-01-01T12:03:04Z' WHERE id='cash'");
        $db->executeStatement("UPDATE books SET fee_category='fee',exception_tags=ARRAY['t2','t1'],default_timezone='Europe/Podgorica'");
        $db->executeStatement("INSERT INTO manual_rates VALUES ('personal','rub','2024-10-01',0.011123456789012345)");
        $db->executeStatement("INSERT INTO rate_rules VALUES ('personal','rub','2024-10-01','peg','eur',0.012345678901234567)");
        (new Editor($db,'Europe/Berlin'))->run('save',['request'=>'dca9e3eb-554e-4c97-8075-e52b6685a217','lines'=>[
            ['when'=>'2024-12-20 11:00:00','account'=>'cash','ref'=>'food','kind'=>'expense','asset'=>'rub',
             'minor'=>'-9007199254740993','tags'=>['t1'],'note'=>'Большая сумма'],
        ]]);
        $previous = $this->snapshot();
        self::assertSame('me',$previous['history'][0]['actor_id']);
        $generation = $db->fetchOne('SELECT generation FROM books');
        $native = $this->archive->export();
        $files = $this->contents($native);
        self::assertSame('drengi-book/4',json_decode($files['manifest.json'],true)['format']);
        self::assertStringNotContainsString('"due"',$files['receipts.jsonl']);
        self::assertStringNotContainsString('"queued_by"',$files['receipts.jsonl']);
        $id = $db->fetchOne('SELECT id FROM receipts');
        $data = (new Drengi\Receipts($db,'UTC','me','Demo'))->show($id)['receipt']['data'];
        self::assertSame('',$data['when']);
        self::assertSame('',$data['total']);
        SnapshotFixture::create($this->path);
        $review = $this->load();
        self::assertFalse($review['applied']);
        self::assertSame(2,$review['after']['operations']);
        self::assertSame(1,$review['after']['openings']);
        self::assertSame($previous,$this->snapshot());
        self::assertFalse($db->fetchOne('SELECT 1 FROM book_copies'));
        self::assertTrue($this->load($review['confirm'])['applied']);
        self::assertNotSame($generation,$db->fetchOne('SELECT generation FROM books'));
        self::assertFalse($db->fetchOne('SELECT 1 FROM receipts'));
        self::assertFalse($db->fetchOne('SELECT 1 FROM receipt_rules'));
        self::assertSame(4,$db->fetchOne('SELECT controls FROM books'));
        self::assertSame('{}',$db->fetchOne('SELECT exception_tags FROM books'));
        self::assertSame('srcu7',$db->fetchOne("SELECT author FROM entries WHERE op='p102'"));
        self::assertSame('{t8}',$db->fetchOne("SELECT tags FROM entries WHERE op='p102'"));
        self::assertSame(6875,(int)$db->fetchOne("SELECT sum(minor) FROM entries WHERE account='10'"));
        self::assertSame('me',$db->fetchOne("SELECT member FROM book_members"));
        self::assertSame('device',$db->fetchOne('SELECT timezone FROM book_members'));
        self::assertNull($db->fetchOne("SELECT timezone FROM archive_users WHERE id='me'"));
        self::assertSame('Europe/Podgorica',$db->fetchOne('SELECT default_timezone FROM books'));
        $db->executeStatement('UPDATE books SET default_timezone=NULL');
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM history'));
        $snapshot = $this->snapshot();
        $undo = $this->load(null,true);
        $this->load($undo['confirm'],true);
        self::assertSame($previous,$this->snapshot());
        $db->fetchOne("SELECT set_config('drengi.member','u2',true)");
        self::assertSame('u2',$db->fetchOne("SELECT member FROM book_members"));
        $db->fetchOne("SELECT set_config('drengi.member','me',true)");
        $redo = $this->load(null,true);
        $this->load($redo['confirm'],true);
        self::assertSame($snapshot,$this->snapshot());
        file_put_contents($this->path,$native);
        $this->load($this->load()['confirm']);
        self::assertFalse($db->fetchOne('SELECT 1 FROM receipts WHERE due IS NOT NULL'));
        self::assertSame($previous,$this->snapshot());
        $db->fetchOne("SELECT set_config('drengi.book','other',true),set_config('drengi.member','u2',true)");
        self::assertSame('Чужая книга',$db->fetchOne("SELECT name FROM objects WHERE id='secret'"));
        self::assertFalse($db->fetchOne("SELECT 1 FROM book_copies"));
        $db->fetchOne("SELECT set_config('drengi.book','personal',true)");
        self::assertSame('u2',$db->fetchOne('SELECT member FROM book_members'));
        self::assertFalse($db->fetchOne('SELECT 1 FROM archive_users'));
        self::assertFalse($db->fetchOne('SELECT 1 FROM book_copies'));
    }

    private function contents(string $bytes): array
    {
        file_put_contents($this->path,$bytes);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->path));
        $out = [];
        for ($i=0;$i<$zip->numFiles;++$i) $out[$zip->getNameIndex($i)] = $zip->getFromIndex($i);
        $zip->close();
        return $out;
    }

    public function testOlderAccountDescriptionsRequireMatchingIdsAndNeverOverrideEdits(): void
    {
        $db=$this->db;
        $db->executeStatement(<<<'SQL'
            INSERT INTO book_sources(book,section,key,fields) VALUES
                ('personal','objects','bank','{"id":"bank","description":"Старая карта"}'),
                ('personal','objects','family','{"id":"family","description":"Общие счета"}'),
                ('personal','objects','cash','{"id":"bank","description":"Чужой счёт"}'),
                ('personal','objects','food','{"id":"food","description":"Другая статья"}')
            SQL);
        $files=$this->contents($this->archive->export());
        $rows=str_replace(',"description":""','',$files['objects.jsonl']);
        self::assertStringNotContainsString('"description"',$rows);
        $meta=json_decode($files['manifest.json'],true);
        $meta['files']['objects']['sha256']=hash('sha256',$rows);
        $zip=new ZipArchive();
        self::assertTrue($zip->open($this->path));
        $zip->addFromString('objects.jsonl',$rows);
        $zip->addFromString('manifest.json',json_encode($meta));
        $zip->close();

        $this->load($this->load()['confirm']);
        $read=fn()=>$db->fetchAllKeyValue("SELECT id,description FROM objects WHERE description<>'' ORDER BY id");
        self::assertSame(['bank'=>'Старая карта','family'=>'Общие счета'],$read());
        $text="  Новая папка\n<вклад> [Текст]  ";
        $db->executeStatement("UPDATE objects SET description=CASE WHEN id='family' THEN ? ELSE '' END WHERE id IN ('bank','family')",[$text]);
        file_put_contents($this->path,$this->archive->export());
        $this->load($this->load()['confirm']);
        self::assertSame(['family'=>$text],$read());
        $partial=$this->contents($this->archive->export(operations:true));
        self::assertStringNotContainsString('"description"',$partial['objects.jsonl']);
        self::assertArrayNotHasKey('source.jsonl',$partial);
    }

    public function testIconDatesRoundTripAndOldArchivesKeepOnlyKnownProfileDates(): void
    {
        $db=$this->db;
        $add=fn($pixel)=>Drengi\Icons::edit($db,['pixels'=>base64_encode(str_repeat($pixel,4096))])[0];
        $profile=$add("\x01\x02\x03\xff");
        $unused=$add("\x04\x05\x06\xff");
        $db->executeStatement("UPDATE objects SET icon=? WHERE id IN ('me','u2')",[$profile]);
        $read=fn()=>$db->fetchAllKeyValue('SELECT id,created_at FROM icons ORDER BY id');
        $dates=$read();
        self::assertNotNull($dates[$profile]);
        self::assertNotNull($dates[$unused]);
        $token=$db->fetchOne('SELECT public_id FROM icons WHERE id=?',[$unused]);
        $files=$this->contents($this->archive->export());
        self::assertStringNotContainsString($token,$files['icons.jsonl']);
        $this->load($this->load()['confirm']);
        self::assertSame($dates,$read());
        self::assertNull($db->fetchOne('SELECT public.icon_png(?)',[$token]));
        self::assertTrue($db->fetchOne('SELECT public.icon_png(public_id)=png FROM icons WHERE id=?',[$unused]));

        $rows=preg_replace('/,"created_at":"[^"]+"/','',$files['icons.jsonl']);
        self::assertStringNotContainsString('created_at',$rows);
        $meta=json_decode($files['manifest.json'],true);
        $meta['files']['icons']['sha256']=hash('sha256',$rows);
        $zip=new ZipArchive();
        self::assertTrue($zip->open($this->path));
        $zip->addFromString('icons.jsonl',$rows);
        $zip->addFromString('manifest.json',json_encode($meta));
        $zip->close();
        $this->load($this->load()['confirm']);
        $dates[$unused]=null;
        self::assertSame($dates,$read());
    }

    public function testOldArchiveConvertsInclusiveDateInOriginalZoneOnly(): void
    {
        $this->db->executeStatement("UPDATE book_members SET timezone='Asia/Tokyo'");
        $files=$this->contents($this->archive->export());
        $meta=json_decode($files['manifest.json'],true);
        self::assertArrayNotHasKey('fee_account',$meta['settings']);
        $meta['format']='drengi-book/2';
        unset($meta['settings']['default_timezone']);
        $meta['settings']['timezone']='Europe/Helsinki';
        $zip=new ZipArchive();
        self::assertTrue($zip->open($this->path));
        foreach (['objects','users'] as $table) {
            $bytes='';
            foreach (explode("\n",trim($files[$table.'.jsonl'])) as $line) {
                $row=json_decode($line,true);
                if ($table==='users') $row['timezone']=$row['member']?'book':null;
                if ($row['id']==='bank') $row['through']='2024-03-31';
                $bytes.=json_encode($row)."\n";
            }
            $zip->addFromString($table.'.jsonl',$bytes);
            $meta['files'][$table]['sha256']=hash('sha256',$bytes);
        }
        $zip->addFromString('manifest.json',json_encode($meta));
        $zip->close();
        $this->db->executeStatement("UPDATE books SET exception_tags=ARRAY['t1'],default_timezone='Europe/London'");
        $this->load($this->load()['confirm']);
        self::assertSame('Europe/London',$this->db->fetchOne('SELECT default_timezone FROM books'));
        self::assertSame('{}',$this->db->fetchOne('SELECT exception_tags FROM books'));
        self::assertSame('Asia/Tokyo',$this->db->fetchOne('SELECT timezone FROM book_members'));
        $files=$this->contents($this->archive->export());
        self::assertStringContainsString('"through":"2024-03-31T20:59:59Z"',$files['objects.jsonl']);
        self::assertStringNotContainsString('"timezone"',$files['manifest.json'].$files['users.jsonl']);
    }

    public function testImportZoneOnlyAppliesToNaiveTimestamps(): void
    {
        SnapshotFixture::create($this->path);
        $this->archive=new BookArchive($this->db,'Europe/Helsinki');
        $preview=$this->load();
        try {
            $this->load($preview['confirm'],sourceZone:'UTC');
            self::fail('Изменился пояс после проверки файла.');
        } catch (Problem $e) {
            self::assertSame(409,$e->getCode());
        }
        $this->load($preview['confirm']);
        self::assertTrue($this->db->fetchOne("SELECT moment='2000-12-31 22:00:00Z' FROM entries WHERE kind='opening'"));
        self::assertTrue($this->db->fetchOne("SELECT moment=to_timestamp(1704193200) FROM entries WHERE op='p102'"));
        $preview=$this->load(sourceZone:'Europe/Berlin');
        $this->load($preview['confirm'],sourceZone:'Europe/Berlin');
        self::assertTrue($this->db->fetchOne("SELECT moment='2000-12-31 23:00:00Z' FROM entries WHERE kind='opening'"));
        self::assertTrue($this->db->fetchOne("SELECT moment=to_timestamp(1704193200) FROM entries WHERE op='p102'"));
    }

    public function testCorrectedDrebedengiClockSurvivesFullRestoreWithItsHistory(): void
    {
        SnapshotFixture::create($this->path);
        $this->load($this->load()['confirm']);
        $read=new Reports($this->db,'UTC');
        $filter=['from'=>'2024-01-02','to'=>'2024-01-02','recordedZone'=>'archive'];
        $before=$read->journal($filter)['ops'][0][0];
        self::assertSame('p102',$before['op']);
        $plan=['rules'=>[['filter'=>$filter,'mode'=>'keepInstant','targetZone'=>'Europe/Podgorica']]];
        $plan['previewToken']=(new Drengi\TimeEdit($this->db,'UTC','fixture'))->preview($plan)['previewToken'];
        (new Editor($this->db,'UTC',session:'fixture'))->run('timeChange',[
            'plan'=>$plan,'request'=>$this->db->fetchOne('SELECT gen_random_uuid()'),
        ]);
        file_put_contents($this->path,$this->archive->export());
        $this->load($this->load()['confirm']);
        self::assertSame(0,$read->journal($filter)['total']);
        $after=$read->operation('p102');
        self::assertSame('Europe/Podgorica',$after['lines'][0]['zone']);
        foreach (['wall','moment','original'] as $key) self::assertSame($before[$key],$after['lines'][0][$key]);
        self::assertSame('archive',$after['changes'][0]['prior'][0]->zone);
        self::assertSame(0,$read->history(['timeOnly'=>true])['changeCount']);
    }

    public function testInitialImportNeedsTheCreatorsUnchangedBook(): void
    {
        $db = $this->db;
        $account = new Drengi\Accounts($db,'');
        $account->start($db->fetchOne('SELECT id FROM app_users WHERE launcher'));
        $books = new Budgets($db);
        SnapshotFixture::create($this->path);
        self::assertFalse($this->load()['starter']);
        $book = $books->create(['name'=>'Дом','profile'=>'Автор'])['book'];
        $db->fetchOne("SELECT set_config('drengi.book',?,true)",[$book]);
        $preview = $this->load();
        self::assertTrue($preview['starter']);
        $books->preferences(['values'=>['zeros'=>false]]);
        self::assertTrue($this->load()['starter']);
        $editor = new Editor($db,'UTC');
        foreach ([
            fn()=>$books->rename(['name'=>'Семья','previous'=>'Дом']),
            fn()=>$editor->run('add',['request'=>$db->fetchOne('SELECT gen_random_uuid()'),'kind'=>'category','name'=>'Рыбалка']),
            fn()=>$editor->run('saveOpenings',['request'=>$db->fetchOne('SELECT gen_random_uuid()'),'account'=>'cash',
                'revision'=>0,'rows'=>[['asset'=>'eur','scale'=>2,'minor'=>'100']]]),
        ] as $change) {
            $db->beginTransaction();
            $change();
            $changed = $this->load();
            self::assertSame(0,$changed['before']['operations']);
            self::assertFalse($changed['starter']);
            self::assertNotSame($preview['confirm'],$changed['confirm']);
            $db->rollBack();
        }
        self::assertTrue($this->load($preview['confirm'])['applied']);
        self::assertFalse($this->load(undo:true)['starter']);
        self::assertFalse($this->load()['starter']);
    }

    public function testConversionAndTwoFullRestores(): void
    {
        // Compare in a clean book. A real second participant is intentionally retained across imports.
        $account = new Drengi\Accounts($this->db,'');
        $account->start($this->db->fetchOne('SELECT id FROM app_users WHERE launcher'));
        $created = (new Drengi\Budgets($this->db))->create([
            'name'=>'Проверка','profile'=>'Вы · Дреньги',
        ]);
        $this->db->fetchOne("SELECT set_config('drengi.book',?,true),set_config('drengi.member','me',true)",[$created['book']]);
        $previous = $this->snapshot();
        SnapshotFixture::create($this->path);
        $preview = $this->load();
        self::assertTrue($preview['canConvert']);
        $files = $this->contents($this->load(convert:true));
        self::assertSame($previous,$this->snapshot());
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM book_copies'));
        $meta = json_decode($files['manifest.json'],true,flags:JSON_THROW_ON_ERROR);
        self::assertSame('drengi-book/3',$meta['format']);
        self::assertNull($meta['settings']['default_timezone']);
        self::assertArrayNotHasKey('timezone',$meta['settings']);
        self::assertStringNotContainsString('"timezone"',$files['users.jsonl']);
        self::assertArrayNotHasKey('origin',$meta);
        self::assertSame(12,$meta['files']['source']['rows']);
        self::assertStringNotContainsString('permissionsView',$files['source.jsonl']);
        self::assertStringNotContainsString('Другой участник',$files['users.jsonl']);
        self::assertStringNotContainsString('author@example.test',$files['users.jsonl']);
        self::assertStringStartsWith("\x89PNG",$files['icons/41.png']);
        self::assertStringStartsWith("\x89PNG",$files['icons/42.png']);
        for ($i=0;$i<2;++$i) {
            $native = $this->load();
            self::assertFalse($native['canConvert']);
            self::assertSame($preview['after'],$native['after']);
            self::assertSame(3,$native['after']['users']);
            self::assertSame(2,$native['after']['icons']);
            self::assertSame(1,$native['after']['linkedIcons']);
            self::assertSame(2,$native['after']['history']);
            self::assertTrue($this->load($native['confirm'])['applied']);
            self::assertSame(['me'],$this->db->fetchFirstColumn('SELECT id FROM archive_users WHERE member'));
            self::assertSame('Из импорта 1',$this->db->fetchOne("SELECT name FROM entries JOIN objects ON author=objects.id WHERE op='p102'"));
            self::assertSame('Из импорта 2',$this->db->fetchOne("SELECT name FROM objects WHERE id='srcm1'"));
            self::assertSame('Виртуальная карта',$this->db->fetchOne("SELECT description FROM objects WHERE id='10'"));
            self::assertSame(0,$this->db->fetchOne('SELECT count(created_at) FROM icons'));
            $saved = $this->contents($this->archive->export());
            $manifest = json_decode($saved['manifest.json'],true,flags:JSON_THROW_ON_ERROR);
            self::assertSame($this->db->fetchOne('SELECT archive_id FROM books'),$manifest['origin']);
            unset($manifest['origin']);
            self::assertSame($meta,$manifest);
            self::assertSame($files,array_replace($saved,['manifest.json'=>$files['manifest.json']]));
        }
        $zip = new ZipArchive();
        $zip->open($this->path);
        $zip->addFromString('icons/42.png',$files['icons/41.png']);
        $zip->close();
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('контрольная сумма PNG');
        $this->load();
    }

    public function testOlderArchiveKeepsForeignAuthorsSeparateInHistory(): void
    {
        $db = $this->db;
        (new Editor($db,'Europe/Berlin'))->run('save',['request'=>'a138ec37-5e62-463a-b3ec-396369bb0565','lines'=>[
            ['when'=>'2024-12-20 11:00:00','account'=>'cash','ref'=>'food','kind'=>'expense','asset'=>'rub',
             'minor'=>'-150','tags'=>[],'note'=>'me'],
        ]]);
        $files = $this->contents($this->archive->export());
        $manifest = json_decode($files['manifest.json'],true,flags:JSON_THROW_ON_ERROR);
        unset($manifest['origin']);
        $rows = str_replace(',"assigned_to":null','',$files['objects.jsonl']);
        self::assertStringNotContainsString('assigned_to',$rows);
        $manifest['files']['objects']['sha256'] = hash('sha256',$rows);
        $zip = new ZipArchive();
        $zip->open($this->path);
        $zip->addFromString('objects.jsonl',$rows);
        $zip->addFromString('manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR));
        $zip->close();
        $preview = $this->load();
        self::assertTrue(array_column($preview['authors'],null,'id')['me']['canReplace']);
        $this->load($preview['confirm']);
        $ghost = $db->fetchOne("SELECT author FROM entries WHERE note='me'");
        self::assertNotSame('me',$ghost);
        self::assertSame([$ghost,$ghost,'me'],$db->fetchNumeric("SELECT actor_id,result->0->>'author',result->0->>'note'
            FROM history WHERE action='create'"));
        self::assertSame(0,$db->fetchOne("SELECT count(*) FROM entries WHERE author='me'"));
    }

    public function testConversionRejectsAnActualConfirmation(): void
    {
        SnapshotFixture::create($this->path);
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('При конвертации нельзя менять бюджет.');
        $this->load($this->load()['confirm'],convert:true);
    }

    public function testTimezonePreferenceChangeInvalidatesPreview(): void
    {
        SnapshotFixture::create($this->path);
        $confirm = $this->load()['confirm'];
        $this->db->executeStatement("UPDATE book_members SET timezone='Europe/Helsinki'");
        $this->expectException(Problem::class);
        $this->expectExceptionCode(409);
        $this->load($confirm);
    }

    public function testNativeBudgetAfterRemovingLastUnusedAccount(): void
    {
        $db = $this->db;
        $db->executeStatement('DELETE FROM entries');
        $editor = new Editor($db,'Europe/Berlin');
        $revision = 0;
        foreach ($db->fetchFirstColumn("SELECT id FROM objects WHERE kind='account'") as $id) {
            $request = $db->fetchOne('SELECT gen_random_uuid()::text');
            $revision = $editor->run('remove',compact('request','id','revision')+['kind'=>'account'])['version'];
        }
        $before = $this->snapshot();
        file_put_contents($this->path,$this->archive->export());
        $review = $this->load();
        self::assertSame(0,$review['after']['accounts']);
        $this->load($review['confirm']);
        self::assertSame($before,$this->snapshot());
    }

    public function testDefaultArticleMigrationSkipsOccupiedNames(): void
    {
        $db=$this->db;
        $db->executeStatement('CREATE TEMP TABLE objects ON COMMIT DROP AS
            SELECT book,id,kind,name,parent,hidden,debt,excluded FROM public.objects WITH NO DATA');
        $db->executeStatement("INSERT INTO objects(book,id,kind,name) VALUES
            ('personal','a','category','Без категории'),('personal','b','category','Без категории (по умолчанию)'),
            ('personal','c','category','БЕЗ КАТЕГОРИИ (2)'),('personal','d','source','Без источника')");
        $migration=new Drengi\Migrations\Version202612240011($db,new Psr\Log\NullLogger());
        $migration->up(new Doctrine\DBAL\Schema\Schema());
        foreach ($migration->getSql() as $query) $db->executeStatement($query->getStatement());
        self::assertSame(['Без категории (3)','Без источника (по умолчанию)'],
            $db->fetchFirstColumn('SELECT name FROM objects WHERE is_default ORDER BY kind'));
    }

    public function testDefaultArticlesInBackupAndAfterNativeRestore(): void
    {
        $zip=new ZipArchive();
        $zip->open($this->path,ZipArchive::OVERWRITE);
        $zip->addFromString('backup.txt',<<<'CSV'
            [currency]
            1;Евро;1;EUR;t;f;t;f;1
            [objects]
            11;-1;4;Карта;;f;f;f;1;;f
            13;-1;3;Без категории;;f;f;f;3;;f
            14;-1;3;Еда;;f;f;f;2;;f
            15;14;3;Без категории;;f;f;f;1;;f
            16;-1;2;Без источника;;f;f;f;1;;f
            [records]
            -100;1;13;11;2024-01-01 11:00:00;;;
            -200;1;;11;2024-01-01 12:00:00;;;
            300;1;;11;2024-01-01 13:00:00;;;
            CSV);
        $zip->close();
        $this->load($this->load()['confirm']);
        $db=$this->db;
        $defaults=$db->fetchAllKeyValue('SELECT kind,id FROM objects WHERE is_default');
        self::assertSame('13',$defaults['category']);
        self::assertNotSame('16',$defaults['source']);
        self::assertSame(['13','13',$defaults['source']],$db->fetchFirstColumn('SELECT ref FROM entries ORDER BY moment'));
        $db->executeStatement("UPDATE objects SET name='Разобрать' WHERE is_default");
        file_put_contents($this->path,$this->archive->export());
        $this->load($this->load()['confirm']);
        self::assertEquals($defaults,$db->fetchAllKeyValue("SELECT kind,id FROM objects WHERE is_default AND name='Разобрать'"));
        self::assertSame('14',$db->fetchOne("SELECT parent FROM objects WHERE id='15'"));
    }

    public function testCommentPolicyIsBoundToPreviewAndAppliesToConversion(): void
    {
        SnapshotFixture::create($this->path);
        $review=$this->load();
        self::assertSame(['Обед'],$review['mentioned']);
        self::assertSame([],$review['newTags']);
        try {
            $this->load($review['confirm'],tagMode:'plain');
            self::fail('Смена режима не сбросила подтверждение');
        } catch (Problem $e) {
            self::assertSame(409,$e->getCode());
        }
        $full=$this->load(convert:true,tagMode:'wide');
        file_put_contents($this->path,$full);
        $this->load($this->load()['confirm']);
        self::assertSame(['Кофе ［Обед］','{t8}',null],$this->db->fetchNumeric("SELECT note,tags,mentions FROM entries WHERE op='p102'"));
    }

    public function testOrdinaryZipRepeatedImportPreservesMultiplicity(): void
    {
        $zip = new ZipArchive();
        $zip->open($this->path,ZipArchive::OVERWRITE);
        $zip->addFromString('backup.txt',<<<'CSV'
            [currency]
            1;Евро;1;EUR;t;f;t;f;1
            2;Монеро;1;XMR;t;f;f;f;10000000000
            [objects]
            11;-1;4;Карта;;f;f;f;1;;f
            12;-1;4;Наличные;;f;f;f;2;;f
            13;-1;3;Еда;;f;f;f;1;;f
            [records]
            400;1;-1;11;2001-01-01 00:00:00;;;
            -100;1;12;11;2024-01-01 11:00:00;;7;
            100;1;11;12;2024-01-01 11:00:00;;7;
            -25;1;13;11;2024-01-02 12:00:00;Чай [День];7;
            -25;1;13;11;2024-01-02 12:00:00;Чай [День];7;
            CSV);
        $zip->close();
        self::assertSame(['День'],$this->load()['newTags']);
        self::assertSame([],$this->load(tagMode:'plain')['newTags']);
        $converted = $this->load(convert:true);
        for ($i=0;$i<2;$i++) {
            if ($i===1) file_put_contents($this->path,$converted);
            $preview = $this->load();
            self::assertSame($i===0,$preview['canConvert']);
            self::assertSame(3,$preview['after']['operations']);
            $this->load($preview['confirm']);
            self::assertSame([true,12,'native:monero'],$this->db->fetchNumeric("SELECT crypto,scale,instrument FROM assets WHERE code='XMR'"));
            self::assertSame(5,$this->db->fetchOne('SELECT count(*) FROM entries'));
            self::assertSame(2,$this->db->fetchOne("SELECT count(*) FROM entries WHERE mentions->'parts'->>1=tags[1]"));
            self::assertSame(250,(int)$this->db->fetchOne("SELECT sum(minor) FROM entries WHERE account='11'"));
        }
    }

    public function testEditsAfterPreviewInvalidateConfirmation(): void
    {
        SnapshotFixture::create($this->path);
        $preview = $this->load();
        $this->db->executeStatement("INSERT INTO history(book,op,action,actor,reason,request,fingerprint)
            VALUES ('personal','new','add','User','',gen_random_uuid(),'')");
        $this->expectException(Problem::class);
        $this->expectExceptionCode(409);
        $this->load($preview['confirm']);
    }

    public function testBookSettingsAreReplayedTogetherAndArchived(): void
    {
        $editor=new Editor($this->db,'UTC');
        $read=new Reports($this->db,'UTC');
        $save=fn($tags,$previous=[])=>$editor->run('settings',['exceptionTags'=>$tags,'previousExceptionTags'=>$previous,
            'request'=>$this->db->fetchOne('SELECT gen_random_uuid()')]);
        self::assertSame([],$read->catalog()['book']['exception_tags']);
        foreach (['t1',['food'],['t1','t1'],['missing'],[null]] as $invalid) {
            try {
                $save($invalid);
                self::fail('Некорректный выбор тегов принят.');
            } catch (Problem $e) {
                self::assertSame(422,$e->getCode());
            }
        }
        $tags=['t2','t1'];
        $q=['request'=>'cb2c9c44-3275-4efe-aab2-a5c997858238','feeCategory'=>'fee','previous'=>null,
            'exceptionTags'=>$tags,'previousExceptionTags'=>[]];
        $editor->run('settings',$q);
        self::assertTrue($editor->run('settings',$q)['replayed']);
        self::assertSame(2,$read->history([])['changeCount']);
        try {
            $save([]);
            self::fail('Устаревший выбор тегов принят.');
        } catch (Problem $e) {
            self::assertSame(409,$e->getCode());
        }
        file_put_contents($this->path,$this->archive->export());
        $save([],$tags);
        $this->load($this->load()['confirm']);
        $book=$read->catalog()['book'];
        self::assertSame($tags,$book['exception_tags']);
        self::assertSame('fee',$book['fee_category']);
        $history=$read->history(['op'=>'book-exception-tags'])['changes'][0];
        self::assertSame([],$history['prior']->ids);
        self::assertSame('Зимняя поездка, Поездка',$history['result']->name);
    }

    public function testExceptionTagCannotDisappearOrAbsorbAnotherTag(): void
    {
        $this->db->executeStatement("UPDATE books SET exception_tags=ARRAY['t2']");
        $this->db->executeStatement("UPDATE objects SET parent=NULL,hidden=true WHERE id='t2'");
        $tag=['kind'=>'tag','id'=>'t2'];
        self::assertNotNull(CatalogTree::removal($this->db,$tag)['blocked']);
        $bulk=new BulkEdit($this->db,'UTC');
        foreach ([['t1','t2'],['t2','t1']] as [$merge,$value]) {
            try {
                $bulk->preview(['field'=>'tag','merge'=>$merge,'value'=>$value]);
                self::fail('Разрешено объединение с тегом исключительных операций.');
            } catch (Problem $e) {
                self::assertStringContainsString('исключительных операций',$e->getMessage());
            }
        }
        $this->db->executeStatement("UPDATE books SET exception_tags='{}'");
        self::assertNull(CatalogTree::removal($this->db,$tag)['blocked']);
    }

    public function testExceptionTagsMustBelongToImportedCatalog(): void
    {
        $files=$this->contents($this->archive->export());
        $meta=json_decode($files['manifest.json'],true);
        $meta['settings']['exception_tags']=['t1','food'];
        $zip=new ZipArchive();
        self::assertTrue($zip->open($this->path));
        $zip->addFromString('manifest.json',json_encode($meta));
        $zip->close();
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('теги исключительных операций');
        $this->load();
    }

    public function testArchiveIgnoresRetiredFeeAccount(): void
    {
        $files=$this->contents($this->archive->export());
        $meta=json_decode($files['manifest.json'],true);
        $meta['settings']['fee_account']='missing';
        $meta['settings']['fee_category']='fee';
        $zip=new ZipArchive();
        self::assertTrue($zip->open($this->path));
        $zip->addFromString('manifest.json',json_encode($meta));
        $zip->close();
        $preview=$this->load();
        self::assertTrue($this->load($preview['confirm'])['applied']);
        $manifest=$this->contents($this->archive->export())['manifest.json'];
        $settings=json_decode($manifest,true)['settings'];
        self::assertSame('fee',$settings['fee_category']);
        self::assertArrayNotHasKey('fee_account',$settings);
    }

    public function testInvalidArchiveCannotReplaceBook(): void
    {
        SnapshotFixture::create($this->path);
        $preview = $this->load();
        $before = $this->snapshot();
        $zip = new ZipArchive();
        $zip->open($this->path);
        $zip->addFromString('sample/data/jsonl/pairs.jsonl','{}'."\n");
        $zip->close();
        foreach ([$preview['confirm'],null] as $confirm) {
            $this->db->beginTransaction();
            try {
                $this->load($confirm);
                self::fail('Accepted corrupt file');
            } catch (Problem $e) {
                self::assertSame($confirm?409:422,$e->getCode());
            } finally {
                $this->db->rollBack();
            }
        }
        self::assertSame($before,$this->snapshot());
    }

    public function testValidChecksumsCannotOverrideBalanceMismatch(): void
    {
        SnapshotFixture::create($this->path);
        $zip = new ZipArchive();
        $zip->open($this->path);
        $file = 'sample/data/jsonl/balances.jsonl';
        $balances = $zip->getFromName($file);
        $wrong = str_replace('6875','6876',$balances);
        $zip->addFromString($file,$wrong);
        $zip->addFromString('sample/SHA256SUMS',str_replace(hash('sha256',$balances),hash('sha256',$wrong),
            $zip->getFromName('sample/SHA256SUMS')));
        $zip->close();
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('Не сошлись контрольные остатки');
        $this->load();
    }
}

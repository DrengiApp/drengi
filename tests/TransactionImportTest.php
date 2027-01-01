<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{BookArchive, Database, Problem, SnapshotFixture, TransactionImport};
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

require_once __DIR__.'/SnapshotFixture.php';

final class TransactionImportTest extends TestCase
{
    private Connection $db;
    private string $path;
    private const ADMIN = ['admin'=>true,'member'=>'me','name'=>'Администратор','access_id'=>'admin'];
    private const MEMBER = ['admin'=>false,'member'=>'u2','name'=>'Участник','access_id'=>'member'];

    protected function setUp(): void
    {
        $this->db=Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true),set_config('drengi.member','me',true)");
        $this->path=tempnam(sys_get_temp_dir(),'transactions-');
    }

    protected function tearDown(): void
    {
        if (isset($this->path)) unlink($this->path);
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function load(array $p=[], array $viewer=self::ADMIN): array
    {
        $this->db->fetchOne("SELECT set_config('drengi.member',?,true)",[$viewer['member']]);
        $file=new UploadedFile($this->path,'data.csv',test:true);
        return $this->db->transactional(fn()=>(new TransactionImport($this->db,'Europe/Berlin',$viewer,'test-session'))->run($file,$p));
    }

    private function apply(array $preview, array $selected): array
    {
        return ['confirm'=>$preview['confirm'],'selected'=>json_encode($selected),'request'=>$this->db->fetchOne('SELECT gen_random_uuid()')];
    }

    private function rejected(array $p,int $code=422, array $viewer=self::ADMIN): void
    {
        try { $this->load($p,$viewer); self::fail('Expected a rejected request'); }
        catch (Problem $e) { self::assertSame($code,$e->getCode(),$e->getMessage()); }
    }

    private function map(array $plan,array $targets): array
    {
        $choices=[];
        foreach ($plan['items'] as $item) {
            if (isset($targets[$item['name']])) $choices[$item['id']]=['target'=>$targets[$item['name']]];
        }
        return ['options'=>json_encode(compact('choices'))];
    }

    public function testLongBracketedTextDoesNotBlockOtherTagsOrChangeUnmatchedBrackets(): void
    {
        $long=str_repeat('Я',65);
        file_put_contents($this->path,"Дата;Сумма;Валюта;Счёт;Категория;Комментарий\n".
            "2025-03-01 11:00;-5;EUR;Наличные;Продукты;[] [Поездка] [$long] [");
        $plan=$this->load();
        self::assertStringContainsString('длиннее 64',implode(' ',$plan['warnings']));
        self::assertSame([],$plan['newTags']);
        $readable="[] [Поездка] ［{$long}］ [";
        self::assertSame($readable,$plan['rows'][0]['lines'][0]['note']);
        $plain=$this->load(['options'=>'{"tagMode":"plain"}']);
        self::assertSame("[] Поездка $long [",$plain['rows'][0]['lines'][0]['note']);
        $this->load($this->apply($plan,[1]));
        self::assertSame('{t1}',$this->db->fetchOne('SELECT tags FROM entries WHERE note=?',[$readable]));
    }

    public function testSelectiveAppendAndRetry(): void
    {
        $db=$this->db;
        $archive=new BookArchive($db);
        $before=$db->fetchOne('SELECT count(*) FROM entries');
        $generation=$db->fetchOne('SELECT generation FROM books');
        file_put_contents($this->path,<<<'CSV'
            -12,35;евро;Продукты;Кошелёк;2024-01-01 12:00;"Сыр; хлеб [Поездка]";;
            -12.35;EUR;Кафе;Кошелёк;2024-01-01 12:05;Повтор;;
            -80;EUR;Заначка;Кошелёк;2024-01-01 12:30;;;
            80;EUR;Кошелёк;Заначка;2024-01-01 12:30;;;
            200;RUB;Премия;Кошелёк;2024-01-01 13:00:00Z;Бонус;;
            -10;COIN;Игры;Чужой;2024-01-02 08:00;Лишнее;;
            -22;EUR;Не покупать;Кошелёк;2024-01-03 20:35;Сниму галочку;;
            CSV);
        $plan=$this->load();
        self::assertCount(6,$plan['rows']);
        self::assertCount(2,$plan['rows'][2]['lines']);
        self::assertStringContainsString('В файле',$plan['rows'][1]['duplicate']);
        $p=$this->map($plan,['Кошелёк'=>'cash','Чужой'=>'@skip','Заначка'=>'@skip'])+['author'=>'u2'];
        $review=$this->load($p);
        self::assertTrue($review['rows'][2]['ignored']);
        self::assertTrue($review['rows'][4]['ignored']);
        self::assertSame('2024-01-01 14:00:00',$review['rows'][3]['lines'][0]['when']);
        self::assertSame($before,$db->fetchOne('SELECT count(*) FROM entries'));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM history'));
        $this->rejected($p+$this->apply($review,[4,3]));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM history'));
        $save=$p+$this->apply($review,[1,4]);
        self::assertSame(['applied'=>true,'replayed'=>false,'added'=>2,'created'=>1],$this->load($save));
        self::assertTrue($this->load($save)['replayed']);
        $this->rejected(array_replace($save,['selected'=>'[4]']),409);
        $this->rejected($p+$this->apply($review,[1,4]),409);
        self::assertSame($before+2,$db->fetchOne('SELECT count(*) FROM entries'));
        self::assertSame($generation,$db->fetchOne('SELECT generation FROM books'));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM book_copies'));
        self::assertSame(['Премия'],$db->fetchFirstColumn("SELECT name FROM objects WHERE id LIKE 'x%'"));
        self::assertFalse($db->fetchOne("SELECT 1 FROM assets WHERE code='COIN'"));
        self::assertSame(['cash','eur','food',-1235,'u2','{t1}'],$db->fetchNumeric(
            "SELECT account,asset,ref,minor,author,tags FROM entries WHERE note='Сыр; хлеб [Поездка]'"));
        self::assertSame(2,$db->fetchOne("SELECT count(*) FROM history WHERE action='create' AND actor_id='me'"));
        self::assertStringContainsString('В бюджете',$this->load($p)['rows'][0]['duplicate']);
        file_put_contents($this->path,$archive->export());
        self::assertGreaterThan(2,count($this->load()['rows']));
    }

    public function testTagColumnPathAndShortMentionResolveToOneHiddenTag(): void
    {
        $this->db->executeStatement("UPDATE objects SET hidden=true WHERE id='t1'");
        file_put_contents($this->path,<<<'CSV'
            Дата;Сумма;Валюта;Счёт;Категория;Комментарий;Теги
            2025-03-01 11:00;-5;EUR;Наличные;Продукты;Для [зимняя поездка];Поездка / Зимняя поездка
            CSV);
        $plan=$this->load();
        self::assertSame([],$plan['newTags']);
        self::assertSame('Для [Зимняя поездка]',$plan['rows'][0]['lines'][0]['note']);
        self::assertSame(0,$this->load($this->apply($plan,[1]))['created']);
        self::assertSame(['{t2}','t2','t2'],$this->db->fetchNumeric(
            "SELECT tags,mentions->'manual'->>0,mentions->'parts'->>1 FROM entries WHERE note='Для [Зимняя поездка]'"));
    }

    public function testCommentChoicesPreserveExplicitTagsAndRemapEveryMention(): void
    {
        file_put_contents($this->path,<<<'CSV'
            Дата;Сумма;Валюта;Счёт;Категория;Комментарий;Теги
            2025-03-01 11:00;-5;EUR;Наличные;Продукты;Для [Отдых] и [отдых];Поездка
            2025-03-02 12:00;-3;EUR;Основная карта;Продукты;[Поездка];
            CSV);
        $plan=$this->load();
        self::assertSame(['Отдых','Поездка'],$plan['mentioned']);
        self::assertSame(['Отдых'],$plan['newTags']);
        $this->rejected(['options'=>'{"tagMode":"wide"}']+$this->apply($plan,[1]),409);
        $this->rejected(['options'=>'{"tagMode":"unknown"}']);
        foreach (['wide'=>'Для ［Отдых］ и ［отдых］','plain'=>'Для Отдых и отдых'] as $tagMode=>$text) {
            $preview=$this->load(['options'=>json_encode(compact('tagMode'))]);
            self::assertSame([],$preview['newTags']);
            self::assertSame($text,$preview['rows'][0]['lines'][0]['note']);
            self::assertCount(1,$preview['rows'][0]['lines'][0]['tags']);
            self::assertSame([],$preview['rows'][1]['lines'][0]['tags']);
            self::assertSame($plan['rows'][1]['lines'][0]['account'],$preview['rows'][1]['lines'][0]['account']);
        }
        $skip=$this->load($this->map($plan,['Отдых'=>'@skip']));
        self::assertSame('Для ［Отдых］ и ［Отдых］',$skip['rows'][0]['lines'][0]['note']);
        $p=$this->map($plan,['Отдых'=>'t2']);
        $mapped=$this->load($p);
        $note='Для [Зимняя поездка] и [Зимняя поездка]';
        self::assertSame($note,$mapped['rows'][0]['lines'][0]['note']);
        self::assertSame(0,$this->load($p+$this->apply($mapped,[1]))['created']);
        $row=$this->db->fetchAssociative('SELECT tags,mentions FROM entries WHERE note=?',[$note]);
        self::assertSame('{t1,t2}',$row['tags']);
        $mentions=json_decode($row['mentions'],true);
        self::assertSame(['t1'],$mentions['manual']);
        self::assertSame(['Для ','t2',' и ','t2',''],$mentions['parts']);
        self::assertSame('Поездка',$this->db->fetchOne("SELECT result->0->'tagNames'->>'t1' FROM history WHERE action='create'"));
        file_put_contents($this->path,(new BookArchive($this->db))->export(true));
        $again=$this->load();
        $into=$this->map($again,['Зимняя поездка'=>'t1']);
        $changed=$this->load($into);
        self::assertContains('Для [Поездка] и [Поездка]',array_column(array_merge(...array_column($changed['rows'],'lines')),'note'));
    }

    public function testRulesAndPermissions(): void
    {
        $db=$this->db;
        $db->executeStatement("UPDATE objects SET through='2024-01-01 11:00:00+00' WHERE id='cash'");
        file_put_contents($this->path,<<<'CSV'
            Сумма;Валюта;Категория;Счёт;Дата;Комментарий;Куда
            -4;EUR;Продукты;Наличные;01.01.2024 12:00;До;
            45;EUR;;Основная карта;2024-01-01T11:00:00Z;Перевод;Наличные
            -3.001;EUR;Еда;Основная карта;2024-01-01 12:00;Точность;
            -4;EUR;Продукты;Рублёвая карта;2024-01-01 12:01;Валюта;
            -4;EUR;Продукты;Наличные;2024-01-01 12:00:01;После;
            мусор;EUR;Продукты;Наличные;2024-01-01 12:01;Ошибка;
            CSV);
        $plan=$this->load([],self::MEMBER);
        self::assertSame('u2',$plan['author']);
        foreach ([0,1] as $i) self::assertStringContainsString('период закрыт',mb_strtolower($plan['rows'][$i]['error']));
        self::assertStringContainsString('точнее',$plan['rows'][2]['error']);
        self::assertStringContainsString('вне списка',$plan['rows'][3]['error']);
        self::assertNull($plan['rows'][4]['error']);
        self::assertNotNull($plan['rows'][5]['error']);
        self::assertStringContainsString('мусор',$plan['rows'][5]['sample']);
        $this->rejected(['author'=>'me'],403,self::MEMBER);
        $this->rejected($this->map($plan,['Наличные'=>'secret']),422,self::MEMBER);
        $this->rejected($this->map($plan,['Продукты'=>'cash']),422,self::MEMBER);
        $this->rejected($this->apply($plan,[5,2]),409,self::MEMBER);
        self::assertSame(0,$db->fetchOne("SELECT count(*) FROM entries WHERE note='После'"));
        $save=$this->apply($plan,[5]);
        $this->rejected($save+['sourceZone'=>'UTC'],409,self::MEMBER);
        $this->rejected($save,409);
        $this->load($save,self::MEMBER);
        self::assertSame('u2',$db->fetchOne("SELECT author FROM entries WHERE note='После'"));
    }

    public function testAppendReassignsExternalLinksToTheSelectedOperation(): void
    {
        $links=[['url'=>'https://example.org/receipt','title'=>'Чек']];
        $saved=(new \Drengi\Editor($this->db,'UTC'))->run('save',['request'=>$this->db->fetchOne('SELECT gen_random_uuid()'),
            'lines'=>[['when'=>'2024-12-20 11:00:00','account'=>'cash','ref'=>'food','kind'=>'expense',
                'asset'=>'rub','minor'=>'-20','note'=>'Товар']],'externalLinks'=>$links]);
        file_put_contents($this->path,(new BookArchive($this->db))->export(true));
        $plan=$this->load();
        $n=array_find_key($plan['rows'],static fn($r)=>isset($r['lines'][0]['externalLinks']));
        self::assertNotNull($n);
        $this->load($this->apply($plan,[$n+1]));
        $op=$this->db->fetchOne('SELECT op FROM operation_urls WHERE op<>?',[$saved['op']]);
        self::assertSame($links,(new \Drengi\Reports($this->db,'UTC'))->operation($op)['externalLinks']);
    }

    public function testPartialArchiveAndFullSnapshot(): void
    {
        $db=$this->db;
        $archive=new BookArchive($db);
        file_put_contents($this->path,$archive->export(true));
        $zip=new ZipArchive();
        self::assertTrue($zip->open($this->path));
        self::assertSame(4,$zip->numFiles);
        self::assertSame('drengi-transactions/1',json_decode($zip->getFromName('manifest.json'),true)['format']);
        self::assertFalse($zip->locateName('users.jsonl'));
        self::assertStringNotContainsString('"author"',$zip->getFromName('entries.jsonl'));
        $zip->close();
        $plan=$this->load();
        self::assertSame(0,$plan['openings']);
        self::assertNull($this->load(['sourceZone'=>'Asia/Tokyo'])['zoneHint']);
        self::assertSame($db->fetchOne("SELECT count(DISTINCT op) FROM entries WHERE kind<>'opening'"),count($plan['rows']));
        self::assertSame([],array_filter(array_column($plan['rows'],'error')));
        self::assertSame(count($plan['rows']),count(array_filter(array_column($plan['rows'],'duplicate'))));
        SnapshotFixture::create($this->path);
        $plan=$this->load([],self::MEMBER);
        self::assertCount(2,$plan['rows']);
        self::assertSame(1,$plan['openings']);
        self::assertSame([],array_filter(array_column($plan['rows'],'error')));
        $old=$db->fetchOne('SELECT count(*) FROM entries');
        $result=$this->load($this->apply($plan,[1,2]),self::MEMBER);
        self::assertSame(2,$result['added']);
        self::assertSame('Виртуальная карта',$db->fetchOne("SELECT description FROM objects WHERE name='Карта'"));
        self::assertSame($old+3,$db->fetchOne('SELECT count(*) FROM entries'));
        self::assertSame(3,$db->fetchOne("SELECT count(*) FROM entries WHERE author='u2'"));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM book_sources'));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM book_copies'));
        self::assertSame(2,$db->fetchOne("SELECT count(*) FROM objects WHERE kind='author'"));
        self::assertSame(2,$db->fetchOne("SELECT count(*) FROM history WHERE actor_id='u2' AND action='create'"));
    }

    public function testEmptyArticlesUseRenamedDefaultsButUnknownIdsNeedMapping(): void
    {
        $db=$this->db;
        $defaults=$db->fetchAllKeyValue('SELECT kind,id FROM objects WHERE is_default');
        $db->executeStatement("UPDATE objects SET name='Прочее' WHERE is_default");
        $db->executeStatement("UPDATE objects SET name='Без категории' WHERE id='food'");
        file_put_contents($this->path,<<<'CSV'
            Дата;Сумма;Валюта;Счёт;Категория;ID категории
            2025-01-03;-1;EUR;Наличные;;
            2025-01-03;2;EUR;Наличные;;
            2025-01-03;-3;EUR;Наличные;Без категории;
            2025-01-03;4;EUR;Наличные;Без источника;
            2025-01-03;-5;EUR;Наличные;;99
            CSV);
        $plan=$this->load();
        self::assertStringContainsString('Выбери соответствие',$plan['rows'][4]['error']);
        $this->rejected($this->apply($plan,[5]));
        self::assertSame(0,$this->load($this->apply($plan,[1,2,3,4]))['created']);
        self::assertSame([$defaults['category'],$defaults['source'],'food',$defaults['source']],
            $db->fetchFirstColumn("SELECT ref FROM entries WHERE op LIKE 'n%' ORDER BY id"));
    }

    public function testImportedDefaultArticlesFollowCurrentBudgetAcrossArchives(): void
    {
        $db=$this->db;
        $defaults=$db->fetchAllKeyValue('SELECT kind,id FROM objects WHERE is_default');
        $db->executeStatement("UPDATE objects SET name='Прочие расходы' WHERE is_default AND kind='category'");
        file_put_contents($this->path,<<<'CSV'
            [currency]
            1;Евро;1;EUR;t;f;t;f;1
            [objects]
            12;-1;4;Наличные;;f;f;f;4;;f
            13;-1;3;Без категории;;f;f;f;1;;f
            14;-1;2;Без источника;;f;f;f;2;;f
            [records]
            -135;1;13;12;2026-01-05 11:04:00;;;
            450;1;14;12;2026-01-05 11:05:00;;;
            CSV);
        $plan=$this->load();
        self::assertSame(0,$this->load($this->apply($plan,[1,2]))['created']);
        self::assertSame([$defaults['category'],$defaults['source']],
            $db->fetchFirstColumn("SELECT ref FROM entries WHERE op LIKE 'n%' ORDER BY id"));

        $db->executeStatement("UPDATE objects SET name='Прочие доходы' WHERE is_default AND kind='source'");
        file_put_contents($this->path,(new BookArchive($db))->export(true));
        $db->executeStatement("UPDATE objects SET name='Другое' WHERE is_default");
        $plan=$this->load();
        $targets=array_column($plan['items'],'target','name');
        self::assertSame($defaults['category'],$targets['Прочие расходы']);
        self::assertSame($defaults['source'],$targets['Прочие доходы']);
        $manual=$this->load($this->map($plan,['Прочие расходы'=>'food']));
        self::assertSame('food',array_column($manual['items'],'target','name')['Прочие расходы']);
    }

    public function testAnalyticalZipAndBankColumns(): void
    {
        $zip=new ZipArchive();
        $zip->open($this->path,ZipArchive::OVERWRITE);
        $zip->addFromString('expense.csv',"Категория расходов;Логин;Дата;Комментарий;ID валюты;ID категории;Сумма;ID счёта\nПродукты;user;2024-04-02;Сыр;2;15;3,20;9");
        $zip->addFromString('income.csv',"Категория доходов;Логин;Дата;Комментарий;ID валюты;ID категории;Сумма;ID счёта\nЗарплата;user;2024-04-02;Доход;2;2;100;9");
        $zip->addFromString('transfer.csv',"Счёт куда;Счёт откуда;Сумма;Логин;Дата;Комментарий;ID валюты;ID счёта откуда;ID счёта куда\nОсновная карта;Наличные;5;user;2024-04-03;Карта;2;9;10");
        $zip->addFromString('exchange.csv',"Счёт откуда;Сумма (-);Сумма (+);Код валюты (-);Код валюты (+);ID счёта;Логин;Дата\nНаличные;20;21;EUR;USD;9;user;2024-04-04");
        $zip->addFromString('account_category.csv',"Наименование счёта;ID счёта;ID родителя\nНаличные;9;-1\nОсновная карта;10;-1");
        $zip->addFromString('currency.csv',"Код валюты;Курс к рублю;ID валюты\nEUR;1;2");
        $zip->close();
        $plan=$this->load();
        self::assertCount(4,$plan['rows']);
        self::assertSame([],array_filter(array_column($plan['rows'],'error')));
        self::assertSame(0,$this->load($this->apply($plan,[1,2,3,4]))['created']);
        self::assertSame([-320,10000,-500,500,-2000,2100],$this->db->fetchFirstColumn(
            "SELECT minor FROM entries WHERE op LIKE 'n%' ORDER BY id"));
        file_put_contents($this->path,mb_convert_encoding("Когда\tГде\tСколько\tЧем\tНазначение\n2025-02-04 12:34\tНаличные\t-12,50\tруб.\tТранспорт","Windows-1251","UTF-8"));
        $options=json_encode(['columns'=>['header'=>true,'roles'=>['date','account','amount','asset','ref']]]);
        $plan=$this->load(compact('options'));
        self::assertNull($plan['rows'][0]['error']);
        self::assertContains('rub',array_column($plan['items'],'target'));
        self::assertSame('Транспорт',$plan['items'][2]['name']);
    }

    public function testWorkbookAndSheetSelection(): void
    {
        $zip=new ZipArchive();
        $zip->open($this->path,ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml','<workbook xmlns:r="urn:test"><sheets>
            <sheet r:id="s1" name="Итог"/><sheet r:id="s2" name="Выписка"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships>
            <Relationship Id="s1" Target="worksheets/sheet1.xml"/>
            <Relationship Id="s2" Target="/xl/worksheets/sheet2.xml"/></Relationships>');
        $zip->addFromString('xl/sharedStrings.xml','<sst><si><t>Дата</t></si><si><t>Наличные</t></si></sst>');
        $zip->addFromString('xl/worksheets/sheet1.xml','<worksheet><sheetData/></worksheet>');
        $zip->addFromString('xl/worksheets/sheet2.xml',<<<'XML'
            <worksheet><sheetData>
              <row r="2"><c r="A2" t="inlineStr"><is><t>Отчёт банка</t></is></c></row>
              <row r="4">
                <c r="A4" t="s"><v>0</v></c><c r="B4" t="str"><v>Списание</v></c>
                <c r="C4" t="str"><v>Поступление</v></c><c r="D4" t="str"><v>Валюта</v></c>
                <c r="E4" t="str"><v>Счёт</v></c><c r="F4" t="str"><v>Категория</v></c>
              </row>
              <row r="5">
                <c r="A5"><v>45292.5</v></c><c r="B5"><f>1+2.5</f><v>3.5</v></c>
                <c r="D5" t="str"><v>EUR</v></c><c r="E5" t="s"><v>1</v></c>
                <c r="F5" t="inlineStr"><is><t>Продукты</t></is></c>
              </row>
              <row r="7">
                <c r="A7"><v>45293.25</v></c><c r="C7"><v>42</v></c>
                <c r="D7" t="str"><v>EUR</v></c><c r="E7" t="s"><v>1</v></c>
              </row>
            </sheetData></worksheet>
            XML);
        $zip->close();
        self::assertSame(['Итог','Выписка'],$this->load()['sheets']);
        $params=['options'=>'{"sheet":1}'];
        $review=$this->load($params);
        self::assertSame(['5','7'],array_column($review['rows'],'number'));
        self::assertStringContainsString('Формулы',implode(' ',$review['warnings']));
        self::assertSame('2024-01-01 12:00:00',$review['rows'][0]['lines'][0]['when']);
        self::assertSame('income',$review['rows'][1]['lines'][0]['kind']);
        $save=$this->apply($review,[1,2]);
        $this->rejected($save,409);
        $this->load($params+$save);
        self::assertSame([-350,4200],$this->db->fetchFirstColumn("SELECT minor FROM entries WHERE op LIKE 'n%' ORDER BY id"));
    }

    private function ods(string $rows,string $first=''): void
    {
        $zip=new ZipArchive();
        $zip->open($this->path,ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype','application/vnd.oasis.opendocument.spreadsheet');
        $zip->addFromString('content.xml',<<<XML
            <office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0"
              xmlns:style="urn:oasis:names:tc:opendocument:xmlns:style:1.0"
              xmlns:t="urn:oasis:names:tc:opendocument:xmlns:table:1.0"
              xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0">
              <office:automatic-styles><style:style style:name="hidden" style:family="table">
                <style:table-properties t:display="false"/>
              </style:style></office:automatic-styles>
              <office:body><office:spreadsheet>
                <t:table t:name="Пропустить" t:style-name="hidden"/>
                <t:table t:name="Итог">$first</t:table>
                <t:table t:name="Выписка">
                  <t:table-row t:number-rows-repeated="2"/>
                  <t:table-header-rows><t:table-row>
                    <t:table-cell><text:p>Дата</text:p></t:table-cell>
                    <t:table-cell><text:p>Время</text:p></t:table-cell>
                    <t:table-cell t:number-columns-repeated="2"/>
                    <t:table-cell><text:p>Сумма</text:p></t:table-cell>
                    <t:table-cell><text:p>Валюта</text:p></t:table-cell>
                    <t:table-cell><text:p>Счёт</text:p></t:table-cell>
                    <t:table-cell><text:p>Комментарий</text:p></t:table-cell>
                  </t:table-row></t:table-header-rows>
                  $rows
                  <t:table-row t:number-rows-repeated="1000000"><t:table-cell t:number-columns-repeated="16384"/></t:table-row>
                </t:table>
              </office:spreadsheet></office:body>
            </office:document-content>
            XML);
        $zip->close();
    }

    public function testOdsSheetsCachedValuesAndRepeatedRows(): void
    {
        $this->ods(<<<'XML'
            <t:table-row t:number-rows-repeated="2">
              <t:table-cell office:value-type="date" office:date-value="2024-01-02"><text:p>02.01.24</text:p></t:table-cell>
              <t:table-cell office:value-type="time" office:time-value="PT9H7M2.00004S"/>
              <t:table-cell/><t:covered-table-cell/>
              <t:table-cell office:value-type="currency" office:currency="EUR" office:value="-1250.0E-3" t:formula="of:=-5/4"><text:p>−1,25 €</text:p></t:table-cell>
              <t:table-cell/>
              <t:table-cell><text:p>Наличные</text:p></t:table-cell>
              <t:table-cell><text:p>А<text:s text:c="2"/><text:span>Б</text:span></text:p><text:p>В</text:p></t:table-cell>
              <t:table-cell t:number-columns-repeated="16000"/>
            </t:table-row>
            <t:table-row>
              <t:table-cell office:value-type="date" office:date-value="2024-01-03T08:00:00Z"/>
              <t:table-cell t:number-columns-repeated="3"/>
              <t:table-cell office:value-type="float" office:value="7.350000000000001"><text:p>7,35</text:p></t:table-cell>
              <t:table-cell office:value-type="string" office:string-value="EUR"/>
              <t:table-cell><text:p>Наличные</text:p></t:table-cell>
            </t:table-row>
            <t:table-row>
              <t:table-cell office:value-type="date" office:date-value="2024-01-02T08:07:01.99996Z"/>
              <t:table-cell t:number-columns-repeated="3"/>
              <t:table-cell office:value-type="currency" office:currency="USD" office:value="-1.25"/>
              <t:table-cell/><t:table-cell><text:p>Наличные</text:p></t:table-cell>
            </t:table-row>
            XML);
        self::assertSame(['Итог','Выписка'],$this->load()['sheets']);
        $params=['options'=>'{"sheet":1}'];
        $review=$this->load($params);
        self::assertSame('ODS',$review['format']);
        self::assertSame(['4','5','6','7'],array_column($review['rows'],'number'));
        self::assertStringContainsString('Формулы',implode(' ',$review['warnings']));
        $line=$review['rows'][0]['lines'][0];
        self::assertSame('2024-01-02 09:07:02',$line['when']);
        self::assertSame("А  Б\nВ",$line['note']);
        self::assertSame('В файле · строка 4',$review['rows'][1]['duplicate']);
        self::assertStringContainsString('точнее',$review['rows'][2]['error']);
        self::assertSame($line['when'],$review['rows'][3]['lines'][0]['when']);
        self::assertNull($review['rows'][3]['error']);
        self::assertNull($review['rows'][3]['duplicate']);
        $save=$this->apply($review,[1]);
        $this->rejected($save,409);
        $this->load($params+$save);
        self::assertSame([-125],$this->db->fetchFirstColumn("SELECT minor FROM entries WHERE op LIKE 'n%'"));
    }

    public function testOdsAccountLookupKeepsFirstRowCurrencyWithoutHeaders(): void
    {
        $rows='';
        foreach (['EUR','USD'] as $code) {
            $rows.='<t:table-row><t:table-cell office:value-type="currency" office:currency="'.$code.'" office:value="-10"/>
                <t:table-cell/><t:table-cell office:string-value="Продукты"/><t:table-cell office:string-value="Наличные"/>
                <t:table-cell office:value-type="date" office:date-value="2025-01-02T23:59:59.99996Z"/></t:table-row>';
        }
        $this->ods('',$rows);
        $review=$this->load();
        self::assertSame('2025-01-03 01:00:00',$review['rows'][0]['lines'][0]['when']);
        self::assertNull($review['rows'][1]['duplicate']);
        $this->load($this->apply($review,[1,2]));
        self::assertSame(['eur','usd'],$this->db->fetchFirstColumn("SELECT asset FROM entries WHERE op LIKE 'n%' ORDER BY id"));
    }

    public function testOdsLimitsBeforeExpandingRepeatedContent(): void
    {
        foreach ([
            '<t:table-row t:number-rows-repeated="150002"><t:table-cell><text:p>A</text:p></t:table-cell></t:table-row>',
            '<t:table-row><t:table-cell t:number-columns-repeated="129"><text:p>A</text:p></t:table-cell></t:table-row>',
            '<t:table-row><t:table-cell><text:p>A<text:s text:c="131073"/></text:p></t:table-cell></t:table-row>',
        ] as $row) {
            $this->ods($row);
            $this->rejected(['options'=>'{"sheet":1}']);
        }
    }

    public function testHeaderTransfersMissingAccountsAndTimezones(): void
    {
        file_put_contents($this->path,<<<'CSV'
            value;currency;object;account;date;comment;user;group
            30;EUR;Наличные;Основная карта;2025-01-03 15:00;В банке;;
            -30;EUR;Основная карта;Наличные;2025-01-03 15:00;В банке;;
            -30;EUR;Основная карта;Наличные;2025-01-03 16:00;Без пары;;
            -7;EUR;Продукты;Наличные;2025-03-30 02:15;Перевод часов;;
            CSV);
        $plan=$this->load();
        self::assertCount(3,$plan['rows']);
        self::assertSame(['-30','30'],array_column($plan['rows'][0]['lines'],'minor'));
        self::assertStringContainsString('вторую строку',$plan['rows'][1]['error']);
        self::assertStringContainsString('переводе часов',$plan['rows'][2]['error']);
        self::assertSame('2025-03-30 04:15:00',$this->load(['sourceZone'=>'UTC'])['rows'][2]['lines'][0]['when']);
        file_put_contents($this->path,<<<'CSV'
            Дата;Время;Пояс;Сумма;Описание
            13.05.2025;15:30;Asia/Tokyo;-7,5;Обед
            13.05.2025;15:30;+09:00;-7,5;Обед
            13.05.2025;15:35:01;+09:00;-7,5;Обед
            CSV);
        $plan=$this->load();
        $category=$this->db->fetchOne("SELECT id FROM objects WHERE kind='category' AND is_default");
        self::assertSame(['@choose','@choose',$category],array_column($plan['items'],'target'));
        $p=$this->map($plan,['Счёт не указан'=>'cash','Валюта не указана'=>'eur']);
        $plan=$this->load($p);
        self::assertSame('2025-05-13 08:30:00',$plan['rows'][0]['lines'][0]['when']);
        self::assertNotNull($plan['rows'][1]['duplicate']);
        self::assertNull($plan['rows'][2]['duplicate']);
    }

    public function testDetailedExcelOnlyCleansNumericNoiseNearCents(): void
    {
        $zip=new ZipArchive();
        $zip->open($this->path,ZipArchive::OVERWRITE);
        $zip->addFromString('xl/workbook.xml','<workbook xmlns:r="urn:test"><sheets>
            <sheet r:id="s1" name="Операции"/></sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels','<Relationships>
            <Relationship Id="s1" Target="worksheets/sheet1.xml"/></Relationships>');
        $xml='<worksheet><sheetData><row><c t="str"><v>Тип операции</v></c><c t="str"><v>Счёт</v></c>
            <c t="str"><v>Сумма</v></c><c t="str"><v>Валюта</v></c><c t="str"><v>Дата</v></c></row>';
        foreach ([
            ['Перемещение','Наличные','-7.350000000000001','n'],
            ['Перемещение','Основная карта','7.349999999999999','n'],
            ['Расход','Наличные','-67.20000000000001','n'],
            ['Расход','Наличные','-7.350000000000001','str'],
            ['Расход','Наличные','-7.351','n'],
            ['Расход','Наличные','-7.35000000000001','n'],
        ] as [$type,$account,$amount,$format]) {
            $xml.='<row><c t="str"><v>'.$type.'</v></c><c t="str"><v>'.$account.'</v></c>
                <c t="'.$format.'"><v>'.$amount.'</v></c><c t="str"><v>€</v></c><c><v>45292.5</v></c></row>';
        }
        $zip->addFromString('xl/worksheets/sheet1.xml',$xml.'</sheetData></worksheet>');
        $zip->close();
        $plan=$this->load();
        self::assertCount(5,$plan['rows']);
        self::assertSame(['-735','735'],array_column($plan['rows'][0]['lines'],'minor'));
        self::assertStringContainsString('Excel в суммах · 3',implode(' ',$plan['warnings']));
        foreach ([2,3,4] as $i) self::assertStringContainsString('точнее',$plan['rows'][$i]['error']);
        $this->load($this->apply($plan,[1,2]));
        self::assertSame([-735,735,-6720],$this->db->fetchFirstColumn("SELECT minor FROM entries WHERE op LIKE 'n%' ORDER BY id"));
        $shifted=$this->load(['sourceZone'=>'UTC']);
        self::assertSame(['zone'=>'Europe/Berlin','offsets'=>[3600],'matches'=>2,'current'=>0],$shifted['zoneHint']['suggestion']);
    }

    public function testZoneHintIsOnlyAPreviewAndCountsCompleteBudgetOperations(): void
    {
        $csv=<<<'CSV'
            Дата;Сумма;Валюта;Счёт;Категория;Куда
            2025-01-30 00:01;-13.01;EUR;Наличные;Продукты;
            2025-01-30 00:15;-77.02;EUR;Основная карта;;Наличные
            CSV;
        file_put_contents($this->path,$csv);
        $params=['sourceZone'=>'Europe/Moscow'];
        $this->load($params+$this->apply($this->load($params),[1,2]));
        $count=$this->db->fetchOne('SELECT count(*) FROM entries');
        $extra="\n2025-01-30 00:16;-77.02;EUR;Основная карта;;Наличные";
        file_put_contents($this->path,str_replace('00:01','00:06:01',$csv).$extra);
        self::assertNull($this->load()['zoneHint']); // One transfer, repeated, and an expense 301 seconds away.
        file_put_contents($this->path,str_replace('00:01','00:06',$csv).$extra);
        $plan=$this->load();
        self::assertSame(['zone'=>'Europe/Moscow','offsets'=>[10800],'matches'=>2,'current'=>0],$plan['zoneHint']['suggestion']);
        self::assertSame('2025-01-30 00:06:00',$plan['rows'][0]['lines'][0]['when']);
        self::assertNull($plan['rows'][0]['duplicate']);
        self::assertStringContainsString('В файле',$plan['rows'][2]['duplicate']);
        $this->rejected($params+$this->apply($plan,[1]),409);
        $review=$this->load($params);
        self::assertNull($review['zoneHint']);
        self::assertSame('2025-01-29 22:06:00',$review['rows'][0]['lines'][0]['when']);
        foreach ($review['rows'] as $row) self::assertStringContainsString('В бюджете',$row['duplicate']);
        self::assertSame($count,$this->db->fetchOne('SELECT count(*) FROM entries'));
    }

    public function testExplicitTimesAndBareDatesDoNotVote(): void
    {
        $header="Дата;Пояс;Сумма;Валюта;Счёт;Категория\n";
        $rows='';
        for ($i=1;$i<=7;++$i) $rows.="2025-01-20 00:00;;-$i;EUR;Наличные;Продукты\n";
        file_put_contents($this->path,$header.$rows);
        $params=['sourceZone'=>'Asia/Kathmandu'];
        $this->load($params+$this->apply($this->load($params),range(1,7)));
        $mixed=$header;
        foreach (['2025-01-20;','2025-01-20 00:00;Europe/Berlin','2025-01-20 00:00;+01:00',
            '2025-01-20T00:00:00Z;',strtotime('2025-01-20 UTC').';','2025-01-20 00:00;'] as $i=>$time) {
            $mixed.=$time.';-'.($i+1).";EUR;Наличные;Продукты\n";
        }
        file_put_contents($this->path,$mixed);
        $plan=$this->load();
        self::assertSame([],array_filter(array_column($plan['rows'],'error')));
        self::assertNull($plan['zoneHint']);
        file_put_contents($this->path,$mixed.'2025-01-20 00:00;;-7;EUR;Наличные;Продукты');
        self::assertSame(['zone'=>'Asia/Kathmandu','offsets'=>[20700],'matches'=>2,'current'=>0],$this->load()['zoneHint']['suggestion']);
    }

    public function testClosePaymentsWithTheSameAmountCanHaveSeparateMatches(): void
    {
        file_put_contents($this->path,<<<'CSV'
            Дата;Сумма;Валюта;Счёт;Категория
            2025-01-21 13:03;-14;EUR;Наличные;Продукты
            2025-01-21 13:01;-14;EUR;Наличные;Продукты
            2025-01-21 13:01;-14;EUR;Наличные;Продукты
            CSV);
        $this->load($this->apply($this->load(),[1,2]));
        $shifted=$this->load(['sourceZone'=>'UTC']);
        self::assertSame(2,$shifted['zoneHint']['suggestion']['matches']);
        self::assertStringContainsString('13:03:00',$this->load()['rows'][0]['duplicate']);
    }

    public function testDifferentAccountClocksOverrideAnOverallWinner(): void
    {
        $csv=<<<'CSV'
            Дата;Пояс;Сумма;Валюта;Счёт;Категория;Куда
            2025-01-03 14:01;Europe/Berlin;-10;EUR;Наличные;Продукты;
            2025-01-03 14:05;Europe/Berlin;-11;EUR;Наличные;Продукты;
            2025-01-03 14:11;Europe/Sofia;-12;EUR;Основная карта;Продукты;
            2025-01-03 14:12;Europe/Sofia;-13;EUR;Основная карта;Продукты;
            2025-01-03 14:13;Europe/Sofia;-14;EUR;Основная карта;Продукты;
            2025-01-03 14:14;Europe/Sofia;-15;EUR;Основная карта;;Наличные
            CSV;
        file_put_contents($this->path,$csv);
        $this->load($this->apply($this->load(),range(1,6)));
        file_put_contents($this->path,str_replace(['Europe/Berlin','Europe/Sofia'],'',$csv));
        $plan=$this->load();
        self::assertNull($plan['zoneHint']['suggestion']);
        $names=array_column($plan['items'],'name','id');
        $groups=[];
        foreach ($plan['zoneHint']['groups'] as $group) {
            foreach ($group['accounts'] as $a) $groups[$group['zone']]=[$names[$a['id']],$a['matches']];
        }
        self::assertSame(['Europe/Berlin'=>['Наличные',2],'Europe/Sofia'=>['Основная карта',3]],$groups);
        $only=$this->load($this->map($plan,['Наличные'=>'@skip']));
        self::assertSame(['zone'=>'Europe/Sofia','offsets'=>[7200],'matches'=>3,'current'=>0],$only['zoneHint']['suggestion']);
    }

    public function testZoneRulesOnFileDatesAndTies(): void
    {
        $csv=<<<'CSV'
            Дата;Сумма;Валюта;Счёт;Категория
            2025-01-05 13:15;-11;EUR;Наличные;Продукты
            2025-01-05 13:25;-12;EUR;Наличные;Продукты
            2025-07-05 13:45;-13;EUR;Наличные;Продукты
            2025-07-05 13:55;-14;EUR;Наличные;Продукты
            CSV;
        file_put_contents($this->path,$csv);
        $params=['sourceZone'=>'Europe/Sofia'];
        $this->load($params+$this->apply($this->load($params),range(1,4)));
        self::assertSame(['zone'=>'Europe/Sofia','offsets'=>[7200,10800],'matches'=>4,'current'=>2],
            $this->load(['sourceZone'=>'Europe/Moscow'])['zoneHint']['suggestion']);
        $this->load($this->apply($this->load(),range(1,4)));
        self::assertNull($this->load(['sourceZone'=>'UTC'])['zoneHint']);
    }

    public function testDetailedStatementPairsAndTotals(): void
    {
        file_put_contents($this->path,<<<'CSV'
            Тип операции;Счёт;Категория;Сумма;Валюта;Дата;Комментарии;Пользователь
            Перемещение;Основная карта;;15;€;2025-02-10 15:10:30;Взнос;user
            Перемещение;Наличные;;-15,00;€;2025-02-10 15:10:30;Взнос;user
            Обмен валют;Наличные;;-12;€;2025-02-10 15:10:30;Обмен;user
            Обмен валют;Наличные;;13;$;2025-02-10 15:10:30;Обмен;user
            Расход;Наличные;Продукты;-5;€;2025-02-10 16:00;Чай [Поездка];user
            Итого ;;;-17;€;;;
            ;;;13;$;;;
            CSV);
        $plan=$this->load();
        self::assertSame(['2–3','4–5','6'],array_column($plan['rows'],'number'));
        self::assertSame([null,null,null],array_column($plan['rows'],'error'));
        self::assertSame(['-15','15'],array_column($plan['rows'][0]['lines'],'minor'));
        self::assertSame(['exchange','exchange'],array_column($plan['rows'][1]['lines'],'kind'));
        self::assertSame('Чай [Поездка]',$plan['rows'][2]['lines'][0]['note']);
        self::assertSame(2,$this->load($this->apply($plan,[1,2]))['added']);
        self::assertSame([['cash','eur',-1500],['bank','eur',1500],['cash','eur',-1200],['cash','usd',1300]],
            $this->db->fetchAllNumeric("SELECT account,asset,minor FROM entries WHERE op LIKE 'n%' ORDER BY id"));
        self::assertCount(2,array_filter(array_column($this->load()['rows'],'duplicate')));
    }

    public function testIncompleteOrAmbiguousPostingsCannotBeAdded(): void
    {
        file_put_contents($this->path,<<<'CSV'
            Тип операции;Счёт;Сумма;Валюта;Дата;Пользователь
            Перемещение;Наличные;-3;€;2025-01-02 12:00;a
            Перемещение;Основная карта;3;€;2025-01-02 12:00;b
            Перемещение;Наличные;-4;€;2025-01-02 12:01;b
            Перемещение;Основная карта;5;€;2025-01-02 12:01;b
            Обмен валют;Наличные;-3;€;2025-01-02 13:00;a
            Обмен валют;Наличные;3;$;2025-01-02 13:00;a
            Обмен валют;Наличные;5;₽;2025-01-02 13:00;a
            Итого;;10;€;;
            ;;6;€;2025-01-03;
            CSV);
        $plan=$this->load();
        self::assertSame(['2','3','4–5','6–8','10'],array_column($plan['rows'],'number'));
        self::assertStringContainsString('второй строки',$plan['rows'][0]['error']);
        self::assertStringContainsString('совпадать',$plan['rows'][2]['error']);
        self::assertStringContainsString('Несколько вариантов',$plan['rows'][3]['error']);
        $this->rejected($this->apply($plan,[4]));
    }

    public function testNewCurrenciesUseTheCatalogWithoutGuessingATokenNetwork(): void
    {
        file_put_contents($this->path,<<<'CSV'
            Дата;Счёт;Сумма;Валюта;Категория
            2025-01-03;Биржа;-0,000000000001;XMR;Продукты
            2025-01-03;Биржа;-1;USDT;Продукты
            2025-01-03;Биржа;-1;SOL;Продукты
            2025-01-03;Биржа;-1;CAD;Продукты
            2025-01-03;Биржа;-1;MTL;Продукты
            2025-01-03;Биржа;-1;ABC;Продукты
            CSV);
        $plan=$this->load();
        $this->load($this->apply($plan,range(1,6)));
        $rows=$this->db->fetchAllNumeric("SELECT code,crypto,instrument,auto_rate,scale,minor FROM assets a
            JOIN entries e ON e.asset=a.id WHERE e.op LIKE 'n%' ORDER BY e.id");
        self::assertSame([
            ['XMR',true,'native:monero',true,12,-1],['USDT',true,null,false,2,-100],
            ['SOL',true,'native:solana',true,2,-100],['CAD',false,'iso:CAD',true,2,-100],
            ['MTL',false,null,false,2,-100],['ABC',false,null,false,2,-100],
        ],$rows);
    }

    public function testAppendPreservesExplicitInstrumentAndDisabledRatesAcrossNetworks(): void
    {
        $db=$this->db;
        $db->executeStatement('SAVEPOINT source_book');
        $db->executeStatement("INSERT INTO assets(book,id,name,code,scale,crypto,hidden,position,auto_rate,instrument)
            SELECT 'personal','tron','Tron',code,scale,true,false,12,false,id FROM instruments WHERE code='USDT' AND id LIKE 'tron:%'");
        $db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
            VALUES('personal','tr','2025-01-03','2025-01-03','archive','expense','coins','food','tron',-1,'Tron','{}','me')");
        $archive=new BookArchive($db);
        $full=$archive->export();
        $partial=$archive->export(operations:true);
        $db->executeStatement('ROLLBACK TO SAVEPOINT source_book');
        file_put_contents($this->path,$partial);
        $item=array_column($this->load()['items'],null,'name')['Tron'];
        self::assertNull($item['draft']['instrument']);
        $db->executeStatement("INSERT INTO assets(book,id,name,code,scale,crypto,hidden,position,instrument)
            SELECT 'personal','eth','Ethereum',code,scale,true,false,12,id FROM instruments WHERE code='USDT' AND id LIKE 'ethereum:%'");
        file_put_contents($this->path,$full);
        $preview=$this->load();
        self::assertSame('@choose',array_column($preview['items'],'target','name')['Tron']);
        $options=$this->map($preview,['Tron'=>'@new']);
        $plan=$this->load($options);
        $row=array_search('Tron',array_map(fn($r)=>$r['lines'][0]['note'],$plan['rows']),true);
        self::assertNotFalse($row);
        $this->load($options+$this->apply($plan,[$row+1]));
        self::assertSame([true,false,-1],$db->fetchNumeric("SELECT instrument LIKE 'tron:%',auto_rate,minor
            FROM assets a JOIN entries e ON e.asset=a.id WHERE e.note='Tron'"));
    }

    public function testLevSymbolMatchesTheRightCurrency(): void
    {
        file_put_contents($this->path,"Дата;Счёт;Сумма;Валюта;Категория\n2025-01-03;Наличные;-4,50;лв.;Продукты");
        $plan=$this->load();
        $asset=$plan['rows'][0]['lines'][0]['asset'];
        self::assertSame('BGN',array_column($plan['items'],'draft','id')[$asset]['code']);
        $this->db->executeStatement("INSERT INTO assets(book,id,name,code,scale,crypto,hidden,position) VALUES
            ('personal','lev','лв.','BGN',2,false,false,10),('personal','second','Лев','BGN',2,false,false,11)");
        self::assertSame('lev',array_column($this->load()['items'],'target','id')[$asset]);
        $this->db->executeStatement("UPDATE assets SET name='Другой лев' WHERE id='lev'");
        self::assertSame('@choose',array_column($this->load()['items'],'target','id')[$asset]);
    }

    public function testSeparatedIncomeSourcesAndExpenses(): void
    {
        file_put_contents($this->path,<<<'CSV'
            Операции из банка
            Дата;Счёт;Валюта;Сумма;Источник;Категория
            05.01.2026;Наличные;EUR;1000;Работа;
            05.01.2026;Наличные;EUR;5;;Продукты
            05.01.2026;Наличные;EUR;5;Работа;Продукты
            CSV);
        $plan=$this->load();
        self::assertSame('income',$plan['rows'][0]['lines'][0]['kind']);
        self::assertSame('-5',$plan['rows'][1]['lines'][0]['minor']);
        self::assertNotNull($plan['rows'][2]['error']);
    }

    public function testRecheckCutoffAfterPreviewAndRollbackWholeSelection(): void
    {
        $data="date;amount;currency;account;category\n";
        for ($i=1;$i<=501;++$i) $data.="2024-11-01 13:00;-$i;EUR;Новый;Продукты\n";
        $data.="2024-11-01 13:00;-12;EUR;Наличные;Продукты\n";
        file_put_contents($this->path,$data);
        $plan=$this->load();
        self::assertCount(502,$plan['rows']);
        self::assertSame([],array_filter(array_column($plan['rows'],'error')));
        $this->db->executeStatement("UPDATE objects SET through='2024-11-01 12:00:00+00' WHERE id='cash'");
        $this->rejected($this->apply($plan,range(1,502)),409);
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM history'));
        self::assertFalse($this->db->fetchOne("SELECT 1 FROM objects WHERE name='Новый'"));
        $next=$this->load();
        self::assertStringContainsString('Период закрыт',$next['rows'][501]['error']);
        $answer=$this->load($this->apply($next,range(1,501)));
        self::assertSame([501,1],[$answer['added'],$answer['created']]);
        self::assertSame(501,$this->db->fetchOne("SELECT count(*) FROM entries WHERE op LIKE 'n%'"));
    }

    public function testExtendedFormatAndTamper(): void
    {
        $input=<<<'CSV'
            [currency]
            1;Евро;1;EUR;t;f;t;f;1
            [objects]
            11;-1;4;Карта;;f;f;f;3;;f
            12;-1;4;Наличные;;f;f;f;4;;f
            [records]
            2400;1;-1;12;2005-01-01;;;
            -135;1;12;11;2026-01-05 11:04:00;;3;
            135;1;11;12;2026-01-05 11:04:00;;3;
            CSV;
        file_put_contents($this->path,$input);
        $plan=$this->load();
        self::assertSame(1,$plan['openings']);
        self::assertCount(1,$plan['rows']);
        $p=$this->map($plan,['Карта'=>'cash']);
        self::assertStringContainsString('два разных',$this->load($p)['rows'][0]['error']);
        $this->rejected($p+$this->apply($plan,[1]),409);
        file_put_contents($this->path,str_replace('135','136',$input));
        $this->rejected($this->apply($plan,[1]),409);
        $two=$input."\n-136;1;12;11;2026-01-05 11:35:00;;3;\n136;1;11;12;2026-01-05 11:35:00;;3;";
        file_put_contents($this->path,$two);
        $params=['sourceZone'=>'Europe/Sofia']+$this->map($plan,['Карта'=>'bank']);
        $this->load($params+$this->apply($this->load($params),[1,2]));
        $mapped=$this->map($plan,['Карта'=>'bank']);
        self::assertSame(2,$this->load($mapped)['zoneHint']['suggestion']['matches']);
        $zip=new ZipArchive();
        $zip->open($this->path,ZipArchive::OVERWRITE);
        $zip->addFromString('backup.txt',$two);
        $zip->close();
        self::assertSame('Europe/Sofia',$this->load($mapped)['zoneHint']['suggestion']['zone']);
    }
}

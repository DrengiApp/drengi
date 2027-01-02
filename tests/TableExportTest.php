<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Database,Editor,ExternalLinks,Problem,Reports,TableExport};
use OpenSpout\Reader\{ODS,XLSX};
use PHPUnit\Framework\TestCase;

final class TableExportTest extends TestCase
{
    private const ZONE = 'Europe/Berlin';
    private Connection $db;
    private Reports $reports;
    private array $day;

    protected function setUp(): void
    {
        $this->db=Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true)");
        $this->reports=new Reports($this->db,self::ZONE);
        $date=$this->db->fetchOne("SELECT wall::date FROM entries WHERE op='group1' LIMIT 1");
        $this->day=['from'=>$date,'to'=>$date];
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function table(array $q): array
    {
        $q+=$this->day+['view'=>'journal','format'=>'csv','layout'=>'detail',
            'revision'=>$this->reports->version(),'snapshot'=>$this->reports->priceSnapshot()];
        $file=(new TableExport($this->db,self::ZONE,$q))->download('family');
        self::assertStringStartsWith('attachment; filename="Drengi-family-',$file->headers->get('Content-Disposition'));
        ob_start();
        try {
            $file->sendContent();
            $data=ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertSame((string)strlen($data),$file->headers->get('Content-Length'));
        $tmp=tmpfile();
        fwrite($tmp,$data);
        rewind($tmp);
        $rows=[];
        if ($q['format']==='csv') {
            self::assertSame("\xEF\xBB\xBF",fread($tmp,3));
            while (($r=fgetcsv($tmp,0,',','"',''))!==false) $rows[]=$r;
        } else {
            if ($q['format']==='xlsx' && in_array($q['view'],['report','balances'],true) && $q['layout']==='visual') {
                $zip=new ZipArchive();
                self::assertTrue($zip->open(stream_get_meta_data($tmp)['uri']));
                $sheet=$zip->getFromName('xl/worksheets/sheet1.xml');
                $zip->close();
                self::assertStringContainsString('topLeftCell="B2"',$sheet);
                if ($q['view']==='report') {
                    self::assertStringContainsString('summaryBelow="0"',$sheet);
                    self::assertStringContainsString('outlineLevel="1"',$sheet);
                }
            }
            $reader=$q['format']==='ods' ? new ODS\Reader() : new XLSX\Reader();
            $reader->open(stream_get_meta_data($tmp)['uri']);
            try {
                foreach ($reader->getSheetIterator() as $sheet) {
                    foreach ($sheet->getRowIterator() as $row) $rows[]=$row->toArray();
                }
            } finally {
                $reader->close();
            }
        }
        fclose($tmp);
        $head=array_shift($rows);
        self::assertSame([],array_intersect(['Часовой пояс','Момент UTC','Сверено по, UTC','Исходный автор','ID автора'],$head));
        return array_map(fn($row)=>array_combine($head,$row),$rows);
    }

    public function testEveryViewAndLayoutIsReadableInAllThreeFormats(): void
    {
        foreach (['journal'=>[4,7,10,10],'statement'=>[3,6,6,6]] as $view=>$counts) {
            foreach (['summary','visual','detail','analysis'] as $i=>$layout) {
                $q=compact('view','layout')+['target'=>'eur','offset'=>60,'asc'=>true];
                if ($view==='statement') $q['account']='bank';
                $csv=$this->table($q);
                self::assertCount($counts[$i],$csv);
                if ($layout==='summary') self::assertSame('€',array_last($csv)['Валюта']);
                elseif ($layout!=='visual' || $view==='statement') self::assertSame('€',$csv[0]['Валюта оценки']);
                foreach (['xlsx','ods'] as $format) {
                    $sheet=$this->table($q+compact('format'));
                    self::assertCount(count($csv),$sheet);
                    self::assertSame(array_keys($csv[0]),array_keys($sheet[0]));
                    if ($layout!=='summary') {
                        self::assertSame($csv[0]['Дата и время'],$sheet[0]['Дата и время']->format('Y-m-d H:i:s'));
                    }
                    if ($layout==='analysis') {
                        self::assertSame(array_column($csv,'ID проводки'),array_column($sheet,'ID проводки'));
                        self::assertEquals(-97,$sheet[0]['Сумма']);
                    }
                }
            }
        }
    }

    public function testLinkedPurchaseExportsTheSameSelectionAcrossViews(): void
    {
        ExternalLinks::save($this->db,'group1',[],[['url'=>'https://example.org/orders/tx93','title'=>'Квитанция']]);
        $q=['account'=>'bank','target'=>'eur','layout'=>'analysis'];
        foreach (['journal'=>'TX93','statement'=>'квитанц'] as $view=>$text) {
            $rows=$this->table($q+compact('view','text'));
            self::assertSame(['group1','group1'],array_column($rows,'ID операции'));
        }
        $report=$this->table(['view'=>'report','text'=>'example.org','target'=>'eur','layout'=>'visual','step'=>'day']);
        self::assertSame(20.70,(float)$report[0]['Итого']);
    }

    public function testMatchedAmountsAndRunningBalancesAcrossPages(): void
    {
        $all=$this->table(['from'=>'1900-01-01','layout'=>'analysis','offset'=>120,'asc'=>true,'account'=>'bank']);
        self::assertCount(390,$all);
        self::assertSame(['s360','i360'],array_slice(array_column($all,'ID операции'),0,2));
        self::assertSame('transfer1',array_last($all)['ID операции']);
        $filtered=$this->table(['layout'=>'analysis','text'=>'губки','target'=>'eur']);
        self::assertSame(['-5.10'],array_column($filtered,'Оценка'));
        $statement=['view'=>'statement','account'=>'bank','asset'=>'eur','text'=>'губки','target'=>'eur'];
        $match=$this->table($statement);
        self::assertCount(1,$match);
        $rows=$this->table(['text'=>'']+$statement);
        self::assertSame($rows[1]['Остаток'],$match[0]['Остаток']);
        $totals=$this->table(['layout'=>'summary','text'=>'нет совпадений']+$statement);
        self::assertSame($rows[0]['Остаток'],$totals[0]['На конец']);
        self::assertSame('147.70',$totals[0]['Расход']);
        self::assertSame('750.00',$this->table(['view'=>'statement','account'=>'reserve','layout'=>'summary'])[0]['На конец']);
        $group=$this->table(['layout'=>'visual','ref'=>'food']);
        self::assertSame(['−15,60 €'],array_column($group,'Движение'));
        $summary=$this->table(['layout'=>'summary','kind'=>'transfer','account'=>'cash','asset'=>'eur','min'=>'2000'])[0];
        self::assertSame('€',$summary['Валюта платежа']);
        self::assertSame(['Мои счета / Наличные','Перевод','20,00 €'],[$summary['Счёт'],$summary['Вид операции'],$summary['Сумма от']]);
        self::assertSame(['0.00','30.00','0.00'],[$summary['Переведено'],$summary['Получено переводом'],$summary['Доходы']]);
    }

    public function testFeePrecisionAndUntrustedText(): void
    {
        $q=['from'=>'2020-02-29','to'=>'2020-02-29','target'=>'eur'];
        $line=['when'=>'2020-02-29 16:23:05','kind'=>'transfer','tags'=>['t2']];
        $note="=1+2, \"текст\"; ещё\nодна строка";
        (new Editor($this->db,self::ZONE))->run('save',['request'=>'11223344-aaaa-bbbb-cccc-aabbccddeeff','lines'=>[
            ['account'=>'bank','asset'=>'eur','minor'=>'-1000']+$line,
            ['account'=>'cash','asset'=>'usd','minor'=>'1100']+$line,
            ['kind'=>'expense','account'=>'coins','ref'=>'fee','asset'=>'btc','minor'=>'-123456789123456789','note'=>$note]+$line,
        ]]);
        $row=$this->table($q+['layout'=>'visual'])[0];
        self::assertSame('−10,00 € → 11,00 $',$row['Движение']);
        self::assertStringContainsString('−1234567891,23456789 ₿',$row['Комиссия']);
        $q+=['account'=>'coins','layout'=>'analysis'];
        $csv=$this->table($q)[0];
        self::assertSame("'".$note,$csv['Комментарий']);
        self::assertSame('-1234567891.23456789',$csv['Сумма']);
        self::assertSame('-123456789123456789',$csv['Сумма в минимальных единицах']);
        foreach (['xlsx','ods'] as $format) {
            $r=$this->table($q+compact('format')+['view'=>'statement'])[0];
            self::assertSame($note,$r['Комментарий']);
            self::assertSame('Комиссия',$r['Вид операции']);
            self::assertSame('-1234567891.23456789',$r['Сумма']);
            self::assertSame('2020-02-29 16:23:05',$r['Дата и время']->format('Y-m-d H:i:s'));
            self::assertSame($csv['Автор'],$r['Автор']);
        }
    }

    public function testDuplicateCurrencyCodesAndMissingQuotes(): void
    {
        $q=['from'=>'2020-02-29','to'=>'2020-02-29','target'=>'eur'];
        (new Editor($this->db,self::ZONE))->run('save',['request'=>'11223344-aaaa-bbbb-cccc-aabbccddeeff','lines'=>[
            ['when'=>'2020-02-29 10:30:00','kind'=>'expense','account'=>'bank','ref'=>'food','asset'=>'gel','minor'=>'-851'],
        ]]);
        $detail=$this->table($q)[0];
        self::assertSame('лари',$detail['Валюта']);
        self::assertSame('',$detail['Оценка']);
        self::assertSame('',$this->table($q+['layout'=>'visual'])[0]['Оценка']);
        $analysis=$this->table($q+['layout'=>'analysis'])[0];
        self::assertSame(['лари','gel','8.51'],[$analysis['Валюта'],$analysis['ID валюты'],$analysis['Списано']]);
        $summary=$this->table($q+['layout'=>'summary']);
        self::assertSame(['8.51',''],array_column($summary,'Расходы'));
        self::assertSame('',$summary[1]['Доходы минус расходы']);
        $report=$this->table($q+['view'=>'report','layout'=>'visual','step'=>'day']);
        self::assertSame('',$report[0]['2020-02-29']);
        self::assertSame('2020-02-29 · лари',$report[0]['Без курса']);
    }

    public function testReportPeriodsAndDirectPostings(): void
    {
        $edit=new Editor($this->db,self::ZONE);
        foreach ([['01-31','food','-1000'],['03-01','milk','-625'],['03-10','wage','5000']] as $i=>[$day,$ref,$minor]) {
            $edit->run('save',['request'=>'11223344-aaaa-bbbb-cccc-aabbccddeef'.$i,'lines'=>[[
                'when'=>'2020-'.$day.' 16:00:00','account'=>'bank','asset'=>'eur','kind'=>$minor<0?'expense':'income',
                'ref'=>$ref,'minor'=>$minor,'tags'=>$ref==='milk'?['t1','t2']:[],
            ]]]);
        }
        $q=['view'=>'report','from'=>'2020-01-20','to'=>'2020-03-12','target'=>'eur','step'=>'month'];
        $this->db->executeStatement("UPDATE books SET exception_tags=ARRAY['t1','t2']");
        self::assertSame(10.0,(float)$this->table($q+['layout'=>'visual','exceptions'=>'exclude'])[0]['Итого']);
        self::assertSame(6.25,(float)$this->table($q+['layout'=>'visual','exceptions'=>'only'])[0]['Итого']);
        foreach (['csv','xlsx','ods'] as $format) {
            $query=compact('format')+$q;
            $visual=$this->table($query+['layout'=>'visual']);
            $numbers=static fn($row)=>array_map(static fn($col)=>(float)$row[$col],
                ['Итого','2020-01','2020-02','2020-03']);
            self::assertSame([16.25,10.0,0.0,6.25],$numbers($visual[0]));
            self::assertSame([$q['from'],$q['to']],[$visual[0]['С'],$visual[0]['По']]);
            self::assertSame($numbers($visual[0]),$numbers($visual[1]));
            self::assertStringContainsString('Продукты · напрямую',$visual[2]['Статья']);
            self::assertSame([10.0,10.0,0.0,0.0],$numbers($visual[2]));
            self::assertStringContainsString('Молоко',$visual[3]['Статья']);
            self::assertSame([6.25,0.0,0.0,6.25],$numbers($visual[3]));
            self::assertSame([0,1,2,2,0,1,0],array_map('intval',array_column($visual,'Уровень')));
            $summary=$this->table($query+['layout'=>'summary']);
            self::assertSame(['2020-01','2020-02','2020-03','Итого'],array_column($summary,'Период'));
            self::assertSame(['2020-01-20','2020-02-29','2020-03-12'],[$summary[0]['С'],$summary[1]['По'],$summary[2]['По']]);
            self::assertSame(33.75,(float)$summary[3]['Разница']);
            $detail=$this->table($query+['layout'=>'detail']);
            self::assertContains('Продукты / Молоко',array_column($detail,'Статья'));
            $analysis=$this->table($query+['layout'=>'analysis']);
            self::assertCount(3,$analysis);
            self::assertSame('€',$analysis[0]['Валюта']);
            $milk=array_column($analysis,null,'ID статьи')['milk'];
            self::assertSame(['2020-03','Продукты','Молоко'],[$milk['Период'],$milk['Статья · уровень 1'],$milk['Статья · уровень 2']]);
        }
        $accounts=$this->table($q+['byAccount'=>true,'layout'=>'visual']);
        self::assertStringContainsString('Мои счета',$accounts[1]['Счёт']);
        self::assertStringContainsString('Основная карта',$accounts[2]['Счёт']);
        $annual=$this->table(['from'=>'1900-01-01','step'=>'year','layout'=>'visual','format'=>'xlsx']+$q);
        self::assertArrayNotHasKey(1900,$annual[0]);
        self::assertSame(16.25,$annual[0][2020]);
    }

    public function testBalanceFilesMatchOriginalCurrenciesAndConvertedDebt(): void
    {
        $q=['view'=>'balances','from'=>'2020-02-29','to'=>'2020-02-29','accounts'=>['cash','bank','friend']];
        self::assertSame(['€','$'],array_column($this->table($q+['layout'=>'summary']),'Валюта'));
        foreach (['csv','xlsx','ods'] as $format) {
            $raw=$this->table($q+compact('format')+['layout'=>'visual']);
            self::assertSame(['Счёт','€','$','Итого в €'],array_keys($raw[0]));
            self::assertSame(['Мои счета / Наличные','Мои счета / Основная карта','Иван','Итого'],array_column($raw,'Счёт'));
            self::assertSame([124.50,2340.00,45.50,2510.00],array_map('floatval',array_column($raw,'€')));
            self::assertSame(['',''],[(string)$raw[0]['$'],(string)$raw[1]['$']]);
            self::assertSame([-60.30,-60.30],[(float)$raw[2]['$'],(float)$raw[3]['$']]);
            $query=$q+compact('format')+['target'=>'eur'];
            $summary=$this->table($query+['layout'=>'summary']);
            self::assertSame(2455.18,(float)$summary[0]['Остаток']);
            self::assertSame(3,(int)$summary[0]['Счетов в выборке']);
            $visual=$this->table($query+['layout'=>'visual']);
            self::assertSame(['Счёт','Итого в €'],array_keys($visual[0]));
            self::assertSame(array_column($raw,'Счёт'),array_column($visual,'Счёт'));
            self::assertSame(array_column($raw,'Итого в €'),array_column($visual,'Итого в €'));
            self::assertSame(-9.32,(float)$visual[2]['Итого в €']);
            self::assertSame($summary[0]['Остаток'],$visual[3]['Итого в €']);
            $detail=$this->table($query);
            self::assertSame(['€','€','€','$'],array_column($detail,'Валюта'));
            self::assertSame(-54.82,(float)$detail[3]['В итог']);
            $analysis=$this->table($query+['layout'=>'analysis']);
            self::assertSame(['$','€'],[$analysis[3]['Валюта'],$analysis[3]['Валюта итога']]);
            self::assertSame(['cash','bank','friend','friend'],array_column($analysis,'ID счёта'));
            self::assertSame('Мои счета',$analysis[0]['Папка счёта']);
            self::assertSame(-6030,(int)$analysis[3]['Остаток в минимальных единицах']);
        }
        $rounded=$this->table(['from'=>'2016-01-02','to'=>'2016-01-02','accounts'=>['cash','joint1'],
            'layout'=>'summary','target'=>'usd']+$q);
        self::assertSame('512.51',$rounded[0]['Остаток']);
    }

    public function testBalanceReconciliationUsesLocalTimeAndArchiveFollowsLayout(): void
    {
        $this->db->executeStatement("UPDATE objects SET through='2020-06-30T22:15:48Z' WHERE id='cash'");
        $this->db->executeStatement("UPDATE objects SET through='2020-12-31T23:59:58Z' WHERE id='bank'");
        $q=['view'=>'balances','from'=>'2021-01-01','to'=>'2021-01-01','accounts'=>['cash','bank','friend']];
        foreach (['csv','ods','xlsx'] as $format) {
            foreach (['detail','analysis'] as $layout) {
                $rows=$this->table($q+compact('format','layout'));
                self::assertSame($layout==='analysis',isset($rows[0]['Архив']));
                foreach (['2020-07-01 00:15:48','2021-01-01 00:59:58'] as $i=>$expected) {
                    $value=$rows[$i]['Сверено по'];
                    self::assertSame($expected,$format==='csv'?$value:$value->format('Y-m-d H:i:s'));
                }
                self::assertSame('',(string)$rows[2]['Сверено по']);
            }
        }
        $this->db->executeStatement("UPDATE objects SET hidden=true WHERE id='family'");
        $archived=$this->table($q+['archive'=>true]);
        self::assertSame(['Да','Да','Нет','Нет'],array_column($archived,'Архив'));
    }

    public function testBalancesWithMissingPricesAndNoMovements(): void
    {
        $q=['view'=>'balances','from'=>'2016-01-01','to'=>'2016-01-01','accounts'=>['cash','friend'],'target'=>'eur'];
        foreach (['csv','ods','xlsx'] as $format) {
            $rows=$this->table($q+compact('format')+['layout'=>'visual']);
            self::assertSame('',(string)$rows[1]['Итого в €']);
            self::assertSame(124.50,(float)$rows[0]['Итого в €']);
            self::assertSame($rows[0]['Итого в €'],$rows[2]['Итого в €']);
            self::assertSame('Итого · пересчёт частичный',$rows[2]['Счёт']);
            $missing=$this->table(['accounts'=>['friend'],'layout'=>'summary']+compact('format')+$q);
            self::assertSame(['Остаток','Валюта','Счетов в выборке','На дату'],array_keys($missing[0]));
            self::assertSame('',(string)$missing[0]['Остаток']);
        }
        $raw=$this->table(['target'=>'','layout'=>'visual']+$q);
        self::assertSame(['Итого · пересчёт частичный','170.00','-60.30','124.50'],array_values($raw[2]));
        $detail=$this->table($q);
        self::assertSame('$',$detail[1]['Без курса']);
        self::assertSame(['124.50','',''],array_column($detail,'В итог'));
        self::assertSame(['124.50','45.50','-60.30'],array_column($detail,'Остаток'));
        $this->db->executeStatement("INSERT INTO objects(book,id,kind,name,parent) VALUES('personal','empty','account','Пустой','family')");
        $empty=['accounts'=>['empty'],'layout'=>'visual','zeros'=>true]+$q;
        self::assertSame(['0.00','0.00'],array_column($this->table($empty),'Итого в €'));
        self::assertSame($this->table($empty),$this->table(['target'=>'']+$empty));
    }

    public function testOnlyZeroBalancesInArchivedCurrenciesNeedBothSwitches(): void
    {
        $edit=new Editor($this->db,self::ZONE);
        $q=['view'=>'balances','from'=>'2020-02-29','to'=>'2020-02-29','accounts'=>['bank'],'layout'=>'summary','zeros'=>true];
        foreach (['-1234','1234'] as $i=>$amount) {
            $edit->run('save',['request'=>'11223344-aaaa-bbbb-cccc-aabbccddeef'.$i,'lines'=>[[
                'when'=>'2020-02-29 10:30:00','account'=>'bank','asset'=>'gel2','minor'=>$amount,
                'kind'=>$i?'income':'expense','ref'=>$i?'wage':'food',
            ]]]);
            self::assertSame($i?['€']:['€','лр'],array_column($this->table($q),'Валюта'));
            self::assertSame($i?'2340.00':'',$this->table($q+['target'=>'eur'])[0]['Остаток']);
            $matrix=$this->table(['layout'=>'visual']+$q);
            self::assertSame($i?null:'-12.34',$matrix[0]['лр']??null);
            self::assertSame($i?'2340.00':'',$matrix[1]['Итого в €']);
            $all=$this->table($q+['archive'=>true]);
            self::assertSame(['€','лр'],array_column($all,'Валюта'));
            self::assertSame($i?'0.00':'-12.34',$all[1]['Остаток']);
        }
        self::assertSame('0.00',$this->table(['layout'=>'visual','archive'=>true]+$q)[0]['лр']);
        self::assertSame(['€'],array_column($this->table(['archive'=>true,'zeros'=>false]+$q),'Валюта'));
    }

    public function testMatrixKeepsSeparateColumnsForIdenticallyNamedCurrencies(): void
    {
        $this->db->executeStatement("UPDATE assets SET name='лари' WHERE id='gel2'");
        (new Editor($this->db,self::ZONE))->run('save',['request'=>'11223344-aaaa-bbbb-cccc-aabbccddeeff','lines'=>[
            ['when'=>'2020-02-29 10:30:00','kind'=>'expense','account'=>'bank','ref'=>'food','asset'=>'gel','minor'=>'-851'],
            ['when'=>'2020-02-29 10:30:00','kind'=>'expense','account'=>'bank','ref'=>'food','asset'=>'gel2','minor'=>'-120'],
        ]]);
        $rows=$this->table(['view'=>'balances','layout'=>'visual','accounts'=>['bank'],'from'=>'2020-02-29','to'=>'2020-02-29']);
        self::assertSame(['-8.51','-1.20'],[$rows[0]['лари'],$rows[0]['лари (2)']]);
    }

    public function testRejectsInvalidBalanceSelection(): void
    {
        foreach ([[],['secret'],['family'],['cash','cash'],['bank',[]]] as $accounts) {
            try {
                $this->table(['view'=>'balances','accounts'=>$accounts]);
                self::fail('Ожидалась ошибка');
            } catch (Problem $e) {
                self::assertSame(422,$e->getCode());
            }
        }
    }

    public function testRejectsStaleOrEmptyExports(): void
    {
        foreach ([[['revision'=>-1],409],[['target'=>'eur','snapshot'=>'old'],409],[['text'=>'нет совпадений'],422],
            [['view'=>'balances','layout'=>'visual','accounts'=>['cash'],'snapshot'=>'old'],409],
            [['format'=>'zip'],422],[['view'=>'other'],422],[['layout'=>'all'],422]] as [$q,$code]) {
            try {
                $this->table($q);
                self::fail('Ожидалась ошибка');
            } catch (Problem $e) {
                self::assertSame($code,$e->getCode());
            }
        }
    }
}

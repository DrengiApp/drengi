<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Database,Editor,Problem,Reports,TableExport};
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
        $file=(new TableExport($this->db,self::ZONE,$q))->download();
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
            while (($r=fgetcsv($tmp,0,';','"',''))!==false) $rows[]=$r;
        } else {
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

    public function testMatchedAmountsAndRunningBalancesAcrossPages(): void
    {
        $all=$this->table(['from'=>'1900-01-01','layout'=>'analysis','offset'=>120,'asc'=>true,'account'=>'bank']);
        self::assertCount(390,$all);
        self::assertSame(['s360','i360'],array_slice(array_column($all,'ID операции'),0,2));
        self::assertSame('transfer1',array_last($all)['ID операции']);
        $filtered=$this->table(['layout'=>'analysis','text'=>'губки','target'=>'eur']);
        self::assertSame(['-5,10'],array_column($filtered,'Оценка'));
        $statement=['view'=>'statement','account'=>'bank','asset'=>'eur','text'=>'губки','target'=>'eur'];
        $match=$this->table($statement);
        self::assertCount(1,$match);
        $rows=$this->table(['text'=>'']+$statement);
        self::assertSame($rows[1]['Остаток'],$match[0]['Остаток']);
        $totals=$this->table(['layout'=>'summary','text'=>'нет совпадений']+$statement);
        self::assertSame($rows[0]['Остаток'],$totals[0]['На конец']);
        self::assertSame('147,70',$totals[0]['Расход']);
        self::assertSame('750,00',$this->table(['view'=>'statement','account'=>'reserve','layout'=>'summary'])[0]['На конец']);
        $group=$this->table(['layout'=>'visual','ref'=>'food']);
        self::assertSame(['−15,60 EUR'],array_column($group,'Движение'));
        $summary=$this->table(['layout'=>'summary','kind'=>'transfer','account'=>'cash','asset'=>'eur','min'=>'2000'])[0];
        self::assertSame(['Мои счета / Наличные','Перевод','20,00 EUR'],[$summary['Счёт'],$summary['Вид операции'],$summary['Сумма от']]);
        self::assertSame(['0,00','30,00','0,00'],[$summary['Переведено'],$summary['Получено переводом'],$summary['Доходы']]);
    }

    public function testFeePrecisionAndUntrustedText(): void
    {
        $q=['from'=>'2020-02-29','to'=>'2020-02-29','target'=>'eur'];
        $line=['when'=>'2020-02-29 16:23:05','kind'=>'transfer','tags'=>['t2']];
        $note='=1+2; "текст"';
        (new Editor($this->db,self::ZONE))->run('save',['request'=>'11223344-aaaa-bbbb-cccc-aabbccddeeff','lines'=>[
            ['account'=>'bank','asset'=>'eur','minor'=>'-1000']+$line,
            ['account'=>'cash','asset'=>'usd','minor'=>'1100']+$line,
            ['kind'=>'expense','account'=>'coins','ref'=>'fee','asset'=>'btc','minor'=>'-123456789123456789','note'=>$note]+$line,
        ]]);
        $row=$this->table($q+['layout'=>'visual'])[0];
        self::assertSame('−10,00 EUR → 11,00 USD',$row['Движение']);
        self::assertStringContainsString('−1234567891,23456789 BTC',$row['Комиссия']);
        $q+=['account'=>'coins','layout'=>'analysis'];
        $csv=$this->table($q)[0];
        self::assertSame("'".$note,$csv['Комментарий']);
        self::assertSame('-123456789123456789',$csv['Сумма в минимальных единицах']);
        foreach (['xlsx','ods'] as $format) {
            $r=$this->table($q+compact('format')+['view'=>'statement'])[0];
            self::assertSame($note,$r['Комментарий']);
            self::assertSame('Комиссия',$r['Вид операции']);
            self::assertSame('-1234567891.23456789',$r['Сумма']);
            self::assertSame('2020-02-29T15:23:05Z',$r['Момент UTC']);
        }
    }

    public function testDuplicateCurrencyCodesAndMissingQuotes(): void
    {
        $q=['from'=>'2020-02-29','to'=>'2020-02-29','target'=>'eur'];
        (new Editor($this->db,self::ZONE))->run('save',['request'=>'11223344-aaaa-bbbb-cccc-aabbccddeeff','lines'=>[
            ['when'=>'2020-02-29 10:30:00','kind'=>'expense','account'=>'bank','ref'=>'food','asset'=>'gel','minor'=>'-851'],
        ]]);
        $detail=$this->table($q)[0];
        self::assertSame('GEL · лари',$detail['Валюта']);
        self::assertSame('Нет курса',$detail['Оценка']);
        $analysis=$this->table($q+['layout'=>'analysis'])[0];
        self::assertSame(['GEL','gel','8,51'],[$analysis['Валюта'],$analysis['ID валюты'],$analysis['Списано']]);
        $summary=$this->table($q+['layout'=>'summary']);
        self::assertSame(['8,51','Нет курса'],array_column($summary,'Расходы'));
        self::assertSame('Нет курса',$summary[1]['Доходы минус расходы']);
    }

    public function testRejectsStaleOrEmptyExports(): void
    {
        foreach ([[['revision'=>-1],409],[['target'=>'eur','snapshot'=>'old'],409],[['text'=>'нет совпадений'],422],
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

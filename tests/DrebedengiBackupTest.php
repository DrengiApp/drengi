<?php
declare(strict_types=1);

use Drengi\{BookData, DrebedengiBackup, DrebedengiSnapshot, Problem, SnapshotFixture};
use PHPUnit\Framework\TestCase;

require_once __DIR__.'/SnapshotFixture.php';

final class DrebedengiBackupTest extends TestCase
{
    private const HEADER = <<<'CSV'
        [currency]
        1;Евро;1;EUR;t;f;t;f;1
        2;Монета;1;COIN;f;f;f;t;100000
        [objects]
        11;15;4;Карта;2;t;f;f;3;41;t
        12;-3;4;Наличные;;f;f;f;4;;f
        13;-1;3;Еда;;f;t;f;1;;f
        14;-1;2;Работа;;f;f;f;2;;f
        15;-1;9;Банк;;f;f;f;1;;f
        [records]
        CSV;

    private function sink(): BookData
    {
        return new class extends BookData {
            public array $received = [];
            public function __construct() {}
            public function add(string $table, array $row): void
            {
                $this->received[$table][] = $row;
            }
            public function source(string $section,string $key,array $fields): void
            {
                $this->received['source'][$section][$key] = $fields;
            }
        };
    }

    private function read(string $records): array
    {
        $sink = $this->sink();
        $stream = fopen('php://memory', 'w+');
        fwrite($stream, "\xEF\xBB\xBF".self::HEADER."\n".$records);
        rewind($stream);
        try {
            $warnings = DrebedengiBackup::read($stream, $sink, 'Europe/Berlin');
        } finally {
            fclose($stream);
        }
        self::assertNotEmpty($warnings);
        return $sink->received + compact('warnings');
    }

    public function testOpeningBalancesGroupsTagsAndAuthors(): void
    {
        $data = $this->read(<<<'CSV'
            250;1;-1;11;2001-01-01 00:00:00;;;
            250;1;-1;11;2001-01-01 00:00:00;;;
            -100;1;13;12;2024-02-29 10:10:01;"Хлеб; [Дом] [дом]";2;48
            -500;2;13;12;2024-02-29 10:10:01;Сыр [ДОМ];2;48
            9007199254740993;2;14;11;2024-07-01 11:10:02;Выплата;3;
            CSV);
        self::assertSame([2,7], array_column($data['assets'], 'scale'));
        $objects = array_column($data['objects'], null, 'id');
        self::assertSame('15', $objects['11']['parent']);
        self::assertTrue($objects['12']['excluded']);
        self::assertTrue($objects['13']['hidden']);
        self::assertSame('author', $objects['drebu2']['kind']);
        self::assertSame('Из импорта 1', $objects['drebu2']['name']);
        self::assertArrayNotHasKey('book_members', $data);
        self::assertSame(['id'=>'2'], $data['source']['authors']['drebu2']);
        self::assertArrayNotHasKey('icon', $objects['11']);
        self::assertSame('41', $data['source']['objects']['11']['icon_id']);
        self::assertSame('2', $data['source']['objects']['11']['owner_id']);
        self::assertSame(1, $data['source']['objects']['11']['credit_card']);
        self::assertSame(1, $data['source']['objects']['11']['auto_hide']);
        self::assertSame(1, $data['source']['currencies']['2']['investing']);
        self::assertSame(100000, $data['source']['currencies']['2']['ratio']);
        self::assertStringContainsString('истории правок', implode(' ', $data['warnings']));
        $rows = $data['entries'];
        self::assertSame(['opening','opening','expense','expense','income'], array_column($rows, 'kind'));
        self::assertNotSame($rows[0]['op'], $rows[1]['op']);
        self::assertSame($rows[2]['op'], $rows[3]['op']);
        self::assertSame('Хлеб; [Дом] [Дом]', $rows[2]['note']);
        self::assertSame(['Хлеб; ',$rows[2]['tags'][0],' ',$rows[2]['tags'][0],''],$rows[2]['mentions']['parts']);
        self::assertCount(1, $rows[2]['tags']);
        self::assertSame($rows[2]['tags'], $rows[3]['tags']);
        self::assertSame('Дом', $objects[$rows[2]['tags'][0]]['name']);
        self::assertSame('9007199254740993', $rows[4]['minor']);
        self::assertSame('2024-07-01T11:10:02+02:00', $rows[4]['moment']);
    }

    public function testSnapshotKeepsSourceMetadataAndReportsMissingTables(): void
    {
        $file = tmpfile();
        $path = stream_get_meta_data($file)['uri'];
        SnapshotFixture::create($path);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($path));
        try {
            $sink = $this->sink();
            DrebedengiSnapshot::read($zip,'sample/',$sink,'Europe/Berlin');
            $objects = array_column($sink->received['objects'],null,'id');
            $source = $sink->received['source'];
            self::assertTrue($objects['9']['hidden']);
            self::assertFalse($objects['10']['hidden']);
            self::assertSame(1,$source['objects']['10']['hidden_in_tree']);
            self::assertSame('41',$objects['10']['icon']);
            self::assertSame('Виртуальная карта',$objects['10']['description']);
            self::assertSame('',$objects['20']['description']);
            self::assertSame(['41','42'],array_column($sink->received['icons'],'id'));
            self::assertCount(2,array_filter($objects,static fn($row)=>$row['kind']==='author'));
            self::assertSame('Из импорта 1',$objects['srcu7']['name']);
            self::assertSame('Из импорта 2',$objects['srcm1']['name']);
            self::assertSame('author@example.test',$source['authors']['srcu7']['email']);
            self::assertSame('member@example.test',$source['members']['srcm1']['email']);
            self::assertSame('Читатель',$source['members']['srcm1']['role']);
            self::assertArrayNotHasKey('member_json',$source['authors']['srcu7']);
            self::assertArrayNotHasKey('controls_json',$source['reference_cards']['30']);
            self::assertSame('Кофе',$source['reference_cards']['30']['hints']);
            self::assertSame('102',$source['changes']['501']['object_id']);
            self::assertSame('2024-01-03T09:00:00Z',$source['web_history']['0']['observed_utc']);
            self::assertArrayNotHasKey('history',$sink->received);
            self::assertArrayNotHasKey('book_members',$sink->received);

            $zip->deleteName('sample/data/jsonl/web_history.jsonl');
            $zip->close();
            self::assertTrue($zip->open($path));
            $warnings = DrebedengiSnapshot::read($zip,'sample/',$this->sink(),'Europe/Berlin');
            self::assertStringContainsString('нет истории из веб-интерфейса',implode(' ',$warnings));

            $changes = 'sample/data/jsonl/changes.jsonl';
            $zip->addFromString($changes,str_replace('501','502',$zip->getFromName($changes)));
            $zip->close();
            self::assertTrue($zip->open($path));
            $this->expectException(Problem::class);
            $this->expectExceptionMessage('контрольная сумма или число строк в changes');
            DrebedengiSnapshot::read($zip,'sample/',$this->sink(),'Europe/Berlin');
        } finally {
            $zip->close();
            fclose($file);
        }
    }

    public function testInterleavedAndRepeatedPairs(): void
    {
        $rows = $this->read(<<<'CSV'
            100;1;11;12;2024-02-29 10:10:00;Зачисление;1;
            -250;1;11;11;2024-02-29 10:10:00;;1;
            -100;1;12;11;2024-02-29 10:10:00;Списание;1;
            -100;1;12;11;2024-02-29 10:10:00;Списание;1;
            20000000;2;11;11;2024-02-29 10:10:00;;1;
            100;1;11;12;2024-02-29 10:10:00;Зачисление;1;
            CSV)['entries'];
        self::assertCount(6, $rows);
        self::assertCount(3, array_unique(array_column($rows, 'op')));
        foreach (array_chunk($rows, 2) as [$debit,$credit]) {
            self::assertSame($debit['op'], $credit['op']);
            self::assertStringStartsWith('-', $debit['minor']);
            self::assertSame($debit['kind'], $credit['kind']);
            if ($debit['kind'] === 'transfer') {
                self::assertSame('11', $debit['account']);
                self::assertSame('12', $credit['account']);
                self::assertSame('Зачисление', $credit['note']);
            } else {
                self::assertSame('exchange', $debit['kind']);
                self::assertSame('20000000', $credit['minor']);
            }
        }
    }

    public function testConsecutiveCreditDebitBlocksAtOneTimeKeepTheirOwnLegs(): void
    {
        $data = $this->read(<<<'CSV'
            50000;2;11;11;2024-02-29 10:10:00;;1;
            -250;1;11;11;2024-02-29 10:10:00;;1;
            20000;2;11;11;2024-02-29 10:10:00;;1;
            -100;1;11;11;2024-02-29 10:10:00;;1;
            100;1;11;12;2024-02-29 10:10:00;Первый;1;
            -100;1;12;11;2024-02-29 10:10:00;Первый;1;
            100;1;11;12;2024-02-29 10:10:00;Второй;1;
            -100;1;12;11;2024-02-29 10:10:00;Второй;1;
            CSV);
        $rows = $data['entries'];
        self::assertSame(['p12','p12','p14','p14','p16','p16','p18','p18'],array_column($rows,'op'));
        self::assertSame(['-250','50000','-100','20000','-100','100','-100','100'],array_column($rows,'minor'));
        self::assertSame(['','','','','Первый','Первый','Второй','Второй'],array_column($rows,'note'));
        self::assertStringContainsString('соседним строкам',implode(' ',$data['warnings']));
    }

    public function testRepeatedExchangesRequireEveryBlockToMatch(): void
    {
        foreach ([
            "50000;2;11;11;2024-02-29 10:10:00;;1;\n-250;1;11;11;2024-02-29 10:10:00;Чужой;1;",
            "50000;2;11;11;2024-02-29 10:10:00;;1;\n-50;1;13;11;2024-02-29 10:10:00;;1;\n-250;1;11;11;2024-02-29 10:10:00;;1;",
            "50000;2;11;11;2024-02-29 10:10:00;;1;\n10000;2;11;11;2024-02-29 10:10:00;;1;",
        ] as $first) {
            try {
                $this->read($first."\n20000;2;11;11;2024-02-29 10:10:00;;1;\n-100;1;11;11;2024-02-29 10:10:00;;1;");
                self::fail('Неоднозначные стороны обмена были объединены.');
            } catch (Problem $e) {
                self::assertStringContainsString('Несколько вариантов',$e->getMessage());
            }
        }
    }

    public function testQuotedCommentCanContainNewlinesAndSemicolons(): void
    {
        $rows = $this->read(<<<'CSV'
            -10;1;13;12;2024-02-29 10:10:00;"Хлеб; ""Город""
            [Дом]";2;
            CSV)['entries'];
        self::assertSame("Хлеб; \"Город\"\n[Дом]", $rows[0]['note']);
        self::assertCount(1, $rows[0]['tags']);
    }

    public function testInvalidRecordsReportTheirLine(): void
    {
        foreach ([
            '1;1;13;12;2024-02-29 10:10:00;;;',
            '-10;1;99;12;2024-02-29 10:10:00;;;',
            '-10;2;13;12;2024-02-30 10:10:00;;;',
            '-10;1;13;12;2024-10-27;;;',
            '-10;1;13;12;2024-10-27 25:30:00;;;',
            '-9223372036854775809;1;13;12;2024-02-29 10:10:00;;;',
            '-10;1;11;12;2024-02-29 10:10:00;;;',
            '-10;1;13;12;2024-02-29 10:10:00;"незакрытые кавычки;2;',
            '-10;1;13;12;2024-02-29 10:10:00;"'.str_repeat('x', 131072).'";2;',
            '[objects]',
        ] as $bad) {
            try {
                $this->read($bad);
                self::fail('Принята ошибочная строка.');
            } catch (Problem $e) {
                self::assertStringContainsString('Строка 11.', $e->getMessage());
            }
        }
    }

    public function testExplicitOffsetsSurviveZipImport(): void
    {
        $data=$this->read(<<<'CSV'
            -10;1;13;12;2024-01-01T00:20:10+04:00;;;
            -11;1;13;12;2024-01-01T00:20:10Z;;;
            -12;1;13;12;2024-01-01 00:20:10;;;
            CSV);
        self::assertSame(['2024-01-01T00:20:10+04:00','2024-01-01T00:20:10+00:00','2024-01-01T00:20:10+01:00'],
            array_column($data['entries'],'moment'));
    }

    public function testOpeningDateAndDstEdgeCasesKeepTheOriginalWallClock(): void
    {
        $data = $this->read(<<<'CSV'
            0;1;-1;11;2001-01-01;;;
            -10;1;13;12;2024-10-27 02:30:00;;;
            -11;1;13;12;2024-03-31 02:30:00;;;
            CSV);
        self::assertSame(['2001-01-01 00:00:00','2024-10-27 02:30:00','2024-03-31 02:30:00'],
            array_column($data['entries'], 'wall'));
        self::assertStringNotContainsString('начальных остатков', implode(' ', $data['warnings']));
        self::assertStringContainsString('перевод часов', implode(' ', $data['warnings']));
    }

    public function testAmbiguousExchangeIsRejected(): void
    {
        $this->expectException(Problem::class);
        $this->expectExceptionMessage('Строка 13. Несколько вариантов');
        $this->read(<<<'CSV'
            -250;1;11;11;2024-02-29 10:10:00;;1;
            50000;2;11;11;2024-02-29 10:10:00;;1;
            -100;1;11;11;2024-02-29 10:10:00;;1;
            20000;2;11;11;2024-02-29 10:10:00;;1;
            CSV);
    }
}

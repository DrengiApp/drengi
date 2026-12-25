<?php
declare(strict_types=1);

use Drengi\{Problem,ReceiptAmounts,ReceiptDocument,ReceiptME};
use PHPUnit\Framework\TestCase;

final class ReceiptTest extends TestCase
{
    private const LINK = 'https://mapr.tax.gov.me/ic/#/verify?iic=abcdef0123456789abcdef0123456789'
        .'&tin=00000000&crtd=2026-03-01T13:10:25+01:00&prc=72.00';

    public function testFiscalLinkAndItemTotals(): void
    {
        $qr = ReceiptME::read(self::LINK);
        self::assertSame($qr,ReceiptME::read(str_replace('+','%2B',self::LINK)));
        self::assertSame($qr,ReceiptME::read(str_replace('+','%20',self::LINK)));
        self::assertSame($qr,ReceiptME::read(str_replace('verify?','verify/?',self::LINK)));
        self::assertNull(ReceiptME::read(str_replace('+','%20%20',self::LINK)));
        self::assertNull(ReceiptME::read(str_replace('verify?','verify/other?',self::LINK)));
        self::assertSame('ME:00000000:ABCDEF0123456789ABCDEF0123456789',$qr['fiscal']);
        self::assertSame('72',$qr['total']);
        self::assertSame('2026-03-01T13:10:25+01:00',$qr['query']['dateTimeCreated']);
        foreach (['http://','https://user@','https://example.com/','https://mapr.tax.gov.me.evil/'] as $prefix) {
            self::assertNull(ReceiptME::read(str_replace('https://',$prefix,self::LINK)));
        }
        self::assertNull(ReceiptME::read(self::LINK.'&tin=11111111'));
        self::assertNull(ReceiptME::read(str_replace('03-01','02-31',self::LINK)));
        $response = ['issuerTaxNumber'=>'00000000','iic'=>strtoupper($qr['query']['iic']),
            'totalPriceToPay'=>72,'totalPrice'=>100,'seller'=>['name'=>'Demo'],
            'paymentMethod'=>[['typeCode'=>'BANKNOTE','amount'=>72]],
            'items'=>[['name'=>'Banane','unit'=>'kg','quantity'=>1.7,'priceAfterVat'=>72,'rebate'=>28]]];
        $document = ReceiptME::document($qr,$response);
        self::assertSame('CASH',$document['payments'][0]['method']);
        self::assertSame('72',$document['items'][0]['amount']);
        self::assertSame('Бананы, 1,7 кг',ReceiptAmounts::note('Бананы, ___ кг',$document['items'][0]['quantity']));
        self::assertSame('1,7',ReceiptAmounts::note('___','01,700'));
        $this->expectException(Problem::class);
        ReceiptME::document($qr,['issuerTaxNumber'=>'11111111']+$response);
    }

    public function testOptionalQuantityOmitsOnlyItsOwnGroupForOne(): void
    {
        $template = 'Чай (зелёный) 100 г(, ___ шт)';
        self::assertSame('Чай (зелёный) 100 г',ReceiptAmounts::note($template,'01,000'));
        self::assertSame('Чай (зелёный) 100 г, 2 шт',ReceiptAmounts::note($template,'2'));
        self::assertSame('Яблоки, 1 кг',ReceiptAmounts::note('Яблоки, ___ кг','1.0'));
        self::assertSame('Яблоки, 1,7 кг',ReceiptAmounts::note('Яблоки(, ___ кг)','1.70'));
        self::assertSame('Набор 1',ReceiptAmounts::note('Набор ___( × ___)( по ___ шт)','1'));
        $this->expectException(Problem::class);
        ReceiptAmounts::note($template,'');
    }

    public function testOnlyMatchingProductsWithKnownQuantitiesAndAmountsAreCombined(): void
    {
        $item = ['name'=>'Tea 100g','unit'=>'KOM','quantity'=>'1','amount'=>'0.123456789012345678'];
        $other = [['name'=>'Tea 200g'],['unit'=>'kg'],['quantity'=>''],['amount'=>''],['exclude'=>true]];
        $items = [$item,...array_map(fn($diff)=>$diff+$item,$other),['name'=>'  TEA  100g','unit'=>'шт','amount'=>'0.000000000000000001']+$item];
        $groups = ReceiptDocument::consolidate($items);
        self::assertSame('0.123456789012345679',$groups[0]['amount']);
        self::assertSame('2',$groups[0]['quantity']);
        self::assertSame(array_slice($items,1,-1),array_slice($groups,1));
        foreach ([['name'=>''],['quantity'=>''],['amount'=>''],['quantity'=>'0']] as $missing) {
            $rows = [$missing+$item,$missing+$item];
            self::assertSame($rows,ReceiptDocument::consolidate($rows));
        }
        $gift = ['amount'=>'0']+$item;
        self::assertSame(['0'],array_column(ReceiptDocument::consolidate([$gift,$gift]),'amount'));
    }

    public function testFiscalLimitAppliesToPrintedRowsBeforeConsolidation(): void
    {
        $qr = ReceiptME::read(self::LINK);
        $item = ['name'=>'Bag','quantity'=>1,'unit'=>'KOM','priceAfterVat'=>1];
        $this->expectException(Problem::class);
        ReceiptME::document($qr,['iic'=>$qr['query']['iic'],'issuerTaxNumber'=>'00000000','totalPrice'=>1001,
            'items'=>array_fill(0,1001,$item)]);
    }

    public function testCategoryPathsAndPackSizesAreIndependentOfPurchaseQuantity(): void
    {
        $items = [
            ['name'=>'TEA 100g','unit'=>'KOM','quantity'=>'1'],
            ['name'=>'Juice 1.5L','unit'=>'шт','quantity'=>'2'],
            ['name'=>'Apples','unit'=>'kg','quantity'=>'1'],
            ['name'=>'Rice 5KG','unit'=>'KOM','quantity'=>'1'],
            ['name'=>'Bag','unit'=>'KOM','quantity'=>'2'],
        ];
        $data = compact('items');
        $context = ['categories'=>['123'=>'Еда / Напитки','fruits'=>'Еда / Фрукты','one'=>'Другое','two'=>'Другое'],
            'unknown'=>array_map(fn($i)=>['row'=>$i],array_keys($items)),'hints'=>[]];
        $answer = ['suggestions'=>[
            ['row'=>0,'category'=>'Еда / Напитки','title'=>'Чай'],
            ['row'=>1,'category'=>'Еда / Напитки','title'=>'Сок 1,5 л'],
            ['row'=>2,'category'=>'Еда / Фрукты','title'=>'Яблоки'],
            ['row'=>3,'category'=>'Другое','title'=>'Рис 1 кг'],
            ['row'=>4,'category'=>'Несуществующая категория','title'=>'Пакет, ___ кг'],
        ]];
        $client = new Drengi\AiClient(Drengi\AiClient::DEFAULTS+['token'=>'test'],static fn()=>[
            'choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($answer)]]],
        ]);
        Drengi\ReceiptAi::suggest($client,$context,$data);
        self::assertSame(['123','123','fruits'],array_column($data['items'],'ref'));
        self::assertSame(['Чай 100 г(, ___ шт)','Сок 1,5 л(, ___ шт)','Яблоки, ___ кг','Rice 5KG(, ___ шт)'],
            array_column($data['items'],'template'));
        self::assertSame($items[4],$data['items'][4]);
    }

    public function testNetAndVatMustIndependentlyExplainTheFinalCent(): void
    {
        $qr = ReceiptME::read(str_replace('72.00','5.00',self::LINK));
        $raw = ['iic'=>$qr['query']['iic'],'issuerTaxNumber'=>'00000000','totalPrice'=>5,
            'totalPriceWithoutVAT'=>'4.79','totalVATAmount'=>'0.21','items'=>[
                ['name'=>'Rice','priceAfterVat'=>'1.604','priceBeforeVat'=>'1.503','vatAmount'=>'0.101'],
                ['name'=>'Soap','priceAfterVat'=>'2.608','priceBeforeVat'=>'2.503','vatAmount'=>'0.105'],
                ['name'=>'Bag','priceAfterVat'=>'0.78','priceBeforeVat'=>'0.78'],
            ]];
        $prices = static fn($response,$original=false)=>array_column(ReceiptME::document($qr,$response,$original)['items'],'amount');
        $printed = ['1.604','2.608','0.78'];
        self::assertSame(['1.61','2.61','0.78'],$prices($raw));
        self::assertSame($printed,$prices($raw,true));
        $repeated = $raw;
        foreach ([0,1] as $i) {
            $repeated['items'][$i] = ['name'=>'Rice','unit'=>'kg','quantity'=>'1']+$raw['items'][$i];
        }
        self::assertSame(['4.22','0.78'],$prices($repeated));
        self::assertSame($printed,$prices($repeated,true));
        self::assertSame($printed,$prices(['totalPriceWithoutVAT'=>'4.78','totalVATAmount'=>'0.22']+$raw));
        self::assertSame($printed,$prices(['totalPrice'=>5.01]+$raw));
        self::assertSame($printed,$prices(['currency'=>['code'=>'USD']]+$raw));
        $raw['items'][0]['vatAmount'] = '0.102';
        self::assertSame($printed,$prices($raw));
        unset($raw['items'][0]['vatAmount']);
        self::assertSame($printed,$prices($raw));
    }

    public function testQrOnTheLastOfThreePdfPagesIsReadInOrder(): void
    {
        $png = (new BaconQrCode\Writer(new BaconQrCode\Renderer\GDLibRenderer(600)))->writeString(self::LINK);
        ob_start();
        imagejpeg(imagecreatefromstring($png),null,95);
        $jpeg = ob_get_clean();
        $draw = 'q 200 0 0 200 50 50 cm /QR Do Q';
        $page = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] ';
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Count 3 /Kids [3 0 R 4 0 R 5 0 R] >>',
            $page.'>>',$page.'>>',
            $page.'/Resources << /XObject << /QR 7 0 R >> >> /Contents 6 0 R >>',
            '<< /Length '.strlen($draw)." >>\nstream\n".$draw."\nendstream",
            '<< /Type /XObject /Subtype /Image /Width 600 /Height 600 /ColorSpace /DeviceRGB /BitsPerComponent 8'
                .' /Filter /DCTDecode /Length '.strlen($jpeg)." >>\nstream\n".$jpeg."\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $xref = "xref\n0 8\n0000000000 65535 f \n";
        foreach ($objects as $i=>$object) {
            $xref .= sprintf("%010d 00000 n \n",strlen($pdf));
            $pdf .= ($i+1)." 0 obj\n".$object."\nendobj\n";
        }
        $pdf .= $xref."trailer\n<< /Size 8 /Root 1 0 R >>\nstartxref\n".strlen($pdf)."\n%%EOF\n";
        $pages = Drengi\ReceiptScan::pages([['mime'=>'application/pdf','content'=>$pdf]]);
        self::assertSame([[],[],[self::LINK]],array_column($pages,'codes'));
        self::assertSame('72',Drengi\ReceiptScan::fiscal('',$pages)['total']);
    }

    public function testMultiLineOverlapBlocksAnInferredTotalWithoutDroppingAnyProducts(): void
    {
        $items = [
            ['name'=>'Tea','amount'=>'1','page'=>1],
            ['name'=>'Milk','amount'=>'3.00','page'=>1],['name'=>'Bread','amount'=>'2','page'=>1],
            ['name'=>'MILK','amount'=>'3','page'=>2],['name'=>'Bread','amount'=>'2,00','page'=>2],
            ['name'=>'Bread','amount'=>'2','page'=>2],['name'=>'Cake','amount'=>'4','page'=>3],
        ];
        $items = array_map(fn($item)=>$item+['quantity'=>'1','unit'=>'шт'],$items);
        $reply = json_encode(['currency'=>'EUR','unpaid'=>false,'payments'=>[],'items'=>$items],JSON_THROW_ON_ERROR);
        $client = new Drengi\AiClient(Drengi\AiClient::DEFAULTS+['token'=>'test'],static fn()=>[
            'choices'=>[['finish_reason'=>'stop','message'=>['content'=>$reply]]],
        ]);
        $data = Drengi\ReceiptAi::read($client,'',['a','b','c']);
        self::assertTrue($data['conflict'] && $data['calculated']);
        self::assertCount(7,$data['items']);
        self::assertSame('17',$data['total']);
        self::assertSame([3,4],array_keys(array_filter($data['items'],fn($row)=>!empty($row['overlap']))));
    }

    public function testRepeatedRecognizedItemsKeepPagesAndDiscountEligibility(): void
    {
        $tea = ['name'=>'Tea','quantity'=>'1','unit'=>'pcs'];
        $items = [$tea+['amount'=>'0','page'=>1,'exclude'=>true],['name'=>'Soap','amount'=>'1','page'=>1],
            $tea+['amount'=>'2','page'=>2],$tea+['amount'=>'2','page'=>2,'exclude'=>true]];
        $reply = json_encode(['discount'=>'0.3','unpaid'=>false,'payments'=>[],'items'=>$items],JSON_THROW_ON_ERROR);
        $client = new Drengi\AiClient(Drengi\AiClient::DEFAULTS+['token'=>'test'],static fn()=>[
            'choices'=>[['finish_reason'=>'stop','message'=>['content'=>$reply]]],
        ]);
        $data = Drengi\ReceiptAi::read($client,'',['a','b']);
        self::assertSame('4.7',$data['total']);
        self::assertSame('2',$data['items'][0]['quantity']);
        self::assertSame([0,1,3],array_column($data['items'],'origin'));
        $edit = ReceiptDocument::edit($data+['zone'=>'UTC'],['items'=>$data['items']]);
        self::assertSame([1,2],$edit['items'][0]['pages']);
        self::assertSame(['180','90','200'],ReceiptAmounts::split($edit['items'],$data['total'],2,$data['discount']));
    }

    public function testRemovingOverlappingLineKeepsPageAndSuggestionOnItsProduct(): void
    {
        $data = ['zone'=>'UTC','items'=>[
            ['origin'=>0,'page'=>1,'name'=>'A'],['origin'=>1,'page'=>2,'name'=>'A'],
            ['origin'=>2,'page'=>2,'name'=>'B','ai'=>true],
        ]];
        $edited = ReceiptDocument::edit($data,['items'=>[$data['items'][0],['origin'=>2,'name'=>'B','page'=>1,'checked'=>true]]]);
        self::assertSame(2,$edited['items'][1]['page']);
        self::assertTrue($edited['items'][1]['ai']);
        self::assertTrue($edited['items'][1]['checked']);
    }

    public function testInvalidSourceMetadataCannotBeRestoredOrReusedInADraft(): void
    {
        foreach ([['items'=>[['page'=>0]]],['items'=>[['origin'=>0],['origin'=>0]]],['items'=>[['skip'=>'false']]],
            ['items'=>[['pages'=>[1,21]]]],['items'=>[['sourceLines'=>[1,'2']]]],
            ['fiscalItems'=>2],['qr'=>[]],['payments'=>null],['unpaid'=>'false']] as $invalid) {
            try {
                ReceiptDocument::check($invalid+['zone'=>'UTC','items'=>[]]);
                self::fail('Invalid receipt passed validation');
            } catch (Problem $failure) {
                self::assertNotSame('',$failure->getMessage());
            }
        }
    }

    public function testExactAmountsInBothCurrencies(): void
    {
        $rows = fn(...$amounts)=>array_map(fn($amount)=>compact('amount'),$amounts);
        self::assertSame(['1346','432','222'],ReceiptAmounts::split($rows('13.4567','4.3266','2.2167'),'20',2));
        self::assertSame(['9000','100','101'],ReceiptAmounts::split($rows('90','1.002','1.003'),'92.01',2));
        self::assertSame(['512','1024','1535'],ReceiptAmounts::split($rows(10,20,30),'60',2,'0','3071'));
        self::assertSame(['1','1','0','0'],ReceiptAmounts::split($rows(1,1,1,0),'3',0,'0','2'));
        self::assertSame(['7200','900','500'],ReceiptAmounts::split([
            ['amount'=>80],['amount'=>10],['amount'=>5,'exclude'=>true],
        ],'86',2,'9'));
        self::assertSame(['0'],ReceiptAmounts::split($rows(0),'0',2));
        self::assertSame(['9223372036854775806','1'],
            ReceiptAmounts::split($rows('9.223372036854775806','0.000000000000000001'),'9.223372036854775807',18));
        $this->expectException(Problem::class);
        ReceiptAmounts::split($rows(3,2),'4.99',2);
    }
}

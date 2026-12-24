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

    public function testExactAmountsInBothCurrencies(): void
    {
        $rows = fn(...$amounts)=>array_map(fn($amount)=>compact('amount'),$amounts);
        self::assertSame(['1346','432','222'],ReceiptAmounts::split($rows('13.4567','4.3266','2.2167'),'20',2));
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

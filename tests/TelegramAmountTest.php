<?php
declare(strict_types=1);

use Drengi\{Problem,TelegramAmount};
use PHPUnit\Framework\TestCase;

final class TelegramAmountTest extends TestCase
{
    public function testSameExactResultsAsTheEntryForm(): void
    {
        self::assertSame('10,20',TelegramAmount::display('-1020',2));
        self::assertSame('10',TelegramAmount::display('1000',2));
        self::assertSame('10,2',TelegramAmount::display('102',1));
        self::assertSame('0,01234567',TelegramAmount::display('1234567',8));
        foreach ([
            ['2+3*4-7/2',2,'1050'],['5×2+12÷4',0,'13'],['1 123,45',2,'112345'],
            ['0.000000000000000001',18,'1'],['92233720368547758,07',2,'9223372036854775807'],
            ['0,1+0.2',2,'30'],['12/3/2',2,'200'],['1/3*3',0,'1'],
        ] as [$text,$scale,$minor]) {
            self::assertSame($minor,TelegramAmount::parse($text,$scale));
            self::assertSame($minor,TelegramAmount::parse(TelegramAmount::display('-'.$minor,$scale),$scale));
        }
        foreach (['1/3','1/0','2e6','0','0,001','2,300','(2+1)','1+-1','12/','-1','1-3','92233720368547758.08',
                  str_repeat('1',101),'1+phpinfo()'] as $text) {
            try {
                TelegramAmount::parse($text,2);
                self::fail($text);
            } catch (Problem $e) {
                self::assertSame(422,$e->getCode());
            }
        }
    }
}

<?php
declare(strict_types=1);

use Drengi\DebtComparison;
use Drengi\DebtLedger;
use PHPUnit\Framework\TestCase;

final class DebtComparisonTest extends TestCase
{
    private const A='2026-12-01T09:00:00Z';
    private const B='2026-12-01T15:00:00Z';
    private const C='2026-12-01T21:00:00Z';

    private static function unit(string $key,string $opening='0',int $scale=2,?string $instrument='fiat:EUR'): array
    {
        return compact('key','opening','scale','instrument')+['code'=>'EUR','name'=>'€'];
    }

    private static function line(string $moment,string $asset,string $minor): array
    {
        return compact('moment','asset','minor');
    }

    public function testOppositeSignsExactDecimalsAndCustomMatching(): void
    {
        $mine=['assets'=>['a'=>self::unit('a','10000')],'rows'=>[]];
        $peer=['assets'=>['b'=>self::unit('b','10000')],'rows'=>[]];
        $r=DebtComparison::compare($mine,$peer,self::A);
        self::assertFalse($r['equal']);
        self::assertSame('20000',$r['balances'][0]['difference']);
        self::assertNull($r['since']);
        $peer['assets']['b']=self::unit('b','-100000000000000000000',18,null);
        self::assertFalse(DebtComparison::compare($mine,$peer,self::A)['equal']);
        $mine['pairs']=[['own'=>'a','peer'=>'b']];
        self::assertFalse(DebtComparison::compare($mine,$peer,self::A)['equal']);
        $peer['pairs']=[['own'=>'b','peer'=>'a']];
        self::assertTrue(DebtComparison::compare($mine,$peer,self::A)['equal']);
        $peer['rows'][]=self::line(self::B,'b','1');
        $r=DebtComparison::compare($mine,$peer,self::B);
        self::assertSame('1',$r['balances'][0]['difference']);
        self::assertSame(self::B,$r['since']);
    }

    public function testTwoVotesCannotMakeDollarsEqualToEuros(): void
    {
        $a=['assets'=>['a'=>self::unit('a','10000',2,'iso:EUR')],'rows'=>[],'pairs'=>[['own'=>'a','peer'=>'b']]];
        $b=['assets'=>['b'=>self::unit('b','-10000',2,'iso:USD')],'rows'=>[],'pairs'=>[['own'=>'b','peer'=>'a']]];
        self::assertFalse(DebtComparison::compare($a,$b,self::A)['equal']);
        self::assertFalse(DebtComparison::compare($b,$a,self::A)['equal']);
    }

    public function testBadgeKeepsScheduledChangesWithoutPastMovementsOrNotes(): void
    {
        $data=['assets'=>['a'=>self::unit('a','400')],'rows'=>[
            self::line(self::A,'a','200'),self::line(self::B,'a','-100'),
            self::line(self::C,'a','-500')+['note'=>'Не для сводки']],'marks'=>[]];
        $summary=DebtLedger::summary($data,self::B);
        self::assertSame('500',$summary['assets']['a']['opening']);
        self::assertSame([self::line(self::C,'a','-500')],$summary['rows']);
        $empty=['assets'=>[],'rows'=>[]];
        foreach ([self::B,self::C] as $moment) {
            $full=DebtComparison::compare($empty,$data,$moment);
            $badge=DebtComparison::compare($empty,$summary,$moment);
            self::assertSame($full['equal'],$badge['equal']);
            self::assertSame($full['balances'][0]['difference'],$badge['balances'][0]['difference']);
        }
    }

    public function testLatestContinuousDifferenceAndSimultaneousExchange(): void
    {
        $units=['a'=>self::unit('a'),'b'=>self::unit('b','0',2,'fiat:USD')];
        $mine=['assets'=>$units,'rows'=>[self::line(self::A,'a','3000'),self::line(self::A,'a','7000'),
            self::line(self::C,'a','-10000'),self::line(self::C,'b','12345')]];
        $peer=['assets'=>$units,'rows'=>[self::line(self::B,'a','-10000'),
            self::line(self::C,'b','-12344'),self::line(self::C,'a','10000')]];
        self::assertSame(self::A,DebtComparison::compare($mine,$peer,self::A)['since']);
        self::assertTrue(DebtComparison::compare($mine,$peer,self::B)['equal']);
        $r=DebtComparison::compare($mine,$peer,self::C);
        self::assertSame(self::C,$r['since']);
        self::assertSame(['0','1'],array_column($r['balances'],'difference'));
        $peer['rows'][1]['minor']='-12345';
        self::assertTrue(DebtComparison::compare($mine,$peer,self::C)['equal']);
    }

    public function testOpeningAndPastConfirmationAreIndependentOfCurrentAgreement(): void
    {
        $mine=['assets'=>['a'=>self::unit('a','400')],'rows'=>[self::line(self::B,'a','100')],'marks'=>[]];
        $peer=['assets'=>['b'=>self::unit('b','-400')],'rows'=>[self::line(self::B,'b','-100')],
            'marks'=>[['at'=>self::C,'through'=>self::A,'amounts'=>[['key'=>'b','scale'=>2,'minor'=>'-500']]]]];
        $r=DebtComparison::compare($mine,$peer,self::B,true);
        self::assertTrue($r['equal']);
        self::assertTrue($r['marks'][0]['changed']);
        self::assertSame('500',$r['marks'][0]['amounts'][0]['minor']);
        self::assertSame('400',$r['marks'][0]['own'][0]['minor']);
        self::assertSame('500',$r['balances'][0]['ownMinor']);
        $peer['marks'][0]['through']=self::B;
        $r=DebtComparison::compare($mine,$peer,self::A,true);
        self::assertFalse($r['marks'][0]['changed']);
        self::assertSame('400',$r['balances'][0]['ownMinor']);
    }
}

<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Database,Problem,Reports,TelegramForm,TelegramInput,TelegramScreen};
use PHPUnit\Framework\TestCase;

final class TelegramFormTest extends TestCase
{
    private Connection $db;
    private TelegramForm $form;
    private Reports $read;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
        $this->db->fetchOne("SELECT set_config('drengi.book','personal',true),set_config('drengi.member','me',true)");
        $this->form = new TelegramForm($this->db,['name'=>'Семья','member'=>'me','profile'=>'Автор','zone'=>'Europe/Berlin',
            'default_account'=>'bank','web_account'=>'cash','default_asset'=>'eur','recent'=>'gel','fee_category'=>'fee']);
        $this->read = new Reports($this->db,'Europe/Berlin');
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    public function testEditableOperationsUseSameLedgerAndVersionChecks(): void
    {
        $form = $this->form;
        $first = $form->revise(null,['kind'=>'expense','amount'=>'20','ref'=>'cafe','note'=>'Мороженое']);
        self::assertSame('gel',$first['asset']);
        self::assertSame('eur',$form->fresh('expense')['asset']);
        self::assertSame('rub',$form->revise(null,['kind'=>'income','account'=>'other'])['asset']);
        self::assertArrayNotHasKey('gel2',$form->choices()['asset']);
        self::assertArrayNotHasKey('btc',$form->allowed('cash'));
        self::assertArrayNotHasKey('oldfee',$form->choices()['category']);
        $revised = $form->revise($first,['account'=>'cash','asset'=>'eur']);
        self::assertSame('Мороженое',$form->describe($revised)['note']);
        self::assertSame('Мои счета › Наличные',$form->describe($revised)['account']);
        $cases = [
            [$revised,['-2000']],
            [['amount'=>'2*3,50+1','ref'=>'wage','tags'=>['t1']]+$form->fresh('income'),['800']],
            [['amount'=>'50','toAccount'=>'cash','fee'=>'1,5','feeNote'=>'Отдельно']+$form->fresh('transfer'),['-5000','5000','-150']],
            [['amount'=>'100','toAsset'=>'gel','received'=>'300']+$form->fresh('exchange'),['-10000','30000']],
            [['amount'=>'50','toAccount'=>'cash','toAsset'=>'usd','received'=>'55']+$form->fresh('transfer'),['-5000','5500']],
        ];
        foreach ($cases as [$draft,$amounts]) {
            $before = $this->read->version();
            $form->validate($draft);
            self::assertSame($before,$this->read->version());
            $result = $form->save($draft);
            $op = $result['op'];
            self::assertSame($amounts,array_column($this->read->lines($op),'minor'));
            self::assertSame('Автор · Telegram',$this->db->fetchOne('SELECT actor FROM history WHERE op=?',[$op]));
            $current = $form->open($op);
            $form->save(['note'=>'Изменение']+$current);
            $fresh = $form->open($op);
            self::assertSame('Изменение',$fresh['note']);
            self::assertSame($amounts,array_column($this->read->lines($op),'minor'));
            self::assertSame($draft['tags'],$fresh['tags']);
            self::assertSame($draft['feeNote'],$fresh['feeNote']);
            try {
                $form->save($current);
                self::fail('Старая версия перезаписала новую.');
            } catch (Problem $e) {
                self::assertSame('version_conflict',$e->fields['code']);
            }
        }
    }

    public function testNeverSilentlyReplacesASplit(): void
    {
        $this->expectException(Problem::class);
        $this->form->open('group1');
    }

    public function testTwoDifferentAmountsInOneCurrencyNeedClarification(): void
    {
        $form = $this->form;
        $d = $form->revise(null,['kind'=>'transfer','asset'=>'eur','amount'=>'100','received'=>'95','toAccount'=>'cash']);
        $state = [];
        $screen = TelegramScreen::render($state,...TelegramScreen::editor($form,$d));
        self::assertStringContainsString('Зачислить · 95',$screen['text']);
        self::assertStringContainsString('должны совпадать',$screen['text']);
        self::assertNotContains(['apply'],$state['keys']);
        $same = $form->revise($d,['received'=>'100']);
        $form->validate($same);
        $revised = $form->revise($same,['amount'=>'115']);
        self::assertSame('115',$form->describe($revised)['received']);
        $form->validate($revised);
        $this->expectException(Problem::class);
        $form->revise(null,['kind'=>'expense','asset'=>'eur','amount'=>'100','fee'=>'5']);
    }

    public function testLiveTimeUntilPostingAndExplicitLocalTime(): void
    {
        $form = new TelegramForm($this->db,['zone'=>'Europe/Podgorica']+$this->form->budget);
        $d = ['amount'=>'3','ref'=>'cafe']+$form->fresh('expense');
        self::assertNull($d['when']);
        self::assertStringContainsString('🕒 Время: сейчас',TelegramScreen::editor($form,$d)[0]);
        $day = substr($form->now,0,4).'-12-23';
        $fixed = TelegramInput::field($form,$d,'when',$day.' 10:00');
        self::assertStringContainsString('🕒 Время: 10:00 23 декабря, Подгорица',TelegramScreen::editor($form,$fixed)[0]);
        $later = TelegramInput::field($form,$fixed,'when','18:15');
        self::assertSame($day.' 18:15:00',$later['when']);
        $live = TelegramInput::field($form,['fold'=>1]+$later,'when','Сейчас');
        self::assertNull($live['when']);
        self::assertArrayNotHasKey('fold',$live);
        $saved = $form->open($form->save($live)['op']);
        self::assertSame($form->now,$saved['when']);
        self::assertStringNotContainsString('Время: сейчас',TelegramScreen::posted($form,$saved)['text']);
        $updated = $form->revise($saved,['note'=>'Покупка']);
        self::assertSame($saved['when'],$updated['when']);
    }

    public function testInlineEditorOnlyOffersValidPostingsAndRotatesButtons(): void
    {
        $form = $this->form;
        $d = $form->fresh('expense');
        $state = [];
        $screen = TelegramScreen::render($state,...TelegramScreen::editor($form,$d));
        self::assertNotContains(['apply'],$state['keys']);
        self::assertArrayHasKey('inline_keyboard',$screen['reply_markup']);
        $previous = $state['keys'];
        $d = TelegramInput::field($form,$d,'amount','1,50 + 0.3*5');
        $d = TelegramInput::field($form,$d,'when','25.12.2026 18:30');
        $d = TelegramInput::field($form,$d,'note','Кофе');
        $d = $form->revise($d,['ref'=>'cafe']);
        $screen = TelegramScreen::render($state,...TelegramScreen::editor($form,$d));
        self::assertSame('3',$d['amount']);
        self::assertSame('2026-12-25 18:30:00',$d['when']);
        self::assertStringContainsString('Кофе',$screen['text']);
        self::assertStringContainsString('Кафе и рестораны',$screen['text']);
        self::assertSame([],array_intersect_key($previous,$state['keys']));
        self::assertContains(['apply'],$state['keys']);
        self::assertTrue(array_all(array_keys($state['keys']),static fn($key)=>strlen($key)<=64));
        self::assertTrue(TelegramInput::confirms('Да, верно!'));
        self::assertFalse(TelegramInput::confirms('Да, верно, только счёт другой'));
        self::assertFalse(TelegramInput::confirms('не верно'));
        self::assertSame(['10','10.20'],TelegramInput::correction('Ой, не 10, а 10 и 20 центов.'));
        self::assertSame(['10','10.05'],TelegramInput::correction('не 10 а 10 и 5 центов'));
        self::assertNull(TelegramInput::correction('не 10 а 15 с другого счёта'));
        self::assertNull(TelegramInput::correction('не 10 а 15?'));
    }
}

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

    public function testDefaultArticlesLeadThePickerAndAllowManualSelection(): void
    {
        $this->db->executeStatement("UPDATE objects SET name='Разобрать' WHERE kind='category' AND is_default");
        $form = new TelegramForm($this->db,['fee_category'=>null]+$this->form->budget);
        foreach (['expense'=>'Разобрать','income'=>'Без источника'] as $kind=>$name) {
            $draft = $form->revise(null,['kind'=>$kind,'amount'=>'15']);
            self::assertSame($name,$form->describe($draft)['ref']);
            self::assertSame($draft['ref'],array_key_first($form->options('ref',$draft)));
            self::assertSame($draft['ref'],$form->open($form->save($draft)['op'])['ref']);
        }
        $transfer = $form->fresh('transfer');
        self::assertSame($form->fresh('expense')['ref'],$transfer['feeRef']);
        self::assertSame($transfer['feeRef'],array_key_first($form->options('feeRef',$transfer)));
        self::assertSame('fee',$this->form->fresh('exchange')['feeRef']);
        $manual = $this->form->revise($transfer,['feeRef'=>'cafe']);
        self::assertSame('cafe',$this->form->revise($manual,['fee'=>'2'])['feeRef']);
    }

    public function testLinkedNoteSurvivesChatEditsUntilExplicitRemoval(): void
    {
        $form=$this->form;
        $first=$form->save(['amount'=>'10']+$form->fresh('expense'));
        $url=$form->open($first['op'])['web'];
        $draft=TelegramInput::field($form,['amount'=>'1']+$form->fresh('income'),'note','Возврат '.$url);
        self::assertSame('Возврат',$draft['note']);
        $state=[];
        TelegramScreen::render($state,...TelegramScreen::editor($form,$draft));
        self::assertContains(['unlink',$url],$state['keys']);
        $saved=$form->save($form->revise($draft,['note'=>'']));
        $current=$form->open($saved['op']);
        self::assertStringContainsString('Связанных операций: 1',TelegramScreen::posted($form,$current)['text']);
        $form->save($form->revise($current,['note'=>'Исправление']));
        $updated=$form->open($saved['op']);
        self::assertArrayHasKey($url,$updated['linked']);
        $many=['linked'=>array_fill_keys(range(1,8),'Другая операция')+$updated['linked']]+$updated;
        TelegramScreen::render($state,...TelegramScreen::editor($form,$many));
        self::assertContains(['linkPage',1],$state['keys']);
        TelegramScreen::render($state,...TelegramScreen::editor($form,$many,linkPage:1));
        self::assertContains(['unlink',$url],$state['keys']);
        $form->save(TelegramForm::unlink($updated,$url));
        self::assertSame([],$this->read->operation($first['op'])['related']);
    }

    public function testExternalLinkCanBeNamedAndRemovedInChat(): void
    {
        $form=$this->form;
        $url='https://example.org/invoice/123?order='.str_repeat('ab',320);
        $draft=TelegramInput::field($form,['amount'=>'7']+$form->fresh('expense'),'note',"Сервер $url");
        self::assertSame('Сервер',$draft['note']);
        $state=[];
        TelegramScreen::render($state,...TelegramScreen::editor($form,$draft));
        self::assertContains(['input','linkTitle:0'],$state['keys']);
        self::assertContains(['detachUrl',0],$state['keys']);
        $draft=TelegramInput::field($form,$draft,'linkTitle:0','Счёт');
        $saved=$form->save($draft);
        $current=$form->open($saved['op']);
        $message=TelegramScreen::posted($form,$current);
        self::assertStringContainsString('Счёт · example.org',$message['text']);
        self::assertContains($url,array_column($message['entities'],'url'));
        $form->save(['externalLinks'=>[]]+$current);
        self::assertSame([],$form->open($saved['op'])['externalLinks']);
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
        self::assertSame('cafe',$revised['ref']);
        self::assertSame('Мороженое',$form->describe($revised)['note']);
        self::assertSame('Мои счета / Наличные',$form->describe($revised)['account']);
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
            $form->delete($op,$fresh['version'],'Дубль');
            self::assertSame([],$this->read->lines($op));
            self::assertSame(count($amounts),$this->db->fetchOne(
                "SELECT jsonb_array_length(prior) FROM history WHERE op=? AND action='void'",[$op]));
        }
    }

    public function testEveryKindChangeKeepsTheOperationAndTheMatchingSide(): void
    {
        $form=$this->form;
        foreach (TelegramForm::KINDS as $from=>$_) foreach (TelegramForm::KINDS as $to=>$name) {
            if ($from===$to) continue;
            $draft=['when'=>'2025-10-26 02:30:45','fold'=>1,'amount'=>'7','note'=>'Дорога','tags'=>['t1']]
                +$form->fresh($from);
            if ($from==='transfer') $draft['toAccount']='cash';
            if ($from==='exchange') $draft=['toAsset'=>'usd','received'=>'8']+$draft;
            $op=$form->save($draft)['op'];
            $original=$form->open($op);
            $rows=$this->read->lines($op);
            $next=$form->revise($original,['kind'=>$to]);
            self::assertEquals($original,$form->revise($next,['kind'=>$from]));
            if ($to==='transfer') {
                $field=$from==='income'?'account':'toAccount';
                self::assertSame('',$next[$field]);
                $next=$form->revise($next,[$field=>'cash']);
            } elseif ($to==='exchange') {
                $next=$form->revise($next,$from==='income' ? ['asset'=>'usd','amount'=>'8'] : ['toAsset'=>'usd','received'=>'8']);
            }
            $form->validate($next);
            self::assertSame($op,$form->save($next)['op']);
            $saved=$form->open($op);
            self::assertSame([$to,$original['web']],[$saved['kind'],$saved['web']]);
            $after=$this->read->lines($op);
            $prior=$rows[(int)($to==='income' && count($rows)===2)];
            $kept=$after[(int)($from==='income' && count($after)===2)];
            self::assertSame([$prior['account'],$prior['asset'],ltrim($prior['minor'],'-')],
                [$kept['account'],$kept['asset'],ltrim($kept['minor'],'-')],"$from → $to");
            foreach ($after as $line) {
                foreach (['author','wall','moment','zone','note','tags'] as $key) self::assertSame($prior[$key],$line[$key],"$from → $to · $key");
            }
        }
    }

    public function testCannotDeleteTransferWhenFeeAccountHasBeenReconciled(): void
    {
        $draft = ['amount'=>'25','toAccount'=>'cash','fee'=>'1','feeAccount'=>'reserve']+$this->form->fresh('transfer');
        $result = $this->form->save($draft);
        $this->db->executeStatement("UPDATE objects SET through=now()+interval '1 day' WHERE id='reserve'");
        try {
            $this->form->delete($result['op'],$result['version'],'Дубль');
            self::fail('Удалён перевод с комиссией в закрытом периоде.');
        } catch (Problem $e) {
            self::assertSame('account_reconciled',$e->fields['code']);
        }
        self::assertCount(3,$this->read->lines($result['op']));
    }

    public function testIncomeBecomesCreditAndFeeCannotDisappearByChangingKind(): void
    {
        $form=$this->form;
        $original=$form->save(['amount'=>'25']+$form->fresh('income'));
        $draft=$form->revise($form->open($original['op']),['kind'=>'transfer','account'=>'cash','asset'=>'usd']);
        self::assertSame(['','bank','eur','25'],[$draft['amount'],$draft['toAccount'],$draft['toAsset'],$draft['received']]);
        $form->save($form->revise($draft,['amount'=>'27','fee'=>'1','feeNote'=>'Комиссия банка']));
        $pair=$form->open($original['op']);
        $exchange=$form->revise($pair,['kind'=>'exchange']);
        $form->save($exchange);
        $current=$form->open($original['op']);
        self::assertSame('Комиссия банка',$current['feeNote']);
        self::assertSame(['-2700','2500','-100'],array_column($this->read->lines($original['op']),'minor'));
        $this->expectExceptionMessage('комиссию');
        $form->revise($current,['kind'=>'income']);
    }

    public function testNeverSilentlyReplacesASplit(): void
    {
        $this->expectException(Problem::class);
        $this->form->open('group1');
    }

    public function testArchivedBranchesAreAbsentFromEntryDefaultsAndModelInput(): void
    {
        $this->db->executeStatement("UPDATE objects SET hidden=true WHERE id IN ('family','food','wage','t1')");
        $this->db->executeStatement("UPDATE assets SET hidden=true WHERE id='gel'");
        $form = new TelegramForm($this->db,$this->form->budget);
        foreach (['account'=>'bank','category'=>'milk','source'=>'wage','tag'=>'t2','asset'=>'gel'] as $list=>$id) {
            self::assertArrayNotHasKey($id,$form->choices()[$list]);
        }
        self::assertNotSame('bank',$form->defaults()['account']);
        self::assertNotSame('gel',$form->defaults(true)['asset']);
        $draft = ['ref'=>'milk','asset'=>'gel']+$this->form->fresh('expense');
        self::assertSame(['account'=>'','asset'=>'','ref'=>''],array_intersect_key($form->describe($draft),
            ['account'=>true,'asset'=>true,'ref'=>true]));
        $this->expectException(Problem::class);
        $form->save(['amount'=>'7','ref'=>'cafe','tags'=>['t2'],'account'=>'store','asset'=>'eur']+$form->fresh('expense'));
    }

    public function testTwoDifferentAmountsInOneCurrencyNeedClarification(): void
    {
        $form = $this->form;
        $d = $form->revise(null,['kind'=>'transfer','asset'=>'eur','amount'=>'100','received'=>'95','toAccount'=>'cash']);
        $state = [];
        $screen = TelegramScreen::render($state,...TelegramScreen::editor($form,$d));
        self::assertStringContainsString('Зачислить: 95',$screen['text']);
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

    public function testScreenLabelsStylesAndUtf16Entities(): void
    {
        $form = $this->form;
        $state = [];
        $buttons = static fn($screen)=>array_merge(...$screen['reply_markup']['inline_keyboard']);
        $styles = static fn($screen)=>array_column($buttons($screen),'style','text');
        $home = TelegramScreen::render($state,...TelegramScreen::home($form,true));
        self::assertStringStartsWith("Бюджет: Семья, Автор\n\n💳 Счёт: Мои счета / Основная карта\n🪙 Валюта: €\n",$home['text']);
        self::assertSame(['💸 Расход','💰 Доход','🔁 Перевод','🔄 Обмен','💼 Сменить бюджет','⚙️ Настройки'],
            array_column($buttons($home),'text'));
        self::assertSame(['💸 Расход'=>'success'],$styles($home));
        self::assertContains(['create','expense'],$state['keys']);
        $url='https://drengi.example.com/?book=family#journal?period=today';
        $linked=TelegramScreen::render($state,...TelegramScreen::home($form,true,$url));
        self::assertSame([$url],array_column($buttons($linked),'url'));
        self::assertCount(6,$state['keys']);
        $settings = TelegramScreen::render($state,...TelegramScreen::settings($form,[]));
        self::assertStringStartsWith("Настройки\n\n",$settings['text']);
        self::assertSame([['type'=>'bold','offset'=>0,'length'=>mb_strlen('Настройки')]],$settings['entities']);
        self::assertContains('← Главное меню',array_column($buttons($settings),'text'));

        $draft = $form->fresh('expense');
        $screen = TelegramScreen::render($state,...TelegramScreen::editor($form,$draft));
        self::assertStringStartsWith("💼 Семья, Автор\n💸 Расход: — €\n💳 Счёт: Мои счета / Основная карта\n📂 Категория: Без категории\n🕒 Время: сейчас",$screen['text']);
        self::assertContains('🕒 Дата: сейчас',array_column($buttons($screen),'text'));
        self::assertSame(['✖️ Отменить'=>'danger'],$styles($screen));
        $note = 'Торт 🍰 <i> & чай';
        $draft = $form->revise($draft,['ref'=>'milk','amount'=>'3','tags'=>['t1'],'note'=>$note]);
        $screen = TelegramScreen::render($state,...TelegramScreen::editor($form,$draft,"Проверь\n🎙 Распознано: «🍰»"));
        self::assertSame(['✅ Применить'=>'success','✖️ Отменить'=>'danger'],$styles($screen));
        $saved = $form->open($form->save($draft)['op']);
        $web='https://drengi.example.com/'.strstr($saved['web'],'#t/');
        $online=['web'=>$web]+$saved;
        self::assertSame([$web],array_column($buttons(TelegramScreen::posted($form,$online)),'url'));
        self::assertSame([],$buttons(TelegramScreen::posted($form,$online,true)));
        self::assertSame([],array_column($buttons(TelegramScreen::posted($form,$saved)),'url'));
        foreach ([$screen,TelegramScreen::posted($form,$saved)] as $message) {
            self::assertStringContainsString("📂 Категория: Продукты / Молоко\n🏷️ Теги: Поездка\n🕒 Время:",$message['text']);
            self::assertStringContainsString("\n📝 Примечание: ".$note,$message['text']);
            self::assertStringNotContainsString('EUR',$message['text']);
            $italic = array_find($message['entities'],static fn($e)=>$e['type']==='italic');
            $utf16 = mb_convert_encoding($message['text'],'UTF-16LE','UTF-8');
            self::assertSame(mb_convert_encoding($note,'UTF-16LE','UTF-8'),substr($utf16,2*$italic['offset'],2*$italic['length']));
        }
        $tags = TelegramScreen::render($state,...TelegramScreen::picker($form,$draft,'tags',0));
        self::assertContains('✅ Поездка',array_column($buttons($tags),'text'));
        self::assertSame(['Готово →'=>'success'],$styles($tags));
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

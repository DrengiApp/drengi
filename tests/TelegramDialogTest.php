<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,AiSettings,Budgets,Database,Editor,Problem,Reports,TelegramAccess,TelegramChat,TelegramDialog,TelegramSettings,TelegramWorker};
use PHPUnit\Framework\TestCase;

final class TelegramDialogTest extends TestCase
{
    private Connection $db;
    private AiSettings $ai;
    private TelegramSettings $settings;
    private TelegramChat $chat;
    private array $messages = [];
    private int $id = 10;
    private int $calls = 0;
    private string $voice = '20 замороженное';
    private array $grant;

    protected function setUp(): void
    {
        $db = $this->db = Database::open();
        self::assertSame('drengi_test',$db->fetchOne('SELECT current_database()'));
        $db->beginTransaction();
        $db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture',otp_secret='fixture',otp_step=1 WHERE launcher");
        $db->executeStatement("UPDATE app_users SET telegram_sub='test-member' WHERE login='fixture'");
        $db->executeStatement("INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT login,id,now()+interval '1 day',now()+interval '10 minutes',CASE WHEN launcher THEN 'app' ELSE 'password' END
            FROM app_users WHERE login IN ('owner','fixture')");
        new Accounts($db,'owner');
        $settings = $this->settings = new TelegramSettings($db,sodium_crypto_secretbox_keygen(),static fn()=>
            ['id'=>100,'is_bot'=>true,'username'=>'TestBot','first_name'=>'Demo']);
        $settings->handle('telegramSave',['version'=>$settings->handle('telegramSettings',[])['version'],
            'token'=>'100:'.bin2hex(random_bytes(24)),'botId'=>'100','chat'=>true,'login'=>true,'clientSecret'=>bin2hex(random_bytes(24))]);
        $this->ai = new AiSettings($db,sodium_crypto_secretbox_keygen());
        $this->ai->manage(true,true,['own'=>true,'telegram'=>true,'token'=>bin2hex(random_bytes(28))]+$this->ai->manage(true,false));
        $member = new Accounts($db,'fixture');
        $identity = $member->current([])['id'];
        $db->executeStatement('INSERT INTO telegram_links(user_id,bot_id,chat_id) VALUES (?,100,1234)',[$identity]);
        $this->grant = ['identity'=>$identity,'zone'=>'Europe/Berlin'];
        $this->chat = new TelegramChat($db,100,1234);
        $this->consent('personal',true,true);
    }

    private function consent(string $book, bool $enabled, bool $ai=false): void
    {
        $member = new Accounts($this->db,'fixture');
        Database::inBook($this->db,$book,function ($db) use ($enabled,$ai,$member) {
            $viewer = (new Budgets($db))->viewer([]);
            $access = new TelegramAccess($db);
            $current = $access->settings($member,$viewer,[],false);
            $provider = $ai ? $current['provider'] : null;
            $access->settings($member,$viewer,compact('enabled','provider')+$this->grant+$current,true);
        },true);
        $this->chat->scope();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    private function model(string $url, string $token, array $body): array
    {
        ++$this->calls;
        if (isset($body['file'])) return ['text'=>$this->voice];
        $input = json_decode($body['messages'][1]['content'],true);
        if ($body['response_format']['json_schema']['name']==='picker_match') {
            self::assertSame(['kind','words','options'],array_keys($input));
            self::assertSame(range(1,count($input['options'])),array_keys($input['options']));
            self::assertStringNotContainsString('Старая комиссия',implode(' ',$input['options']));
            $hit = static fn($name,$score=95)=>['items'=>[array_search($name,$input['options'],true)],'confidence'=>$score];
            $groups = match ([$input['kind'],$input['words']]) {
                ['теги',['Лев','Лия']]=>[$hit('Поездка / Лев'),$hit('Поездка / Лиа')],
                ['счёт',['кеш Иры']]=>[$hit('Мои счета / Нал Иры')],
                ['категория расхода',['малако']]=>[$hit('Продукты / Молоко')],
                ['теги',['может быть зима']]=>[$hit('Поездка / Зимняя поездка',62)],
                ['теги',['ошибка']]=>[['items'=>[9999],'confidence'=>100]],
            };
            return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode(compact('groups'))]]]];
        }
        $index = static fn($type,$match)=>array_find_key($input['catalog'][$type],static fn($name)=>str_contains($name,$match));
        $patch = match ($input['text']) {
            '20 замороженное'=>['kind'=>'expense','amount'=>'20','note'=>'мороженое','ref'=>$index('category','Кафе')],
            'Кофе с карты четыре рубля'=>['kind'=>'expense','amount'=>'4','account'=>$index('account','Основная карта'),
                'asset'=>$index('asset','RUB'),'assetText'=>'рубля','ref'=>$index('category','Кафе')],
            'На карту пришла зарплата 1200'=>['kind'=>'income','amount'=>'1200','ref'=>$index('source','Зарплата')],
            'не, это евро с карты'=>['kind'=>'keep','account'=>$index('account','Основная карта'),
                'asset'=>$index('asset','EUR'),'assetText'=>'евро'],
            'всё-таки наличными'=>['kind'=>'keep','account'=>$index('account','Наличные')],
            default=>['kind'=>'unclear'],
        };
        $answers = $patch+array_fill_keys($body['response_format']['json_schema']['schema']['required'],null);
        return ['choices'=>[['finish_reason'=>'stop','message'=>['content'=>json_encode($answers)]]]];
    }

    private function send(string|array $event, ?int $reply=null, ?Closure $during=null): int
    {
        if (is_string($event)) $event = ['text'=>$event];
        if ($reply) $event['reply'] = $reply;
        $event += ['id'=>++$this->id,'date'=>time()];
        $dialog = fn()=>new TelegramDialog($this->db,$this->chat,$this->ai,$event,$this->model(...));
        $out = $dialog()->respond();
        while ($out instanceof Closure) {
            $parsed = $out(static fn()=>'OggS');
            if ($during) $during();
            $during = null;
            $out = $dialog()->respond($parsed);
        }
        $id = 0;
        foreach ($out as ['method'=>$method,'fields'=>$fields]) {
            if ($method==='answerCallbackQuery') continue;
            $id = $fields['message_id']??++$this->id;
            $this->messages[$id] = $fields+($this->messages[$id]??[]);
            if (!empty($fields['reply_markup']['inline_keyboard']) && $method==='sendMessage') {
                $this->chat->remember(['message'=>$id]+$this->chat->dialog());
            }
        }
        return $id;
    }

    private function key(int $id, string $label): array
    {
        foreach ($this->messages[$id]['reply_markup']['inline_keyboard']??[] as $row) {
            foreach ($row as $b) {
                if (str_contains($b['text'],$label)) return ['callback'=>'fixture','data'=>$b['callback_data'],'id'=>$id];
            }
        }
        self::fail('Не найдена кнопка '.$label.' в '.json_encode($this->messages[$id],JSON_UNESCAPED_UNICODE));
    }

    private function tap(int $id, string $label): int
    {
        return $this->send($this->key($id,$label));
    }

    public function testVoiceRefinementAndPostedReplies(): void
    {
        $menu = $this->send('/start');
        self::assertStringContainsString('Другой участник',$this->messages[$menu]['text']);
        $this->tap($menu,'Настройки');
        $this->tap($menu,'Валюта:');
        $this->tap($menu,'лари');
        $first = $this->send(['voice'=>['file_id'=>'demo']]);
        self::assertStringContainsString('Распознано: «20 замороженное»',$this->messages[$first]['text']);
        self::assertStringNotContainsString('замороженное',json_encode($this->chat->dialog(),JSON_UNESCAPED_UNICODE));
        self::assertStringContainsString('20 лари',$this->messages[$first]['text']);
        self::assertStringContainsString('Примечание: Мороженое',$this->messages[$first]['text']);
        $apply = $this->key($first,'Применить');
        $second = $this->send('не, это евро с карты');
        self::assertNotSame($first,$second);
        self::assertSame([],$this->messages[$first]['reply_markup']['inline_keyboard']);
        self::assertStringContainsString('Распознано: «20 замороженное»',$this->messages[$first]['text']);
        self::assertStringNotContainsString('Распознано',$this->messages[$second]['text']);
        self::assertStringContainsString('Основная карта',$this->messages[$second]['text']);
        self::assertStringContainsString('Мороженое',$this->messages[$second]['text']);
        $third = $this->send('всё-таки наличными',$second);
        self::assertSame([],$this->messages[$second]['reply_markup']['inline_keyboard']);
        self::assertSame(0,$this->send($apply));
        self::assertNull($this->chat->receipt($first));
        self::assertNull($this->chat->receipt($third));
        $next = $this->send('Да, верно!');
        self::assertGreaterThan($third,$next);
        self::assertSame($next,$this->chat->dialog()['message']);
        self::assertArrayNotHasKey('reply_parameters',$this->messages[$next]);
        self::assertStringStartsWith('Бюджет: ',$this->messages[$next]['text']);
        $this->key($next,'Расход');
        self::assertSame([[['text'=>'✏️ Редактировать','callback_data'=>'edit']]],$this->messages[$third]['reply_markup']['inline_keyboard']);
        $record = $this->chat->receipt($third);
        $read = new Reports($this->db,'Europe/Berlin');
        $line = $read->lines($record['op'])[0];
        self::assertSame(['cash','eur','-2000','u2','Мороженое'],array_map(static fn($k)=>$line[$k],['account','asset','minor','author','note']));
        $this->key($third,'Редактировать');
        $ack = $this->send('Ой, не 20, а 20 и 5 центов',$third);
        self::assertSame($this->id-1,$this->messages[$ack]['reply_parameters']['message_id']);
        self::assertSame('Окей, поправил.',$this->messages[$ack]['text']);
        self::assertSame($next,$this->chat->dialog()['message']);
        self::assertSame('-2005',$read->lines($record['op'])[0]['minor']);
        self::assertStringContainsString('20,05',$this->messages[$third]['text']);
        self::assertSame(4,$this->calls);
        $draft = $this->send('не, это евро с карты',$third);
        self::assertSame('cash',$read->lines($record['op'])[0]['account']);
        $menu = $this->tap($draft,'Применить');
        self::assertGreaterThan($draft,$menu);
        $this->key($menu,'Расход');
        self::assertSame([],$this->messages[$draft]['reply_markup']['inline_keyboard']);
        $this->key($third,'Редактировать');
        self::assertSame('bank',$read->lines($record['op'])[0]['account']);
        self::assertStringContainsString('Основная карта',$this->messages[$third]['text']);
        self::assertSame(1,$this->db->fetchOne('SELECT count(*) FROM telegram_receipts'));
    }

    public function testCancelCanBeUndoneAndRetiresEarlierButtons(): void
    {
        $menu = $this->send('/start');
        $this->tap($menu,'Расход');
        $this->tap($menu,'Отменить');
        self::assertArrayNotHasKey('draft',$this->chat->dialog());
        $this->tap($menu,'Перевод');
        $this->tap($menu,'Сумма:');
        $this->send('5');
        self::assertNotContains(['apply'],$this->chat->dialog()['keys']);
        $this->tap($menu,'Отменить');
        self::assertArrayNotHasKey('draft',$this->chat->dialog());
        $this->key($menu,'Расход');

        $id = $this->send('20 замороженное');
        foreach (['Теги:','Поездка','Готово →','Дата:'] as $label) $this->tap($id,$label);
        $this->send('10:00');
        self::assertStringContainsString('🕒 Время: 10:00',$this->messages[$id]['text']);
        $this->tap($id,'Дата:');
        $this->tap($id,'Сейчас');
        self::assertStringContainsString('🕒 Время: сейчас',$this->messages[$id]['text']);
        $draft = $this->chat->dialog()['draft'];
        self::assertSame(['t1'],$draft['tags']);
        $apply = $this->key($id,'Применить');
        $this->tap($id,'Отменить');
        self::assertStringContainsString('Уверен?',$this->messages[$id]['text']);
        self::assertSame($draft,$this->chat->dialog()['draft']);
        self::assertSame(0,$this->send($apply));
        $discard = $this->key($id,'Да, отменить');
        $this->tap($id,'Вернуться');
        self::assertSame(0,$this->send($discard));
        self::assertSame($draft,$this->chat->dialog()['draft']);
        $this->key($id,'Применить');
        $this->tap($id,'Отменить');
        $this->tap($id,'Да, отменить');
        self::assertArrayNotHasKey('draft',$this->chat->dialog());
        self::assertNull($this->chat->receipt($id));
        $this->key($id,'Расход');
    }

    private function addSearchEntries(): void
    {
        Database::inBook($this->db,'personal',static function ($db) {
            $db->executeStatement("INSERT INTO objects(book,id,kind,name,parent,position) VALUES
                ('personal','lev','tag','Лев','t1',3),('personal','lia','tag','Лиа','t1',4),
                ('personal','one','tag','Лето','t1',5),('personal','two','tag','Лето','t2',6),
                ('personal','ira','account','Нал Иры','family',25)");
            $db->executeStatement("INSERT INTO objects(book,id,kind,name,parent,position)
                SELECT 'personal','x'||i,'tag','Город '||i,'t1',i+6 FROM generate_series(1,11) AS i");
        },true);
        $this->chat->scope();
    }

    public function testOfflineTagSearchFindsPathsAndPreservesSelectionAcrossPages(): void
    {
        $this->consent('personal',true,false);
        $this->addSearchEntries();
        $id = $this->send('/start');
        foreach (['Расход','Теги:','Зимняя поездка'] as $label) $this->tap($id,$label);
        self::assertStringContainsString('или напиши',$this->messages[$id]['text']);
        self::assertStringNotContainsString('голосом',$this->messages[$id]['text']);
        $warning = $this->send(['voice'=>['file_id'=>'demo']],$id);
        self::assertStringContainsString('голосового поиска',$this->messages[$warning]['text']);
        $old = $this->key($id,'Готово →');
        $result = $this->send('лев,  ЛИА, Лев',$id);
        self::assertSame([],$this->messages[$id]['reply_markup']['inline_keyboard']);
        self::assertSame(0,$this->send($old));
        $this->key($result,'✅ Поездка / Лев');
        $this->key($result,'✅ Поездка / Лиа');
        $ambiguous = $this->send('Лето, Лев');
        self::assertStringContainsString('Найдено: 3',$this->messages[$ambiguous]['text']);
        self::assertSame(['t2','lev','lia'],$this->chat->dialog()['draft']['tags']);
        $page = $this->send('ездка / город');
        $this->tap($page,'Ещё →');
        $this->tap($page,'Город 11');
        $this->key($page,'✅ Поездка / Город 11');
        $this->tap($page,'← Ранее');
        self::assertStringContainsString('Найдено: 11',$this->messages[$page]['text']);
        $none = $this->send('Лев и Лия');
        self::assertStringContainsString('Ничего не нашёл',$this->messages[$none]['text']);
        $this->tap($none,'Весь список');
        $this->tap($none,'Готово →');
        self::assertSame(['t2','lev','lia','x11'],$this->chat->dialog()['draft']['tags']);
        self::assertArrayNotHasKey('picker',$this->chat->dialog());
        self::assertArrayNotHasKey('filter',$this->chat->dialog());
        self::assertSame(0,$this->calls);
    }

    public function testSearchOnlyShowsAllowedChoicesAndNeedsATapForDefaults(): void
    {
        $this->consent('personal',true,false);
        $id = $this->send('/settings');
        $this->tap($id,'Счёт:');
        $none = $this->send('Чужая книга',$id);
        self::assertStringContainsString('Ничего не нашёл',$this->messages[$none]['text']);
        $cash = $this->send('НАЛ');
        $this->tap($cash,'Наличные');
        $this->tap($cash,'Валюта:');
        $denied = $this->send('btc');
        self::assertStringContainsString('Ничего не нашёл',$this->messages[$denied]['text']);
        $currency = $this->send('gel');
        self::assertNotSame('gel',array_first($this->chat->books())['default_asset']);
        $this->tap($currency,'лари');
        self::assertSame('gel',array_first($this->chat->books())['default_asset']);
        self::assertArrayNotHasKey('picker',$this->chat->dialog());
        foreach (['Главное меню','Доход','Источник:'] as $label) $this->tap($currency,$label);
        $source = $this->send('подар');
        $this->tap($source,'Подарки');
        self::assertSame('gift',$this->chat->dialog()['draft']['ref']);
        self::assertSame(0,$this->calls);
    }

    public function testVoiceAndFuzzySearchStayInsideThePicker(): void
    {
        $this->addSearchEntries();
        $id = $this->send('/start');
        foreach (['Расход','Счёт:'] as $label) $this->tap($id,$label);
        self::assertStringContainsString('голосом',$this->messages[$id]['text']);
        $id = $this->send('кеш Иры');
        $this->tap($id,'Нал Иры');
        $this->tap($id,'Категория:');
        $id = $this->send('малако',$id);
        $this->tap($id,'Продукты / Молоко');
        $this->tap($id,'Теги:');
        $this->voice = 'Лев и Лия.';
        $id = $this->send(['voice'=>['file_id'=>'demo']],$id);
        self::assertStringContainsString('Распознано: «Лев и Лия.»',$this->messages[$id]['text']);
        $draft = $this->chat->dialog()['draft'];
        self::assertSame(['lev','lia'],$draft['tags']);
        self::assertSame('ira',$draft['account']);
        self::assertSame('milk',$draft['ref']);
        self::assertSame(4,$this->calls);
        $id = $this->send('Лев');
        self::assertSame(4,$this->calls);
        $id = $this->send('может быть зима');
        $this->key($id,'Зимняя поездка');
        self::assertSame($draft,$this->chat->dialog()['draft']);
        $id = $this->send('Лиа, ошибка');
        self::assertStringContainsString('совпадения по тексту',$this->messages[$id]['text']);
        self::assertSame($draft,$this->chat->dialog()['draft']);
        self::assertStringNotContainsString('ошибка',json_encode($this->chat->dialog(),JSON_UNESCAPED_UNICODE));
        $this->tap($id,'Готово →');
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM telegram_receipts'));
    }

    public function testRevocationDuringVoiceSearchPreventsFurtherRequests(): void
    {
        $id = $this->send('/start');
        foreach (['Расход','Теги:'] as $label) $this->tap($id,$label);
        $this->send(['voice'=>['file_id'=>'demo']],$id,fn()=>$this->consent('personal',true,false));
        self::assertSame(1,$this->calls);
        self::assertSame([],$this->chat->dialog()['draft']['tags']??[]);
    }

    public function testArchivedBranchCannotBeSelectedOrPostedFromAnOldKeyboard(): void
    {
        $id = $this->send('20 замороженное');
        $this->tap($id,'Теги:');
        $this->tap($id,'Зимняя поездка');
        $old = $this->key($id,'Зимняя поездка');
        Database::inBook($this->db,'personal',static fn($db)=>$db->executeStatement(
            "UPDATE objects SET hidden=true WHERE id='t1'"),true);
        $this->chat->scope();
        $this->send($old);
        self::assertStringContainsString('Справочник изменился',$this->messages[$id]['text']);
        self::assertStringNotContainsString('поездка',json_encode($this->messages[$id],JSON_UNESCAPED_UNICODE));
        $this->tap($id,'Готово →');
        self::assertStringContainsString('Убрал недоступные теги',$this->messages[$id]['text']);
        self::assertSame([],$this->chat->dialog()['draft']['tags']);
        $this->key($id,'Применить');
        self::assertNull($this->chat->receipt($id));
    }

    public function testAnArchivedTagStaysInHistoryAndCannotBeReused(): void
    {
        $id = $this->send('20 замороженное');
        foreach (['Теги:','Зимняя поездка','Готово →','Применить'] as $label) $this->tap($id,$label);
        $original = $this->chat->receipt($id);
        Database::inBook($this->db,'personal',static fn($db)=>$db->executeStatement(
            "UPDATE objects SET hidden=true WHERE id='t2'"),true);
        $this->chat->scope();
        $warning = $this->send('не 20, а 25',$id);
        self::assertStringContainsString('из архива',$this->messages[$warning]['text']);
        self::assertStringContainsString('Поездка / Зимняя поездка',$this->messages[$id]['text']);
        self::assertSame($original,$this->chat->receipt($id));
        self::assertArrayNotHasKey('draft',$this->chat->dialog());
    }

    public function testManualEntryReloadAndConflict(): void
    {
        $this->consent('personal',true,false);
        $this->send(['voice'=>['file_id'=>'demo']]);
        self::assertSame(0,$this->calls);
        $id = $this->send('/start');
        foreach (['Расход','Категория:','Продукты','Сумма:'] as $label) $this->tap($id,$label);
        $this->send('10/0');
        self::assertStringContainsString('ноль',$this->messages[$id]['text']);
        $this->send('2,50*4');
        $this->tap($id,'Примечание');
        $this->send('как написано');
        self::assertStringContainsString('Примечание: как написано',$this->messages[$id]['text']);
        $apply = $this->key($id,'Применить');
        $this->send($apply);
        $this->send($apply);
        $record = $this->chat->receipt($id);
        $read = new Reports($this->db,'Europe/Berlin');
        $edit = function ($note) use ($record,$read) {
            $current = $read->operation($record['op'],false);
            $current['lines'][0]['note'] = $note;
            $current['request'] = $this->db->fetchOne('SELECT gen_random_uuid()');
            (new Editor($this->db,'Europe/Berlin'))->run('save',$current);
        };
        self::assertSame(1,$this->db->fetchOne("SELECT count(*) FROM history WHERE action='create'"));
        $edit('Изменено на сайте');
        $check = $this->send('Ой, не 10, а 10 и 20 центов',$id);
        self::assertStringContainsString('Изменено на сайте',$this->messages[$check]['text']);
        self::assertSame('-1000',$read->lines($record['op'])[0]['minor']);
        $this->tap($check,'Отменить');
        self::assertStringContainsString('Сама операция останется',$this->messages[$check]['text']);
        $this->tap($check,'Да, отменить');
        $draft = $this->tap($id,'Редактировать');
        self::assertStringContainsString('Изменено на сайте',$this->messages[$draft]['text']);
        $this->tap($draft,'Сумма:');
        $this->send('10.20');
        $edit('Ещё одна правка');
        $this->tap($draft,'Применить');
        self::assertSame('-1000',$read->lines($record['op'])[0]['minor']);
        $this->tap($draft,'Загрузить с сайта');
        $this->tap($draft,'Сумма:');
        $this->send('10.20');
        $this->tap($draft,'Применить');
        $line = $read->lines($record['op'])[0];
        self::assertSame(['Ещё одна правка','-1020'],[$line['note'],$line['minor']]);
        self::assertSame(0,$this->calls);
    }

    public function testChangingKindNeedsConfirmationOfTheCurrentDraft(): void
    {
        $this->consent('personal',true,false);
        $id=$this->send('/start');
        foreach (['Расход','Сумма:'] as $label) $this->tap($id,$label);
        $this->send('7');
        $this->tap($id,'Применить');
        $original=$this->chat->receipt($id);
        $edit=$this->tap($id,'Редактировать');
        $stale=$this->key($edit,'Применить');
        $this->tap($edit,'→ Доход');
        self::assertStringContainsString('Доход',$this->messages[$edit]['text']);
        $this->send($stale);
        self::assertSame($original,$this->chat->receipt($id));
        $this->tap($edit,'Применить');
        self::assertSame($original['op'],$this->chat->receipt($id)['op']);
        $line=(new Reports($this->db,'Europe/Berlin'))->lines($original['op'])[0];
        self::assertSame(['income','700'],[$line['kind'],$line['minor']]);
        self::assertSame(0,$this->calls);
    }

    public function testDeleteUsesSavedValuesAndRequiresAnExplicitCurrentButton(): void
    {
        $id = $this->send('20 замороженное');
        self::assertNotContains(['delete'],$this->chat->dialog()['keys']);
        $this->tap($id,'Применить');
        $op = $this->chat->receipt($id)['op'];
        $read = new Reports($this->db,'Europe/Berlin');
        $edit = $this->tap($id,'Редактировать');
        $row = $this->messages[$edit]['reply_markup']['inline_keyboard'];
        $buttons = array_pop($row);
        self::assertSame(['← Отменить','🗑️ Удалить'],array_column($buttons,'text'));
        self::assertSame(['🗑️ Удалить'=>'danger'],array_column($buttons,'style','text'));
        $this->tap($edit,'Сумма:');
        $this->send('75');
        $this->tap($edit,'Удалить');
        self::assertStringContainsString('Удалить операцию?',$this->messages[$edit]['text']);
        self::assertStringContainsString('Расход: 20',$this->messages[$edit]['text']);
        self::assertNotContains(['apply'],$this->chat->dialog()['keys']);
        $this->tap($edit,'Дубль');
        $stale = $this->key($edit,'Да, удалить');
        $this->tap($edit,'Вернуться');
        self::assertStringContainsString('Расход: 75',$this->messages[$edit]['text']);
        $this->tap($edit,'Удалить');
        $this->send('Внесли дважды с разных телефонов',$edit);
        self::assertStringContainsString('Причина: Внесли дважды',$this->messages[$edit]['text']);
        $yes = $this->key($edit,'Да, удалить');
        self::assertSame(0,$this->send($stale));
        self::assertSame(0,$this->send(['id'=>$id]+$yes));
        $this->send('Да, верно!');
        $this->send(['voice'=>['file_id'=>'demo']]);
        self::assertSame(1,$this->calls);
        self::assertSame('-2000',$read->lines($op)[0]['minor']);
        $menu = $this->send($yes);
        $this->key($menu,'Расход');
        self::assertStringStartsWith('🗑️ Удалено',$this->messages[$id]['text']);
        self::assertSame([],$this->messages[$id]['reply_markup']['inline_keyboard']);
        self::assertSame([],$this->messages[$edit]['reply_markup']['inline_keyboard']);
        self::assertSame([],$read->lines($op));
        self::assertSame(0,$this->send($yes));
        self::assertSame([['reason'=>'Внесли дважды с разных телефонов','actor_id'=>'u2']],
            $this->db->fetchAllAssociative("SELECT reason,actor_id FROM history WHERE op=? AND action='void'",[$op]));
        $reply = $this->send('Не 20, а 25',$id);
        self::assertStringContainsString('удалена',$this->messages[$reply]['text']);
        self::assertSame([],$read->lines($op));
    }

    public function testChangedOperationAndRevokedAccessBlockDelete(): void
    {
        $id = $this->send('20 замороженное');
        $this->tap($id,'Применить');
        $edit = $this->tap($id,'Редактировать');
        $this->tap($edit,'Удалить');
        $this->tap($edit,'Ошибка ввода');
        $op = $this->chat->receipt($id)['op'];
        $read = new Reports($this->db,'Europe/Berlin');
        $current = $read->operation($op,false);
        $current['lines'][0]['note'] = 'Исправлено на сайте';
        $current['request'] = $this->db->fetchOne('SELECT gen_random_uuid()');
        (new Editor($this->db,'Europe/Berlin'))->run('save',$current);
        $this->tap($edit,'Да, удалить');
        self::assertStringContainsString('Удаление остановлено',$this->messages[$edit]['text']);
        self::assertNotContains(['delete'],$this->chat->dialog()['keys']);
        foreach (['Загрузить с сайта','Удалить','Дубль'] as $label) $this->tap($edit,$label);
        self::assertStringContainsString('Исправлено на сайте',$this->messages[$edit]['text']);
        $yes = $this->key($edit,'Да, удалить');
        $this->consent('personal',false);
        $this->consent('personal',true);
        $this->send($yes);
        Database::inBook($this->db,'personal',static function () use ($read,$op) {
            self::assertSame('Исправлено на сайте',$read->lines($op)[0]['note']);
        },true);
    }

    public function testCentsDoNotAutomaticallyChangeAnExpenseInLari(): void
    {
        $id = $this->send('/start');
        foreach (['Настройки','Валюта:','лари'] as $label) $this->tap($id,$label);
        $posted = $this->send('20 замороженное');
        $this->tap($posted,'Применить');
        $record = $this->chat->receipt($posted);
        $check = $this->send('Не 20, а 20 и 15 центов',$posted);
        self::assertStringContainsString('Проверь валюту',$this->messages[$check]['text']);
        self::assertSame($record,$this->chat->receipt($posted));
        $this->key($check,'Применить');
    }

    public function testTwoEligibleCardsBlockApplyDespiteModelGuess(): void
    {
        $id = $this->send('Кофе с карты четыре рубля');
        $state = $this->chat->dialog();
        self::assertSame('rub',$state['draft']['asset']);
        self::assertSame('',$state['draft']['account']);
        self::assertNotContains(['apply'],$state['keys']);
        self::assertStringContainsString('Выбери счёт',$this->messages[$id]['text']);
        $this->tap($id,'Счёт:');
        $this->tap($id,'Рублёвая карта');
        $this->key($id,'Применить');
    }

    public function testUnresolvedCardDoesNotDefaultToCash(): void
    {
        $id = $this->send('На карту пришла зарплата 1200');
        $state = $this->chat->dialog();
        self::assertSame('',$state['draft']['account']);
        self::assertNotContains(['apply'],$state['keys']);
        self::assertStringContainsString('Выбери счёт',$this->messages[$id]['text']);
        $this->tap($id,'Счёт:');
        $this->tap($id,'Основная карта');
        $this->key($id,'Применить');
    }

    public function testBudgetSwitchAndRevocationDuringRecognition(): void
    {
        $this->consent('other',true);
        $id = $this->send('/start');
        foreach (['Настройки','Основной бюджет','Личный бюджет'] as $label) $this->tap($id,$label);
        $id = $this->send('/start');
        self::assertStringContainsString('Личный бюджет',$this->messages[$id]['text']);
        foreach (['Настройки','Скрыть или вернуть','Скрыть: Личный'] as $label) $this->tap($id,$label);
        $id = $this->send('/start');
        self::assertStringContainsString('Другая книга',$this->messages[$id]['text']);
        foreach (['Настройки','Скрыть или вернуть','Вернуть: Личный','Назад','Главное меню','Сменить бюджет','Личный бюджет'] as $label) {
            $this->tap($id,$label);
        }
        $this->send('20 замороженное',null,fn()=>$this->consent('personal',false));
        self::assertSame(1,$this->calls);
        self::assertArrayNotHasKey('draft',$this->chat->dialog());
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM telegram_receipts'));
    }

    public function testOnlyVisibleBudgetHandlesFirstMessageWithoutPickingAgain(): void
    {
        $this->consent('other',true);
        $this->send('20 замороженное');
        self::assertSame(0,$this->calls);
        $other = array_find_key($this->chat->books(),static fn($book)=>$book['book']==='other');
        $this->chat->exclude($other,true);
        $this->chat->remember([]);
        $id = $this->send('20 замороженное');
        self::assertSame(1,$this->calls);
        self::assertStringContainsString('Личный бюджет',$this->messages[$id]['text']);
        $this->key($id,'Применить');
    }

    public function testNoTextRequestIfConsentIsRevokedDuringTranscription(): void
    {
        $this->send(['voice'=>['file_id'=>'demo']],null,fn()=>$this->consent('personal',true,false));
        self::assertSame(1,$this->calls);
        self::assertArrayNotHasKey('draft',$this->chat->dialog());
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM telegram_receipts'));
    }

    public function testOnlyVerifiedPrivateSenderGetsGuidanceBeforeBudgetConsent(): void
    {
        $this->consent('personal',false);
        $message = static fn($chat,$id,$date,$type='private')=>['update_id'=>$id,'message'=>[
            'chat'=>['id'=>$chat,'type'=>$type],'from'=>['id'=>$chat,'first_name'=>" Ира\n",'is_bot'=>false],
            'date'=>$date,'message_id'=>$id,'text'=>'/start']];
        $now = time();
        $batch = [$message(777,1,$now),$message(1234,2,1),$message(1234,3,$now,'group'),$message(1234,4,$now)];
        $replies = [];
        $http = static function ($url,$fields) use ($batch,&$replies) {
            if (basename($url)==='getUpdates') return [200,json_encode(['ok'=>true,'result'=>$batch])];
            self::assertSame('sendMessage',basename($url));
            $replies[] = $fields;
            return [200,'{"ok":true,"result":{"message_id":5}}'];
        };
        (new TelegramWorker($this->db,$this->settings,$this->ai,$http,$this->model(...)))->poll();
        self::assertCount(1,$replies);
        self::assertSame(4,$replies[0]['reply_parameters']['message_id']);
        self::assertStringStartsWith('Привет, Ира!',$replies[0]['text']);
        self::assertStringContainsString('Я в бюджете → Предпочтения',$replies[0]['text']);
        self::assertStringContainsString('Разрешить доступ',$replies[0]['text']);
        self::assertStringNotContainsString('Личный бюджет',$replies[0]['text']);
        self::assertArrayNotHasKey('reply_markup',$replies[0]);
        self::assertSame(0,$this->calls);
        self::assertSame([],$this->chat->dialog());
    }

    public function testReceiptLinkWithoutPhotoIsRecognizedBeforeTextAndCanReplyToAnExpense(): void
    {
        $id = $this->send('20 замороженное');
        $this->tap($id,'Применить');
        $saved = $this->chat->receipt($id);
        $calls = $this->calls;
        $link = 'https://mapr.tax.gov.me/ic/#/verify/?tin=00000000&iic='.str_repeat('A',32)
            .'&crtd=2026-03-01T13:10:25%2001:00&prc=20';
        $sent = $this->send($link,$id);
        self::assertStringContainsString('Чек прикреплён к расходу',$this->messages[$sent]['text']);
        $copy = $this->send(str_replace(['verify/?','%20'],['verify?','%2B'],$link));
        self::assertStringContainsString('Чек уже есть',$this->messages[$copy]['text']);
        self::assertSame($calls,$this->calls);
        Database::inBook($this->db,'personal',static function ($db) use ($saved) {
            self::assertSame([$saved['op']],$db->fetchFirstColumn('SELECT op FROM receipts'));
            self::assertSame(0,$db->fetchOne('SELECT count(*) FROM receipt_files'));
        },true);
    }

    public function testReceiptAlbumKeepsPurchaseAcrossUpdatesAndBudgetSwitch(): void
    {
        $id = $this->send('20 замороженное');
        $this->tap($id,'Применить');
        $saved = $this->chat->receipt($id);
        $this->consent('other',true);
        $this->chat->setMain(array_find_key($this->chat->books(),static fn($b)=>$b['book']==='other'));
        $this->chat->remember([]);
        $photo = static fn($n,$extra=[])=>['update_id'=>$n,'message'=>['chat'=>['id'=>1234,'type'=>'private'],
            'from'=>['id'=>1234,'is_bot'=>false],'date'=>time(),'message_id'=>$n,'media_group_id'=>'album',
            'photo'=>[['file_id'=>'small'],['file_id'=>'page'.$n]]]+$extra];
        $batch = [$photo(51,['reply_to_message'=>['message_id'=>$id,'from'=>['id'=>100]]])];
        $downloads = $replies = [];
        $http = static function ($url,$fields) use (&$batch,&$downloads,&$replies) {
            $method = basename($url);
            if ($method==='file.png') {
                return [200,base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=')];
            }
            if ($method==='getFile') $downloads[] = $fields['file_id'];
            if ($method==='sendMessage') $replies[] = $fields['text'];
            $response = match ($method) {
                'getUpdates'=>$batch,
                'getFile'=>['file_path'=>'photos/file.png'],
                'sendMessage'=>['message_id'=>55],
            };
            return [200,json_encode(['ok'=>true,'result'=>$response])];
        };
        $worker = new TelegramWorker($this->db,$this->settings,$this->ai,$http);
        $worker->poll();
        $batch = [$photo(52)];
        $worker->poll();
        self::assertSame([],$downloads);
        $this->db->executeStatement("UPDATE telegram_albums SET updated=clock_timestamp()-interval '4 seconds'");
        $worker->poll();
        $worker->poll();
        self::assertSame(['page51','page52'],$downloads);
        self::assertCount(1,$replies);
        self::assertStringContainsString('Чек прикреплён к расходу · Личный бюджет',$replies[0]);
        Database::inBook($this->db,'personal',static function ($db) use ($saved) {
            self::assertSame([$saved['op']],$db->fetchFirstColumn('SELECT op FROM receipts'));
            self::assertSame([1,2],$db->fetchFirstColumn('SELECT page FROM receipt_files ORDER BY page'));
        },true);
        Database::inBook($this->db,'other',static fn($db)=>self::assertSame(0,$db->fetchOne('SELECT count(*) FROM receipts')),true);
    }

    public function testNoReceiptIfAccessRevokedDuringDownload(): void
    {
        $event = ['pages'=>[['file_id'=>'image']],'id'=>20,'date'=>time()];
        $input = fn()=>new TelegramDialog($this->db,$this->chat,$this->ai,$event);
        $download = $input()->respond();
        $result = $download(static fn()=>'',static fn()=>'%PDF-1.6');
        $this->consent('personal',false);
        $input()->respond($result);
        Database::inBook($this->db,'personal',static fn($db)=>self::assertSame(0,$db->fetchOne('SELECT count(*) FROM receipts')),true);
    }

    public function testPollingIgnoresStrangersAndRetriesDeliveryWithoutReposting(): void
    {
        $message = static fn($chat,$id,$body)=>['update_id'=>$id,'message'=>['chat'=>['id'=>$chat,'type'=>'private'],
            'from'=>['id'=>$chat,'is_bot'=>false],'date'=>time(),'message_id'=>$id]+$body];
        $batch = [$message(777,1,['text'=>'/start']),$message(1234,2,['photo'=>[]]),
            $message(1234,3,['voice'=>['file_id'=>'demo','file_size'=>4,'duration'=>2]])];
        $calls = [];
        $blocked = true;
        $messageIds = [4,17];
        $send = static function ($url,$fields) use (&$batch,&$calls,&$blocked,&$messageIds) {
            $method = basename($url);
            $calls[] = [$method,$fields];
            if ($method==='file.oga') return [200,'OggS'];
            if ($method==='editMessageText' && $blocked) {
                $blocked = false;
                return [429,'{"ok":false,"parameters":{"retry_after":17}}'];
            }
            $result = match ($method) {
                'getUpdates'=>$batch,
                'getFile'=>['file_path'=>'voice/file.oga'],
                'sendMessage'=>['message_id'=>array_shift($messageIds)],
                'editMessageText'=>['message_id'=>$fields['message_id']],
            };
            return [200,json_encode(['ok'=>true,'result'=>$result])];
        };
        $worker = new TelegramWorker($this->db,$this->settings,$this->ai,$send,$this->model(...));
        self::assertTrue($worker->poll());
        self::assertSame(['getUpdates','getFile','file.oga','sendMessage'],array_column($calls,0));
        self::assertSame(1234,$calls[3][1]['chat_id']);
        self::assertSame(4,$this->chat->dialog()['message']);
        $batch = [$message(1234,5,['text'=>'Да, верно'])];
        try {
            $worker->poll();
            self::fail('Доставка должна остаться в очереди.');
        } catch (Problem $e) {
            self::assertSame(429,$e->getCode());
            self::assertSame(17,$e->fields['retry']);
        }
        $version = $this->chat->receipt(4)['version'];
        self::assertSame(6,$this->db->fetchOne('SELECT next_update FROM telegram_offsets'));
        self::assertSame(1,$this->db->fetchOne('SELECT count(*) FROM telegram_outbox'));
        $worker->poll();
        self::assertSame('editMessageText',$calls[6][0]);
        self::assertSame(4,$calls[6][1]['message_id']);
        self::assertSame('sendMessage',$calls[7][0]);
        self::assertSame(17,$this->chat->dialog()['message']);
        self::assertNull($this->chat->receipt(17));
        self::assertSame(6,$calls[8][1]['offset']);
        self::assertSame($version,$this->chat->receipt(4)['version']);
        self::assertSame(1,$this->db->fetchOne("SELECT count(*) FROM history WHERE action='create'"));
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM telegram_outbox'));
    }

    public function testBlockedReplacementDoesNotStallOtherChats(): void
    {
        $id = $this->send('/start');
        $key = $this->key($id,'Расход');
        $batch = [['update_id'=>1,'callback_query'=>['id'=>'callback','from'=>['id'=>1234,'is_bot'=>false],
            'message'=>['message_id'=>$id,'chat'=>['id'=>1234,'type'=>'private'],'from'=>['id'=>100]],'data'=>$key['data']]]];
        $calls = [];
        $send = static function ($url,$fields) use ($batch,&$calls) {
            $calls[] = $method = basename($url);
            return match ($method) {
                'getUpdates'=>[200,json_encode(['ok'=>true,'result'=>$batch])],
                'answerCallbackQuery'=>[200,'{"ok":true,"result":true}'],
                'editMessageText'=>[400,'{"description":"Bad Request: message to edit not found"}'],
                'sendMessage'=>[403,'{}'],
            };
        };
        $worker = new TelegramWorker($this->db,$this->settings,$this->ai,$send);
        self::assertTrue($worker->poll());
        self::assertSame(['getUpdates','answerCallbackQuery','editMessageText','sendMessage'],$calls);
        self::assertTrue($this->db->fetchOne('SELECT blocked FROM telegram_contacts'));
        self::assertSame([],$this->chat->dialog());
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM telegram_outbox'));
    }

    public function testPendingResponseDoesNotSurviveRevocationAndNewConsent(): void
    {
        $calls = [];
        $send = static function ($url,$fields) use (&$calls) {
            $calls[] = $method = basename($url);
            if ($method==='sendMessage') return [503,'{}'];
            $batch = [['update_id'=>3,'message'=>['message_id'=>5,'date'=>time(),'from'=>['id'=>1234,'is_bot'=>false],
                'chat'=>['id'=>1234,'type'=>'private'],'text'=>'/start']]];
            return [200,json_encode(['ok'=>true,'result'=>$batch])];
        };
        $worker = new TelegramWorker($this->db,$this->settings,$this->ai,$send);
        try {
            $worker->poll();
            self::fail('Доставка должна остаться в очереди.');
        } catch (Problem $e) { self::assertSame(503,$e->getCode()); }
        $this->consent('personal',false);
        $this->consent('personal',true,true);
        $worker->poll();
        self::assertSame(['getUpdates','sendMessage','getUpdates'],$calls);
        self::assertSame(0,$this->db->fetchOne('SELECT count(*) FROM telegram_outbox'));
    }
}

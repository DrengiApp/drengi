<?php
declare(strict_types=1);

namespace Drengi;

/** Inline keyboards. Only opaque, single-screen keys travel through callback_data. */
final class TelegramScreen
{
    private const PAGE = 8;
    private const ICONS = ['expense'=>'💸','income'=>'💰','transfer'=>'🔁','exchange'=>'🔄'];
    private const MONTHS = [1=>'января','февраля','марта','апреля','мая','июня','июля','августа','сентября','октября','ноября','декабря'];
    private const CITIES = [
        'Europe/Belgrade'=>'Белград','Europe/Berlin'=>'Берлин','Asia/Jerusalem'=>'Иерусалим','Europe/London'=>'Лондон',
        'Europe/Moscow'=>'Москва','America/New_York'=>'Нью-Йорк','Europe/Paris'=>'Париж','Europe/Podgorica'=>'Подгорица',
        'Europe/Sofia'=>'София','Europe/Istanbul'=>'Стамбул','Asia/Tbilisi'=>'Тбилиси','Asia/Tokyo'=>'Токио','Europe/Helsinki'=>'Хельсинки',
    ];
    public const INPUTS = [
        'amount'=>'Введи сумму, например 3,50 или 2 × 3.50 + 1.',
        'received'=>'Введи сумму зачисления.',
        'fee'=>'Введи сумму комиссии.',
        'note'=>'Напиши примечание.',
        'when'=>'Введи дату и время, например 25.12.2026 18:30. Можно указать только дату или время.',
    ];

    private static function clean(string $value, int $limit=140): string
    {
        $text = trim(preg_replace('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}]+/u',' ',$value));
        return mb_strlen($text)>$limit ? '…'.mb_substr($text,1-$limit) : $text;
    }

    public static function heard(string $text): string
    {
        return '🎙 Распознано: «'.self::clean($text,300).'»';
    }

    public static function welcome(string $name): string
    {
        $name = self::clean($name,64);
        $hello = $name!=='' ? "Привет, $name!" : 'Привет!';
        return $hello."\n\nВыбери бюджет в Дреньгах и открой «Настройки → Я в бюджете → Предпочтения».\n\n".
            "В разделе «Личный чат» отметь «Разрешить управление бюджетом» и нажми «Разрешить доступ».\n\n".
            'Затем отправь мне /start.';
    }

    // Telegram counts entity offsets and lengths in UTF-16 code units, including for emoji.
    private static function entity(string $type, string $before, string $value): array
    {
        $units = static fn($s)=>intdiv(strlen(mb_convert_encoding($s,'UTF-16LE','UTF-8')),2);
        return ['type'=>$type,'offset'=>$units($before),'length'=>$units($value)];
    }

    public static function render(array &$state, string $text, array $rows, array $entities=[]): array
    {
        $state['keys'] = $keyboard = [];
        foreach ($rows as $row) {
            $buttons = [];
            foreach ($row as $action) {
                $label = array_shift($action);
                if (isset($action['url'])) {
                    $buttons[]=['text'=>$label,'url'=>$action['url']];
                    continue;
                }
                $key = bin2hex(random_bytes(10));
                $button = ['text'=>self::clean($label,60) ?: '…','callback_data'=>$key];
                if (isset($action['style'])) {
                    $button['style'] = $action['style'];
                    unset($action['style']);
                }
                $state['keys'][$key] = $action;
                $buttons[] = $button;
            }
            $keyboard[] = $buttons;
        }
        return ['text'=>$text,'entities'=>$entities,'reply_markup'=>['inline_keyboard'=>$keyboard]];
    }

    private static function title(array $b): string
    {
        return self::clean($b['name']).', '.self::clean($b['profile']);
    }

    private static function kind(string $kind): string
    {
        return self::ICONS[$kind].' '.TelegramForm::KINDS[$kind];
    }

    public static function home(TelegramForm $form, bool $ai, ?string $url=null): array
    {
        $b = $form->budget;
        $defaults = $form->defaults();
        $choices = $form->choices();
        $account = self::clean($choices['account'][$defaults['account']]??'Выбери счёт');
        $asset = self::clean($form->assetName($defaults['asset']));
        $title = 'Бюджет: '.self::title($b);
        $text = "$title\n\n💳 Счёт: $account\n🪙 Валюта: $asset\n\n".
            ($ai ? 'Выбери операцию или опиши её текстом или голосом.' : 'Выбери операцию.');
        return [$text,[
            [[self::kind('expense'),'create','expense','style'=>'success'],[self::kind('income'),'create','income']],
            [[self::kind('transfer'),'create','transfer'],[self::kind('exchange'),'create','exchange']],
            [['💼 Сменить бюджет','books','switch'],['⚙️ Настройки','settings']],
            ...($url ? [[['Журнал за сегодня','url'=>$url]]] : []),
        ],[self::entity('bold','',$title)]];
    }

    public static function settings(TelegramForm $form, array $books): array
    {
        $defaults = $form->defaults();
        $choices = $form->choices();
        $main = array_find($books,static fn($b)=>$b['favorite'] && !$b['excluded']);
        $title = 'Настройки';
        $text = "$title\n\n⭐ Основной бюджет: ".($main ? self::title($main) : 'автоматически').
            "\n💼 Текущий бюджет: ".self::title($form->budget)."\n\nПо умолчанию в этом бюджете";
        return [$text,[
            [['💳 Счёт: '.self::clean($choices['account'][$defaults['account']]??'выбрать',48),'choose','defaultAccount']],
            [['🪙 Валюта: '.$form->assetName($defaults['asset']),'choose','defaultAsset']],
            [['⭐ Основной бюджет','books','main']],
            [['👁 Скрыть или вернуть бюджет','books','hide']],
            [['← Главное меню','home']],
        ],[self::entity('bold','',$title)]];
    }

    private static function page(array $rows, int $page, array $action): array
    {
        $total = (int)ceil(count($rows)/self::PAGE);
        $page = max(0,min($total-1,$page));
        $visible = array_slice($rows,$page*self::PAGE,self::PAGE);
        if ($total>1) {
            $nav = [];
            if ($page>0) $nav[] = ['← Ранее',...$action,$page-1];
            if ($page+1<$total) $nav[] = ['Ещё →',...$action,$page+1];
            $visible[] = $nav;
        }
        return $visible;
    }

    public static function books(array $books, ?string $active, string $mode, int $page): array
    {
        $text = match ($mode) {
            'switch'=>'Выбери бюджет на этот раз. Команда /start вернёт основной.',
            'main'=>'Какой бюджет открывать по команде /start?',
            'hide'=>'Нажми на бюджет, чтобы скрыть или вернуть его в чате. Разрешение на сайте сохранится.',
        };
        $rows = [];
        foreach ($books as $id=>$b) {
            if ($mode!=='hide' && $b['excluded']) continue;
            $mark = $mode==='hide' ? ($b['excluded'] ? '👁 Вернуть: ' : '🙈 Скрыть: ') :
                (($mode==='main' ? $b['favorite'] : $id===$active) ? '✅ ' : '💼 ');
            $rows[] = [[$mark.self::clean(self::title($b),45),'book',$mode,$id,$b['permission'],$page]];
        }
        $rows = self::page($rows,$page,['books',$mode]);
        if ($active) $rows[] = [[$mode==='switch'?'← Главное меню':'← Назад',$mode==='switch'?'home':'settings']];
        $title = !$active ? 'Все бюджеты скрыты' : match ($mode) {
            'switch'=>'Сменить бюджет','main'=>'Основной бюджет','hide'=>'Бюджеты в чате',
        };
        return [$title."\n\n".$text,$rows,[self::entity('bold','',$title)]];
    }

    private static function amount(TelegramForm $form, string $raw, string $asset): string
    {
        if ($raw==='') return '—';
        try {
            return $form->amount($raw,$asset);
        } catch (Problem) {
            return self::clean($raw).' ⚠';
        }
    }

    private static function time(TelegramForm $form, array $d): string
    {
        if ($d['when']===null) return 'сейчас';
        $date = \DateTimeImmutable::createFromFormat('!'.Clock::FORMAT,$d['when'],new \DateTimeZone('UTC'));
        if (!$date || $date->format(Clock::FORMAT)!==$d['when']) return 'проверь дату и время';
        $year = $date->format('Y')===substr($form->now,0,4) ? '' : $date->format(' Y');
        $city = self::CITIES[$d['zone']]??str_replace('_',' ',basename($d['zone']));
        $fold = isset($d['fold']) ? ($d['fold'] ? ' (второй час)' : ' (первый час)') : '';
        return $date->format('H:i j').' '.self::MONTHS[(int)$date->format('n')].$year.', '.$city.$fold;
    }

    private static function money(TelegramForm $form, string $raw, string $asset): string
    {
        $amount = self::amount($form,$raw,$asset);
        return $asset==='' ? $amount : $amount.($raw===''?' ':"\u{a0}").self::clean($form->assetName($asset));
    }

    private static function summary(TelegramForm $form, array $d, string $lead=''): array
    {
        $f = $form->describe($d);
        $kind = $d['kind'];
        $rows = $entities = [];
        if ($lead!=='') {
            $rows[] = $lead."\n";
            $entities[] = self::entity('bold','',explode("\n",$lead,2)[0]);
        }
        $rows[] = '💼 '.self::title($form->budget);
        if (isset($d['original'])) $rows[] = self::kind($d['original']['kind']).' → '.self::kind($kind);
        $rows[] = self::kind($kind).': '.self::money($form,$d['amount'],$d['asset']);
        $rows[] = ($kind==='transfer' ? '📤 Откуда' : '💳 Счёт').': '.self::clean($f['account'] ?: '—');
        if (TelegramForm::paired($d)) {
            if ($kind==='transfer') $rows[] = '📥 Куда: '.self::clean($f['toAccount'] ?: '—');
            if ($d['toAsset']!==null) $rows[] = '💵 Зачислить: '.self::money($form,$d['received'],$d['toAsset']);
            if ($d['fee']!=='') {
                $rows[] = '🧾 Комиссия: '.self::money($form,$d['fee'],$d['feeAsset']??$d['asset']);
                $rows[] = '💳 Счёт комиссии: '.self::clean($f['feeAccount'] ?: '—');
                $rows[] = '📂 Категория комиссии: '.self::clean($f['feeRef'] ?: '—');
            }
        } else {
            $rows[] = ($kind==='income'?'📥 Источник':'📂 Категория').': '.self::clean($f['ref'] ?: '—');
        }
        if ($d['tags']) {
            $tags = $form->choices()['tag'];
            $rows[] = '🏷️ Теги: '.self::clean(implode(', ',array_map(static fn($id)=>$tags[$id]??'архив',$d['tags'])),250);
        }
        $rows[] = '🕒 Время: '.self::time($form,$d);
        $text = implode("\n",$rows);
        foreach (['note'=>'Примечание','feeNote'=>'Примечание к комиссии'] as $field=>$label) {
            if ($field==='feeNote' && $d['fee']==='') continue;
            $note = self::clean($d[$field],$field==='note'?500:300);
            if ($note==='') continue;
            $text .= "\n📝 $label: ";
            $entities[] = self::entity('italic',$text,$note);
            $text .= $note;
        }
        foreach ($d['externalLinks']??[] as $i=>$link) {
            if ($i===5) { $text.="\nЕщё ссылок — ".(count($d['externalLinks'])-$i); break; }
            $text.="\n🔗 ";
            $label=self::linkName($link);
            if (strlen($link['url'])<=2048) $entities[]=self::entity('text_link',$text,$label)+['url'=>$link['url']];
            $text.=$label;
        }
        if ($d['recent']??false) $text .= "\n\nВалюта взята из последней операции в чате за час.";
        return [$text,$entities];
    }

    private static function linkName(array $link): string
    {
        return ($link['title']!=='' ? self::clean($link['title'],40).' · ' : '').self::clean(parse_url($link['url'],PHP_URL_HOST),48);
    }

    public static function posted(TelegramForm $form, array $d, bool $deleted=false): array
    {
        [$text,$entities] = self::summary($form,$d,$deleted ? '🗑️ Удалено' : '✅ Записано');
        $buttons=[];
        if (!$deleted) {
            $buttons[]=[['text'=>'✏️ Редактировать','callback_data'=>'edit']];
            $count=count($d['linked']??[])+($d['incomingCount']??0);
            if ($count) $text.="\n🔗 Связанных операций: ".$count;
            if (str_starts_with($d['web']??'','https://')) $buttons[]=[['text'=>'Открыть в Дреньгах','url'=>$d['web']]];
        }
        return ['text'=>$text,'entities'=>$entities,'reply_markup'=>['inline_keyboard'=>$buttons]];
    }

    public static function editor(TelegramForm $form, array $d, string $lead='', int $linkPage=0): array
    {
        $f = $form->describe($d);
        $kind = $d['kind'];
        [$text,$entities] = self::summary($form,$d,$lead);
        $account = self::clean($f['account'] ?: 'выбрать',44);
        $rows = [
            [[($kind==='transfer'?'📤 Откуда':'💳 Счёт').': '.$account,'choose','account']],
            [[self::ICONS[$kind].' Сумма: '.self::amount($form,$d['amount'],$d['asset']),'input','amount'],
                ['🪙 Валюта: '.$form->assetName($d['asset']),'choose','asset']],
        ];
        if (isset($d['op'])) {
            $kinds = [];
            foreach (TelegramForm::KINDS as $key=>$name) {
                if ($key!==$kind) $kinds[] = ['→ '.$name,'kind',$key];
            }
            array_unshift($rows,$kinds);
        }
        if (TelegramForm::paired($d)) {
            if ($kind==='transfer') $rows[] = [['📥 Куда: '.self::clean($f['toAccount'] ?: 'выбрать',44),'choose','toAccount']];
            $row = [['💵 Получить: '.$form->assetName($d['toAsset']??$d['asset']),'choose','toAsset']];
            if ($d['toAsset']!==null) $row[] = ['💵 Сумма: '.self::amount($form,$d['received'],$d['toAsset']),'input','received'];
            $rows[] = $row;
            $rows[] = [['🧾 Комиссия: '.($d['fee']!=='' ? $d['fee'] : 'нет'),'input','fee']];
            if ($d['fee']!=='') {
                $rows[] = [['💳 Счёт: '.self::clean($f['feeAccount'],36),'choose','feeAccount'],
                    ['🪙 Валюта: '.$form->assetName($d['feeAsset']??$d['asset']),'choose','feeAsset']];
                $rows[] = [['📂 Категория комиссии: '.self::clean($f['feeRef'] ?: 'выбрать',34),'choose','feeRef']];
            }
        } else {
            $rows[] = [[($kind==='income'?'📥 Источник':'📂 Категория').': '.self::clean($f['ref'] ?: 'выбрать',40),'choose','ref']];
        }
        $rows[] = [['🕒 Дата: '.self::time($form,$d),'input','when']];
        $rows[] = [['📝 Примечание'.($d['note']!==''?' ✅':''),'input','note'],['🏷️ Теги: '.count($d['tags']),'choose','tags']];
        $links=[];
        foreach ($d['linked']??[] as $url=>$label) {
            $links[] = [['✕ Снять связь · '.self::clean($label,40),'unlink',$url]];
        }
        foreach ($d['externalLinks']??[] as $i=>$link) {
            $links[]=[['✏️ '.self::linkName($link),'input','linkTitle:'.$i],['✕ Убрать','detachUrl',$i]];
        }
        array_push($rows,...self::page($links,$linkPage,['linkPage']));
        $code = null;
        try {
            $form->validate($d);
            $rows[] = [['✅ Применить','apply','style'=>'success']];
            $text .= "\n\nВсё верно?";
        } catch (Problem $e) {
            $text .= "\n\n".$e->getMessage();
            if (isset($e->fields['offsets'])) {
                $buttons = [];
                foreach ($e->fields['offsets'] as $i=>$offset) $buttons[] = ['🕒 UTC'.$offset,'fold',$i];
                $rows[] = $buttons;
            }
            $code = $e->fields['code']??null;
            if ($code==='version_conflict') $rows[] = [['🔄 Загрузить с сайта','reload']];
        }
        if (isset($d['op'])) {
            $row = [['← Отменить','cancel']];
            if (!in_array($code,['version_conflict','account_reconciled'],true)) {
                $row[] = ['🗑️ Удалить','delete','style'=>'danger'];
            }
            $rows[] = $row;
        } else {
            $rows[] = [['✖️ Отменить','cancel','style'=>'danger']];
        }
        return [$text,$rows,$entities];
    }

    public static function confirmCancel(TelegramForm $form, array $d): array
    {
        $warning = isset($d['op']) ? 'Правки пропадут. Сама операция останется.' : 'Черновик будет удалён.';
        [$text,$entities] = self::summary($form,$d,"Уверен?\n\n".$warning);
        $discard = ['Да, отменить','discard'];
        if (!isset($d['op'])) $discard['style'] = 'danger';
        return [$text,[[['← Вернуться','form'],$discard]],$entities];
    }

    public static function confirmDelete(TelegramForm $form, array $saved, ?string $reason): array
    {
        [$text,$entities] = self::summary($form,$saved,'Удалить операцию?');
        $back = ['← Вернуться','form'];
        if ($reason===null) {
            $text .= "\n\nВыбери причину для журнала или напиши свою.";
            $rows = [[['Дубль','delete','Дубль'],['Ошибка ввода','delete','Ошибка ввода']],[$back]];
        } else {
            $text .= "\n\nПричина: ".self::clean($reason,500);
            $rows = [[$back,['Да, удалить','void',$reason,'style'=>'danger']]];
        }
        return [$text,$rows,$entities];
    }

    public static function picker(TelegramForm $form, ?array $d, string $field, int $page, ?array $filter=null,
        bool $ai=false, string $hint=''): array
    {
        $default = str_starts_with($field,'default');
        $d ??= $form->defaults();
        $options = $form->options($field,$d);
        $title = match ($field) {
            'defaultAccount','account','feeAccount'=>'💳 Выбери счёт',
            'defaultAsset','asset'=>'🪙 Выбери валюту',
            'toAccount'=>'📥 Куда перевести?',
            'toAsset'=>'💵 Валюта зачисления',
            'feeAsset'=>'🪙 Валюта комиссии',
            'ref'=>$d['kind']==='income' ? '📥 Выбери источник' : '📂 Выбери категорию',
            'feeRef'=>'📂 Категория комиссии',
            'tags'=>'🏷️ Выбери теги',
        };
        $text = $title."\n\n💼 ".self::title($form->budget);
        if ($field==='tags' && $d['tags']) {
            $text .= "\n✅ Выбрано: ".self::clean(implode(', ',array_map(static fn($id)=>$options[$id]??'архив',$d['tags'])),250);
        }
        if ($options) {
            $text .= $field==='tags' ? "\n\nНажми на теги или напиши их через запятую." :
                "\n\nНажми кнопку или напиши часть названия.";
            if ($ai) $text .= $field==='tags' ? ' Можно перечислить через «и» или голосом.' : ' Можно и голосом.';
            if ($ai && $field==='tags' && TelegramSearch::fitsPrompt($options)) {
                $text .= "\nДля поиска по смыслу нейросеть получит названия тегов.";
            }
        } else {
            $text .= "\nНет доступных вариантов. Проверь справочники на сайте.";
        }
        if ($hint!=='') $text .= "\n\n".$hint;
        if ($filter!==null) {
            $options = array_intersect_key($options,array_flip($filter['ids']));
            $text .= $options ? "\n\n🔎 Найдено: ".count($options) : "\n\nНичего не нашёл. Попробуй другое название.";
            if ($options && $filter['partial']) $text .= ' Не всё нашёл. Уточни остальные названия.';
        }
        if (in_array($field,['asset','defaultAsset','toAsset','feeAsset'],true)) {
            foreach ($options as $id=>$name) $options[$id] = $form->assetName((string)$id);
        }
        $rows = [];
        foreach ($options as $id=>$name) {
            $id = (string)$id;
            $on = $field==='tags' ? in_array($id,$d['tags'],true) : $id===match ($field) {
                'defaultAccount'=>$d['account'],'defaultAsset'=>$d['asset'],'toAsset','feeAsset'=>$d[$field]??$d['asset'],
                'feeAccount'=>$d[$field]??$d['account'],default=>$d[$field],
            };
            $rows[] = [[($on?'✅ ':'').self::clean($name,50),'pick',$field,$id,$page]];
        }
        $rows = self::page($rows,$page,['choose',$field]);
        if ($filter!==null) $rows[] = [['📋 Весь список','choose',$field]];
        $rows[] = [$field==='tags' ? ['Готово →','form','style'=>'success'] : ['← Назад',$default?'settings':'form']];
        return [$text,$rows,[self::entity('bold','',$title)]];
    }

    public static function prompt(TelegramForm $form, array $d, string $field, string $error=''): array
    {
        $rows = [];
        if (str_starts_with($field,'linkTitle:')) {
            $link=$d['externalLinks'][(int)substr($field,10)];
            if ($link['title']!=='') $rows[]=[['Убрать название','clear',$field]];
            $rows[]=[['← Назад','form']];
            $address=$link['url'];
            if (strlen($address)>1000) $address=substr($address,0,500).'…'.substr($address,-100);
            return [trim("Напиши название ссылки.\n".$address."\n".$error),$rows];
        }
        if (in_array($field,['fee','note'],true) && $d[$field]!=='') $rows[] = [['🗑 Убрать','clear',$field,'style'=>'danger']];
        if ($field==='when' && $d['when']!==null) $rows[] = [['🕒 Сейчас','now']];
        $rows[] = [['← Назад','form']];
        [$text,$entities] = self::summary($form,$d);
        $icon = match ($field) {
            'amount'=>self::ICONS[$d['kind']],'received'=>'💵','fee'=>'🧾','when'=>'🕒','note'=>'📝',
        };
        $text .= "\n\n".$icon.' '.self::INPUTS[$field];
        return [$error==='' ? $text : $text."\n".$error,$rows,$entities];
    }
}

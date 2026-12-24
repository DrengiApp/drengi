<?php
declare(strict_types=1);

namespace Drengi;

/** Inline keyboards. Only opaque, single-screen keys travel through callback_data. */
final class TelegramScreen
{
    private const PAGE = 8;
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
        return 'Распознано · «'.self::clean($text,300).'»';
    }

    public static function welcome(string $name): string
    {
        $name = self::clean($name,64);
        $hello = $name!=='' ? "Привет, $name!" : 'Привет!';
        return $hello."\n\nВыбери бюджет в Дреньгах и открой «Настройки → Я в бюджете → Предпочтения».\n\n".
            "В разделе «Личный чат» отметь «Разрешить управление бюджетом» и нажми «Разрешить доступ».\n\n".
            'Затем отправь мне /start.';
    }

    public static function render(array &$state, string $text, array $rows): array
    {
        $state['keys'] = $keyboard = [];
        foreach ($rows as $row) {
            $buttons = [];
            foreach ($row as $action) {
                $label = array_shift($action);
                $key = bin2hex(random_bytes(10));
                $state['keys'][$key] = $action;
                $buttons[] = ['text'=>self::clean($label,60) ?: '…','callback_data'=>$key];
            }
            $keyboard[] = $buttons;
        }
        return ['text'=>$text,'reply_markup'=>['inline_keyboard'=>$keyboard]];
    }

    private static function title(array $b): string
    {
        return self::clean($b['name']).' · '.self::clean($b['profile']);
    }

    public static function home(TelegramForm $form, bool $ai): array
    {
        $b = $form->budget;
        $defaults = $form->defaults();
        $choices = $form->choices();
        $account = self::clean($choices['account'][$defaults['account']]??'Выбери счёт');
        $asset = self::clean($choices['asset'][$defaults['asset']]??'Выбери валюту');
        $text = "Бюджет · ".self::clean($b['name'])."\nУчастник · ".self::clean($b['profile'])."\n\n$account · $asset\n".
            ($ai ? 'Выбери операцию или опиши её текстом или голосом.' : 'Выбери операцию.');
        return [$text,[
            [['Расход','create','expense'],['Доход','create','income']],
            [['Перевод','create','transfer'],['Обмен','create','exchange']],
            [['Сменить бюджет','books','switch'],['Настройки','settings']],
        ]];
    }

    public static function settings(TelegramForm $form, array $books): array
    {
        $defaults = $form->defaults();
        $choices = $form->choices();
        $main = array_find($books,static fn($b)=>$b['favorite'] && !$b['excluded']);
        $text = "Настройки Telegram\nОсновной бюджет · ".($main ? self::title($main) : 'автоматически').
            "\n\n".self::title($form->budget)."\nЗначения по умолчанию для чата";
        return [$text,[
            [['Счёт: '.($choices['account'][$defaults['account']]??'выбрать'),'choose','defaultAccount']],
            [['Валюта: '.($choices['asset'][$defaults['asset']]??'выбрать'),'choose','defaultAsset']],
            [['Основной бюджет','books','main']],
            [['Скрыть или вернуть бюджет','books','hide']],
            [['Главное меню','home']],
        ]];
    }

    private static function page(array $rows, int $page, array $action): array
    {
        $total = (int)ceil(count($rows)/self::PAGE);
        $page = max(0,min($total-1,$page));
        $visible = array_slice($rows,$page*self::PAGE,self::PAGE);
        if ($total>1) {
            $nav = [];
            if ($page>0) $nav[] = ['‹ Назад',...$action,$page-1];
            if ($page+1<$total) $nav[] = ['Ещё ›',...$action,$page+1];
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
            $mark = $mode==='hide' ? ($b['excluded'] ? 'Вернуть · ' : 'Скрыть · ') :
                (($mode==='main' ? $b['favorite'] : $id===$active) ? '✓ ' : '');
            $rows[] = [[$mark.self::title($b),'book',$mode,$id,$b['permission'],$page]];
        }
        $rows = self::page($rows,$page,['books',$mode]);
        if ($active) $rows[] = [['Назад',$mode==='switch'?'home':'settings']];
        else $text = "Все бюджеты скрыты.\n".$text;
        return [$text,$rows];
    }

    private static function amount(TelegramForm $form, string $raw, string $asset): string
    {
        if ($raw==='') return 'не указана';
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

    private static function summary(TelegramForm $form, array $d): string
    {
        $f = $form->describe($d);
        $kind = $d['kind'];
        $sum = self::amount($form,$d['amount'],$d['asset']);
        $rows = [self::title($form->budget),TelegramForm::KINDS[$kind].' · '.$sum.' '.self::clean($f['asset'] ?: '—'),
            ($kind==='transfer' ? 'Откуда' : 'Счёт').' · '.self::clean($f['account'] ?: '—')];
        if (TelegramForm::paired($d)) {
            if ($kind==='transfer') $rows[] = 'Куда · '.self::clean($f['toAccount'] ?: '—');
            if ($d['toAsset']!==null) $rows[] = 'Зачислить · '.self::amount($form,$d['received'],$d['toAsset']).' '.self::clean($f['toAsset'] ?: '—');
            if ($d['fee']!=='') {
                $rows[] = 'Комиссия · '.self::amount($form,$d['fee'],$d['feeAsset']??$d['asset']).' '.self::clean($f['feeAsset']).
                    ' · '.self::clean($f['feeAccount']).' · '.self::clean($f['feeRef'] ?: '—');
                if ($d['feeNote']!=='') $rows[] = 'К комиссии · '.self::clean($d['feeNote'],300);
            }
        } else {
            $rows[] = ($kind==='income'?'Источник':'Категория').' · '.self::clean($f['ref'] ?: '—');
        }
        if ($d['note']!=='') $rows[] = 'Примечание · '.self::clean($d['note'],500);
        if ($d['tags']) {
            $tags = $form->choices()['tag'];
            $rows[] = 'Теги · '.self::clean(implode(', ',array_map(static fn($id)=>$tags[$id]??'архив',$d['tags'])),250);
        }
        $rows[] = '🕒 Время: '.self::time($form,$d);
        if ($d['recent']??false) $rows[] = 'Валюта взята из последней операции в чате за час.';
        return implode("\n",$rows);
    }

    public static function posted(TelegramForm $form, array $d): array
    {
        return ['text'=>"✓ Записано\n".self::summary($form,$d),'reply_markup'=>['inline_keyboard'=>[
            [['text'=>'Редактировать','callback_data'=>'edit'],['text'=>'Новая операция','callback_data'=>'new']],
        ]]];
    }

    public static function editor(TelegramForm $form, array $d, string $lead=''): array
    {
        $f = $form->describe($d);
        $kind = $d['kind'];
        $text = ($lead!=='' ? $lead."\n\n" : '').self::summary($form,$d);
        $account = self::clean($f['account'] ?: 'выбрать',34);
        $rows = [
            [[($kind==='transfer'?'Откуда':'Счёт').': '.$account,'choose','account']],
            [['Сумма: '.self::amount($form,$d['amount'],$d['asset']),'input','amount'],['Валюта: '.($f['asset'] ?: '—'),'choose','asset']],
        ];
        if (TelegramForm::paired($d)) {
            if ($kind==='transfer') $rows[] = [['Куда: '.($f['toAccount'] ?: 'выбрать'),'choose','toAccount']];
            $row = [['Получить: '.($f['toAsset'] ?: 'валюта'),'choose','toAsset']];
            if ($d['toAsset']!==null) $row[] = ['Сумма: '.self::amount($form,$d['received'],$d['toAsset']),'input','received'];
            $rows[] = $row;
            $rows[] = [['Комиссия: '.($d['fee']!=='' ? $d['fee'] : 'нет'),'input','fee']];
            if ($d['fee']!=='') {
                $rows[] = [['Счёт: '.$f['feeAccount'],'choose','feeAccount'],['Валюта: '.$f['feeAsset'],'choose','feeAsset']];
                $rows[] = [['Категория комиссии: '.($f['feeRef'] ?: 'выбрать'),'choose','feeRef']];
            }
        } else {
            $rows[] = [[($kind==='income'?'Источник':'Категория').': '.($f['ref'] ?: 'выбрать'),'choose','ref']];
        }
        $rows[] = [['Примечание'.($d['note']!==''?' ✓':''),'input','note'],['Теги: '.count($d['tags']),'choose','tags']];
        $rows[] = [['🕒 Дата: '.self::time($form,$d),'input','when']];
        try {
            $form->validate($d);
            $rows[] = [['Применить','apply']];
            $text .= "\n\nВсё верно?";
        } catch (Problem $e) {
            $text .= "\n\n".$e->getMessage();
            if (isset($e->fields['offsets'])) {
                $buttons = [];
                foreach ($e->fields['offsets'] as $i=>$offset) $buttons[] = ['UTC'.$offset,'fold',$i];
                $rows[] = $buttons;
            }
            if (($e->fields['code']??null)==='version_conflict') $rows[] = [['Загрузить с сайта','reload']];
        }
        $rows[] = [['Отменить','cancel']];
        return [$text,$rows];
    }

    public static function confirmCancel(TelegramForm $form, array $d): array
    {
        $warning = isset($d['op']) ? 'Правки пропадут. Сама операция останется.' : 'Черновик будет удалён.';
        return ["Уверен?\n\n".$warning."\n\n".self::summary($form,$d),[
            [['← Вернуться','form'],['Да, отменить','discard']],
        ]];
    }

    public static function picker(TelegramForm $form, ?array $d, string $field, int $page): array
    {
        $default = str_starts_with($field,'default');
        $d ??= $form->defaults();
        $items = $form->choices();
        [$title,$options] = match ($field) {
            'defaultAccount','account','feeAccount'=>['Выбери счёт',$items['account']],
            'defaultAsset','asset'=>['Выбери валюту',$form->allowed($d['account'])],
            'toAccount'=>['Куда перевести?',array_diff_key($items['account'],[$d['account']=>true])],
            'toAsset'=>['Валюта зачисления',$form->allowed($d['kind']==='exchange' ? $d['account'] : $d['toAccount'])],
            'feeAsset'=>['Валюта комиссии',$form->allowed($d['feeAccount']??$d['account'])],
            'ref'=>$d['kind']==='income' ? ['Выбери источник',$items['source']] : ['Выбери категорию',$items['category']],
            'feeRef'=>['Категория комиссии',$items['category']],
            'tags'=>['Выбери теги',$items['tag']],
        };
        if ($field==='toAsset' && $d['kind']==='exchange') unset($options[$d['asset']]);
        $rows = [];
        foreach ($options as $id=>$name) {
            $id = (string)$id;
            $on = $field==='tags' ? in_array($id,$d['tags'],true) : $id===match ($field) {
                'defaultAccount'=>$d['account'],'defaultAsset'=>$d['asset'],'toAsset','feeAsset'=>$d[$field]??$d['asset'],
                'feeAccount'=>$d[$field]??$d['account'],default=>$d[$field],
            };
            $rows[] = [[($on?'✓ ':'').self::clean($name,50),'pick',$field,$id,$page]];
        }
        if (!$rows) $title .= "\nНет доступных вариантов. Проверь справочники на сайте.";
        $rows = self::page($rows,$page,['choose',$field]);
        $rows[] = [[$field==='tags'?'Готово':'Назад',$default?'settings':'form']];
        return [self::title($form->budget)."\n".$title,$rows];
    }

    public static function prompt(TelegramForm $form, array $d, string $field, string $error=''): array
    {
        $rows = [];
        if (in_array($field,['fee','note'],true) && $d[$field]!=='') $rows[] = [['Убрать','clear',$field]];
        if ($field==='when' && $d['when']!==null) $rows[] = [['🕒 Сейчас','now']];
        $rows[] = [['Назад','form']];
        $text = self::summary($form,$d)."\n\n".self::INPUTS[$field];
        return [$error==='' ? $text : $text."\n".$error,$rows];
    }
}

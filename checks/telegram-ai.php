<?php
declare(strict_types=1);

// Optional paid evaluation. No database or Telegram connection; synthetic examples only.
use Drengi\{AiClient,Problem,TelegramAmount,TelegramIntent};

require dirname(__DIR__).'/vendor/autoload.php';
$token = getenv('OPENAI_API_KEY');
if (!$token) exit("Set OPENAI_API_KEY for this optional live check.\n");
$model = $argv[1]??AiClient::DEFAULTS['model'];
$client = new AiClient(compact('token','model')+AiClient::DEFAULTS);
$choices = [
    'account'=>['cash'=>'Мои счета / Нал Ира','card'=>'Мои счета / Revolut Ira','bank'=>'Банк / Карта','save'=>'Банк / Копилка'],
    'asset'=>['eur'=>'€ · EUR','gel'=>'лари · GEL','usd'=>'$ · USD','rub'=>'₽ · RUB','btc'=>'₿ · BTC'],
    'category'=>['food'=>'Продукты','cafe'=>'Кафе и рестораны','fun'=>'Баловство',
        'bus'=>'Транспорт','fee'=>'Комиссии','health'=>'Аптека','home'=>'Жильё и коммунальные услуги'],
    'source'=>['pay'=>'Зарплата','gift'=>'Подарки','interest'=>'Проценты по вкладам'],
];
$draft = ['kind'=>'expense','amount'=>'20','asset'=>'GEL','account'=>$choices['account']['cash'],'ref'=>'Баловство',
    'note'=>'Мороженое','when'=>'2026-12-23 09:14:00'];
$cases = [
    ['20 замороженное',['kind'=>'expense','amount'=>'20','ref'=>'fun','note'=>'Мороженое','asset'=>null,'account'=>null]],
    ['не, это евро с революта',['account'=>'card','asset'=>'eur','amount'=>null,'note'=>null,'ref'=>null,'when'=>null],$draft],
    ['ой, не 10, а 10 и 20 центов',['amount'=>'10.20','note'=>null,'ref'=>null],['amount'=>'10']+$draft],
    ['Вчера в 18:15 купил колбасу за 3 лари наличкой',['kind'=>'expense','amount'=>'3','account'=>'cash','asset'=>'gel','ref'=>'food','when'=>'2026-12-23 18:15:00']],
    ['На Револют пришла зарплата тысяча двести евро',['kind'=>'income','amount'=>'1200','asset'=>'eur','ref'=>'pay','account'=>'card']],
    ['Из наличных на карту банка переложил 50 евро',['kind'=>'transfer','amount'=>'50','asset'=>'eur','account'=>'cash','toAccount'=>'bank']],
    ['Поменял в наличке 100 евро на 296,70 лари',['kind'=>'exchange','amount'=>'100','received'=>'296.70','account'=>'cash','asset'=>'eur','toAsset'=>'gel']],
    ['С карты банка в копилку перевёл 200 евро, сверху комиссия 1,50',['kind'=>'transfer','amount'=>'200','account'=>'bank','toAccount'=>'save','fee'=>'1.50']],
    ['За такси с карты банка 12.35 долларов',['kind'=>'expense','asset'=>'usd','amount'=>'12.35','ref'=>'bus','account'=>'bank']],
    ['Такси 50 канадских долларов',['kind'=>'expense','asset'=>'','amount'=>'50','ref'=>'bus']],
    ['Такси с карты банка 12.35',['kind'=>'expense','asset'=>null,'amount'=>'12.35','ref'=>'bus','account'=>'bank']],
    ['За кофе три по два с половиной евро',['kind'=>'expense','asset'=>'eur','amount'=>'7.50','ref'=>'cafe']],
    ['Бабушка подарила 5 тысяч рублей налом',['kind'=>'income','asset'=>'rub','amount'=>'5000','account'=>'cash','ref'=>'gift']],
    ['Аптека, двенадцать евро сорок центов',['kind'=>'expense','amount'=>'12.40','asset'=>'eur','ref'=>'health']],
    ['Заменить только примечание на "Для гостей"',['note'=>'Для гостей','amount'=>null,'account'=>null,'asset'=>null,'ref'=>null],$draft],
    ['Только категорию на продукты',['ref'=>'food','amount'=>null,'note'=>null,'asset'=>null],$draft],
    ['Кофе за 3 евро со счёта в несуществующем Синем банке',['kind'=>'expense','account'=>'','amount'=>'3']],
    ['Расскажи анекдот',null],
    ['Два расхода. Такси за 8 и отдельно ужин за 30.',null],
    ['Двадцать. Замороженная.',['kind'=>'expense','amount'=>'20','ref'=>'fun','note'=>'Мороженое']],
    ['Не, это Евросреволюта.',['account'=>'card','asset'=>'eur','amount'=>null,'when'=>null],$draft],
    ['С карты банка ушло 100 евро на Револют, пришло 110 долларов',['kind'=>'transfer','amount'=>'100','asset'=>'eur','account'=>'bank','toAccount'=>'card','received'=>'110','toAsset'=>'usd']],
    ['Ой, было вчера в половине восьмого вечера',['when'=>'2026-12-23 19:30:00','amount'=>null,'note'=>null],$draft],
    ['Всё правильно. Запиши!',null,$draft],
    ['Снял с Революта 40 € наличными',['kind'=>'transfer','amount'=>'40','asset'=>'eur','account'=>'card','toAccount'=>'cash']],
    ['На Revolut через банкомат положил 40 евро наличными',['kind'=>'transfer','amount'=>'40','asset'=>'eur','account'=>'cash','toAccount'=>'card']],
];

// A second catalog forces the parser to distinguish similar cards and ambiguous requests.
$firstCount = count($cases);
$extended = $choices;
$extended['account']['bank'] = 'Банк / Карта для покупок';
$extended['account']['wage'] = 'Банк / Карта для зарплаты';
$extended['account']['dollar'] = 'Другой банк / Валютная карта';
$extended['category']['presents'] = 'Подарки близким';
$extended['category']['travel'] = 'Путешествия';
$transfer = ['kind'=>'transfer','amount'=>'100','asset'=>'EUR','account'=>$extended['account']['card'],
    'toAccount'=>$extended['account']['save'],'toAsset'=>'EUR','received'=>'100','when'=>'2026-12-24 10:17:00'];
$cases = [...$cases,
    ['Хлеб и молоко на восемь евро сорок, платил с револютовского счёта',['kind'=>'expense','account'=>'card','amount'=>'8.40','asset'=>'eur','ref'=>'food']],
    ['До вокзала на такси, 17,80 лари, наличными',['kind'=>'expense','account'=>'cash','ref'=>'bus','amount'=>'17.8','asset'=>'gel']],
    ['На день рождения подарили 75 баксов, положил в копилку',['kind'=>'income','amount'=>'75','asset'=>'usd','ref'=>'gift','account'=>'save','toAccount'=>null]],
    ['Бабушка на праздник перевела мне 55 евро на Револют',['kind'=>'income','amount'=>'55','asset'=>'eur','account'=>'card','ref'=>'gift','toAccount'=>null]],
    ['Перевёл себе в копилку 120 евро с Революта',['kind'=>'transfer','amount'=>'120','asset'=>'eur','account'=>'card','toAccount'=>'save']],
    ['В копилку начислили проценты, три доллара семь центов',['kind'=>'income','amount'=>'3.07','asset'=>'usd','ref'=>'interest','account'=>'save']],
    ['За квартиру отдал хозяину 520 евро налом',['kind'=>'expense','amount'=>'520','asset'=>'eur','ref'=>'home','account'=>'cash']],
    ['С Революта снял в банкомате 80 евро, сверху два евро комиссии, наличные в Нал Ира',['kind'=>'transfer','account'=>'card','toAccount'=>'cash','amount'=>'80','asset'=>'eur','fee'=>'2']],
    ['Сдал в обменнике 50 долларов, получил 135 лари. Всё наличными.',['kind'=>'exchange','amount'=>'50','received'=>'135','asset'=>'usd','toAsset'=>'gel','account'=>'cash']],
    ['С карты для покупок отправил в копилку двести евро. Дошло 218 долларов',['kind'=>'transfer','account'=>'bank','amount'=>'200','asset'=>'eur','toAsset'=>'usd','received'=>'218','toAccount'=>'save']],
    ['Нет, платил с зарплатной карты. Валюту оставь',['kind'=>null,'account'=>'wage','amount'=>null,'asset'=>null,'ref'=>null,'note'=>null,'when'=>null],$draft],
    ['Не двадцать, а семнадцать с половиной',['kind'=>null,'amount'=>'17.50','account'=>null,'asset'=>null,'ref'=>null,'note'=>null,'when'=>null],$draft],
    ['Поменяй время на 09:40, дату оставь',['kind'=>null,'when'=>'2026-12-23 09:40:00','amount'=>null,'note'=>null],$draft],
    ['Вчера в восемь утра взял кофе за 1,70 с Revolut',['kind'=>'expense','when'=>'2026-12-23 08:00:00','amount'=>'1.70','account'=>'card','ref'=>'cafe','asset'=>null]],
    ['За лекарства две упаковки по 4,75 евро наличкой',['kind'=>'expense','ref'=>'health','amount'=>'9.5','account'=>'cash','asset'=>'eur']],
    ['В примечание напиши «для Маши» и больше ничего не трогай',['kind'=>null,'note'=>'Для Маши','when'=>null,'account'=>null,'ref'=>null,'amount'=>null],$draft],
    ['Платил в долларах с карты банка Аметист, такого у меня нет в списке',['asset'=>'usd','account'=>'','amount'=>null,'ref'=>null],$draft],
    ['Кофе с карты четыре евро',['kind'=>'expense','amount'=>'4','asset'=>'eur','account'=>'','ref'=>'cafe']],
    ['Потратил 60 евро на подарок сестре с Революта',['kind'=>'expense','amount'=>'60','asset'=>'eur','account'=>'card','ref'=>'presents']],
    ['Сколько я потратил за последнюю неделю?',null],
    ['Два чека — 4 евро за булку и ещё 20 лари на такси',null],
    ['Оставь сумму, сотри примечание',['kind'=>null,'note'=>'','amount'=>null,'asset'=>null,'account'=>null,'when'=>null],$draft],
    ['Валюта получателя доллары, пришло 105,30',['kind'=>null,'toAsset'=>'usd','received'=>'105.30','amount'=>null,'account'=>null,'toAccount'=>null,'asset'=>null],$transfer],
    ['Я ошибся с банком. Оплатил картой, но уже не знаю какой.',['kind'=>null,'account'=>'','amount'=>null,'asset'=>null,'ref'=>null],$draft],
];
$pass = 0;
foreach ($cases as $i=>$case) {
    [$text,$want] = $case;
    $start = microtime(true);
    try {
        $patch = TelegramIntent::suggest($client,$text,$i<$firstCount ? $choices : $extended,$case[2]??[],'2026-12-24 13:15:23');
        $ok = is_array($want);
        foreach ($want??[] as $field=>$value) {
            $got = $patch[$field]??null;
            if ($value!==null && $got && in_array($field,['amount','received','fee'],true)) {
                $ok = $ok && TelegramAmount::parse($got,2)===TelegramAmount::parse($value,2);
            } else {
                $ok = $ok && $got===$value;
            }
        }
        $result = json_encode($patch,JSON_UNESCAPED_UNICODE);
    } catch (Problem $e) {
        $ok = $want===null && $e->getCode()===422;
        $result = $e->getMessage();
        if ($e->getCode()===502) {fwrite(STDERR,$result."\n");exit(2);}
    }
    printf("%02d %s %.2fs %s\n",$i+1,$ok?'OK':'FAIL',microtime(true)-$start,$result);
    $pass += (int)$ok;
}
printf("%s %d/%d\n",$model,$pass,count($cases));
exit((int)($pass!==count($cases)));

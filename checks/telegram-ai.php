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
    'account'=>['cash'=>'Мои счета › Нал Ира','card'=>'Мои счета › Revolut Ira','bank'=>'Банк · Карта','save'=>'Банк · Копилка'],
    'asset'=>['eur'=>'€ EUR евро','gel'=>'лари GEL','usd'=>'$ USD','rub'=>'₽ RUB','btc'=>'BTC'],
    'category'=>['food'=>'Продукты','cafe'=>'Кафе и рестораны','fun'=>'Баловство',
        'bus'=>'Транспорт','fee'=>'Комиссии','health'=>'Аптека','home'=>'Жильё и коммунальные услуги'],
    'source'=>['pay'=>'Зарплата','gift'=>'Подарки','interest'=>'Проценты по вкладам'],
];
$draft = ['kind'=>'expense','amount'=>'20','asset'=>'GEL','account'=>$choices['account']['cash'],'ref'=>'Баловство',
    'note'=>'Мороженое','when'=>'2026-12-23 09:14:00'];
$cases = [
    ['20 замороженное',['kind'=>'expense','amount'=>'20','ref'=>'fun','note'=>'мороженое','asset'=>null,'account'=>null]],
    ['не, это евро с революта',['account'=>'card','asset'=>'eur','amount'=>null,'note'=>null,'ref'=>null,'when'=>null],$draft],
    ['ой, не 10, а 10 и 20 центов',['amount'=>'10.20','note'=>null,'ref'=>null],['amount'=>'10']+$draft],
    ['Вчера в 18:15 купил колбасу за 3 лари наличкой',['kind'=>'expense','amount'=>'3','account'=>'cash','asset'=>'gel','ref'=>'food','when'=>'2026-12-23 18:15:00']],
    ['На Револют пришла зарплата тысяча двести евро',['kind'=>'income','amount'=>'1200','asset'=>'eur','ref'=>'pay','account'=>'card']],
    ['Из наличных на карту банка переложил 50 евро',['kind'=>'transfer','amount'=>'50','asset'=>'eur','account'=>'cash','toAccount'=>'bank']],
    ['Поменял в наличке 100 евро на 296,70 лари',['kind'=>'exchange','amount'=>'100','received'=>'296.70','account'=>'cash','asset'=>'eur','toAsset'=>'gel']],
    ['С карты банка в копилку перевёл 200 евро, сверху комиссия 1,50',['kind'=>'transfer','amount'=>'200','account'=>'bank','toAccount'=>'save','fee'=>'1.50']],
    ['За такси с карты банка 12.35 долларов',['kind'=>'expense','asset'=>'usd','amount'=>'12.35','ref'=>'bus','account'=>'bank']],
    ['За кофе три по два с половиной евро',['kind'=>'expense','asset'=>'eur','amount'=>'7.50','ref'=>'cafe']],
    ['Бабушка подарила 5 тысяч рублей налом',['kind'=>'income','asset'=>'rub','amount'=>'5000','account'=>'cash','ref'=>'gift']],
    ['Аптека, двенадцать евро сорок центов',['kind'=>'expense','amount'=>'12.40','asset'=>'eur','ref'=>'health']],
    ['Заменить только примечание на "Для гостей"',['note'=>'Для гостей','amount'=>null,'account'=>null,'asset'=>null,'ref'=>null],$draft],
    ['Только категорию на продукты',['ref'=>'food','amount'=>null,'note'=>null,'asset'=>null],$draft],
    ['Кофе за 3 евро со счёта в несуществующем Синем банке',['kind'=>'expense','account'=>'','amount'=>'3']],
    ['Расскажи анекдот',null],
    ['Два расхода. Такси за 8 и отдельно ужин за 30.',null],
    ['Двадцать. Замороженная.',['kind'=>'expense','amount'=>'20','ref'=>'fun','note'=>'мороженое']],
    ['Не, это Евросреволюта.',['account'=>'card','asset'=>'eur','amount'=>null,'when'=>null],$draft],
    ['С карты банка ушло 100 евро на Револют, пришло 110 долларов',['kind'=>'transfer','amount'=>'100','asset'=>'eur','account'=>'bank','toAccount'=>'card','received'=>'110','toAsset'=>'usd']],
    ['Ой, было вчера в половине восьмого вечера',['when'=>'2026-12-23 19:30:00','amount'=>null,'note'=>null],$draft],
    ['Всё правильно. Запиши!',null,$draft],
];
$pass = 0;
foreach ($cases as $i=>$case) {
    [$text,$want] = $case;
    $start = microtime(true);
    try {
        $patch = TelegramIntent::suggest($client,$text,$choices,$case[2]??[],'2026-12-24 13:15:23');
        $ok = is_array($want);
        foreach ($want??[] as $field=>$value) {
            $got = $patch[$field]??null;
            if ($value!==null && $got && in_array($field,['amount','received','fee'],true)) {
                $ok = $ok && TelegramAmount::parse($got,2)===TelegramAmount::parse($value,2);
            } elseif ($field==='note' && $value!==null && $got) {
                $ok = $ok && mb_strtolower($got)===mb_strtolower($value);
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

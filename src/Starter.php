<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Only for a brand new book. Archives supply their own catalogs. */
final class Starter
{
    public const CURRENCIES = ['eur'=>'€','usd'=>'$','rub'=>'₽','btc'=>'₿','usdt'=>'USDT'];
    private const ICONS = ['wallet','bank','card','pig','safe','envelope','bitcoin','usdt','person','folder',
        'phone','briefcase','coins','house'];
    private const CATEGORIES = [
        'Еда'=>['food'=>'Продукты','Кафе и рестораны','Доставка еды'],
        'Жильё'=>['Аренда','Коммунальные услуги','Ремонт'],
        'Быт'=>['Хозтовары','Мебель','Бытовая техника'],
        'Транспорт'=>['Общественный транспорт','Такси','Билеты'],
        'Машина'=>['Топливо','Обслуживание и ремонт','Парковки','Страховка'],
        'Здоровье'=>['Лекарства','Врачи','Стоматология'],
        'Одежда и обувь'=>[],
        'Красота и уход'=>[],
        'Связь'=>['Телефон','Интернет'],
        'Досуг'=>['Развлечения','Хобби','Подписки'],
        'Образование'=>['Книги','Курсы'],
        'Спорт'=>[],
        'Дети'=>[],
        'Питомцы'=>['Корм','Ветеринар'],
        'Путешествия'=>['Проживание','Экскурсии'],
        'Подарки'=>[],
        'Благотворительность'=>[],
        'Банковское обслуживание'=>['fee'=>'Комиссия','Проценты по кредитам'],
        'Налоги и сборы'=>[],
        'Потеряно'=>[],
    ];
    private const SOURCES = ['Зарплата','Премия','Оказание услуг','Продажа собственности','Сдача в аренду',
        'Банковские проценты','Дивиденды','Пенсия и пособия','Подарки','Нашёл'];
    private const TAGS = ['Путешествия'=>[],'Питомцы'=>['Пёс','Кошка']];

    public static function install(Connection $db, string $main='eur', ?string $account=null): void
    {
        $db->executeStatement(<<<'SQL'
            INSERT INTO assets (book,id,name,code,scale,main,crypto,hidden,position,instrument)
            SELECT current_setting('drengi.book'),x.id,x.name,i.code,i.scale,x.id=?,
                i.kind IN ('native','token'),false,x.pos,i.id
            FROM json_each_text(?::json) WITH ORDINALITY x(id,name,pos)
            JOIN instruments i ON i.legacy=upper(x.id)
            SQL,[$main,json_encode(self::CURRENCIES)]);

        $icons = [];
        foreach (self::ICONS as $key) {
            $url = 'data:image/png;base64,'.base64_encode(file_get_contents(__DIR__."/icons/$key.png"));
            [$icons[$key]] = Icons::edit($db,['id'=>null,'fields'=>compact('url')],true);
        }
        $accounts = [
            'cash'=>['Наличные','wallet',['fiat']],
            'card'=>['Карточка','card',[]],
            'stash'=>['Заначка','pig',[]],
        ];
        if ($account!==null) {
            // The server setup form lets the owner name the first account.
            foreach ($accounts as $key=>[$name]) {
                if (mb_strtolower($name)===mb_strtolower($account)) {
                    $accounts = [$key=>$accounts[$key]]+$accounts;
                    break;
                }
            }
            $accounts[array_key_first($accounts)][0] = $account;
        }
        $rows = [];
        foreach ($accounts as $id=>[$name,$image,$allowed]) {
            $rows[] = compact('id','name','allowed')+['kind'=>'account','icon'=>$icons[$image]];
        }
        $rows[] = ['id'=>'crypto','name'=>'Крипта','kind'=>'folder','icon'=>$icons['folder']];
        foreach (['btc'=>['Битки','bitcoin'],'usdt'=>['USDT','usdt']] as $asset=>[$name,$image]) {
            $rows[] = ['id'=>'wallet_'.$asset,'kind'=>'account','name'=>$name,'parent'=>'crypto','icon'=>$icons[$image],
                'preferred'=>$asset,'allowed'=>[$asset]];
        }
        foreach (['category'=>self::CATEGORIES,'source'=>array_fill_keys(self::SOURCES,[]),'tag'=>self::TAGS] as $kind=>$tree) {
            foreach ($tree as $name=>$children) {
                $parent = $kind.count($rows);
                $rows[] = compact('kind','name')+['id'=>$parent];
                foreach ($children as $key=>$name) {
                    $id = is_string($key) ? $key : $kind.count($rows);
                    $rows[] = compact('id','kind','name','parent');
                }
            }
        }
        $db->executeStatement(<<<'SQL'
            INSERT INTO objects (book,id,kind,name,parent,icon,allowed,preferred,position)
            SELECT current_setting('drengi.book'),id,kind,name,parent,icon,coalesce(allowed,'{}'),preferred,ordinality
            FROM jsonb_populate_recordset(NULL::objects,?::jsonb) WITH ORDINALITY
            SQL,[json_encode($rows,JSON_THROW_ON_ERROR)]);
        DefaultArticles::install($db);
        $db->executeStatement("UPDATE books SET fee_category='fee' WHERE book=current_setting('drengi.book')");
        // Only the creator gets this marker. It is not editable through preferences or carried by an archive.
        $db->executeStatement("UPDATE book_members SET preferences=preferences||jsonb_build_object('starter',?::text,
            'welcome',CASE WHEN EXISTS(SELECT FROM my_books WHERE book<>current_setting('drengi.book')) THEN 'quick' ELSE 'first' END)
            WHERE book=current_setting('drengi.book') AND member='me'",[BookArchive::replacementState($db)['stamp']]);
    }
}

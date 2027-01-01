<?php
declare(strict_types=1);

// This command deliberately refuses the user's database.
require __DIR__.'/../vendor/autoload.php';
$db = Drengi\Database::open(true);
if ($db->fetchOne('SELECT current_database()') !== 'drengi_test') {
    throw new RuntimeException('Only drengi_test may be seeded');
}
$db->transactional(static function ($db) {
    // The browser fixture and its relative dates below use the Berlin calendar.
    $db->executeStatement("SET LOCAL TIME ZONE 'Europe/Berlin'");
    $db->executeStatement("DELETE FROM market_rates WHERE source NOT IN ('base','fixed','peg')");
    $db->executeStatement("DELETE FROM installation_events WHERE kind='import'");
    $db->executeStatement('TRUNCATE operation_urls,operation_links,debt_links,debt_marks,sessions,login_limits,telegram_links,telegram_access,telegram_outbox,telegram_offsets,telegram_albums,telegram_receipts,telegram_dialogs,telegram_contacts,ai_connections,oauth_refreshes,oauth_grants,api_keys,book_addresses,book_invitations,book_members,book_copies,book_sources,book_exports,receipts,receipt_rules,receipt_files,history,entries,manual_rates,rate_rules,live_rates,rate_sync,rate_corrections,assets,icons,objects,books RESTART IDENTITY');
    $db->executeStatement('DELETE FROM app_users WHERE NOT launcher');
    $db->executeStatement("UPDATE app_users SET theme=NULL,book_order='{}',login=NULL,password_hash=NULL,otp_secret=NULL,otp_step=NULL,otp_recovery='{}',otp_failures=0 WHERE launcher");
    $db->executeStatement("INSERT INTO books VALUES ('personal','Личный бюджет',current_date-1,9,1),
        ('other','Другая книга',null,0,0)");
    $db->executeStatement(<<<'SQL'
        INSERT INTO assets(book,id,name,code,scale,crypto,hidden,main,position) VALUES
        ('personal','eur','€','EUR',2,false,false,true,1),('personal','rub','₽','RUB',2,false,false,false,2),
        ('personal','usd','$','USD',2,false,false,false,3),('personal','btc','₿','BTC',8,true,false,false,4),
        ('personal','mtl','EURMTL','EURMTL',7,true,false,false,5),
        ('personal','xlm','XLM','XLM',7,true,false,false,6),
        ('personal','gel','лари','GEL',2,false,false,false,7),
        ('personal','gel2','лр','GEL',2,false,true,false,8),
        ('personal','amd','AMD','AMD',2,false,true,false,9);
        UPDATE assets a SET instrument=i.id FROM instruments i WHERE i.legacy=a.code;
        INSERT INTO market_rates(code,day,n,d,source) VALUES
          ('USD','2016-01-02',1,1.25,'fiat'),('BTC','2016-01-02',400,1.25,'crypto'),
          ('BTC','2020-02-29',8500,1.1,'crypto'),('USD','2020-02-29',1,1.1,'fiat'),('ECB:USD','2020-02-29',1,1.2,'fiat'),
          ('XMR','2020-02-29',55,1.1,'crypto'),
          ('RUB',current_date-1,1,100,'fiat'),('USD',current_date-1,1,1.05,'fiat'),
          ('XLM',current_date-1,0.25,1.05,'crypto'),('BTC',current_date-1,50000,1.05,'crypto')
          ON CONFLICT DO NOTHING;
        SQL);
    $db->executeStatement(<<<'SQL'
        INSERT INTO objects(book,id,kind,name,parent,position) VALUES
        ('personal','family','folder','Мои счета',null,1),('personal','cash','account','Наличные','family',2),
        ('personal','bank','account','Основная карта','family',3),('personal','other','account','Рублёвая карта','family',4),
        ('personal','reserve','account','Депозит','family',5),('personal','digital','folder','Крипта',null,6),
        ('personal','stellar','account','Стеллар','digital',7),('personal','coins','account','Биржа','digital',8),
        ('personal','joint','folder','Семья',null,9),('personal','joint1','account','Общий счёт','joint',10),
        ('personal','joint2','account','На отпуск','joint',11),('personal','friend','account','Иван',null,12),
        ('personal','food','category','Продукты',null,1),('personal','cafe','category','Кафе и рестораны',null,3),
        ('personal','milk','category','Молоко','food',2),('personal','hobby','category','Увлечения',null,4),
        ('personal','bus','category','Транспорт',null,5),('personal','fee','category','Комиссия',null,6),
        ('personal','home','category','Для дома',null,7),('personal','oldfee','category','Старая комиссия',null,8),
        ('personal','wage','source','Зарплата',null,1),
        ('personal','gift','source','Подарки',null,2),('personal','t1','tag','Поездка',null,1),
        ('personal','t2','tag','Зимняя поездка','t1',2),
        ('personal','store','account','Скрытый счёт',null,13),
        ('personal','me','author','Вы · Дреньги',null,1),('personal','u2','author','Другой участник',null,2),
        ('other','secret','account','Чужая книга',null,1),('other','u2','author','Другой участник',null,2)
        SQL);
    $db->executeStatement("INSERT INTO objects(book,id,kind,name,is_default)
        SELECT book,x.* FROM books CROSS JOIN (VALUES
            ('uncategorized','category','Без категории',true),('unsourced','source','Без источника',true)) x");
    Drengi\Budgets::localOwner($db);
    $db->executeStatement("INSERT INTO app_users(login,password_hash) VALUES ('fixture','disabled')");
    $db->executeStatement("INSERT INTO book_members(book,member,user_id)
        SELECT book,'u2',id FROM books CROSS JOIN app_users WHERE NOT launcher");
    $db->executeStatement("UPDATE book_members SET admin=true WHERE book='other' AND member='u2'");
    // These memberships predate the new default for zero balances.
    $db->executeStatement("UPDATE book_members SET preferences='{}'");
    // Exercise the public writer with no network and no access to private books.
    $db->executeStatement('SET LOCAL ROLE nobody');
    foreach (['assets','books','entries','rate_rules','manual_rates','history','sessions','book_members','book_sources','receipts','receipt_rules','receipt_files','debt_links','debt_marks','debt_partners','next_debt_sync','next_receipt','book_exports','export_queue','archive_users',
        'app_users','my_books','login_limits','resettable_otp','book_people','book_invitations','invitation_info','api_keys','api_identity','book_key_ids','book_addresses',
        'current_book_address','installation_rights','account_rights','my_rights','registration_invites','installation_invites',
        'installation_stats','installation_activity','installation_events',
        'telegram_links','telegram_access','ai_connections','effective_ai','shared_ai','telegram_ai','receipt_ai','telegram_actor','telegram_books',
        'telegram_bot','telegram_outbox','telegram_offsets','telegram_albums','telegram_receipts','telegram_dialogs','telegram_contacts'] as $table) {
        if ($db->fetchOne("SELECT has_table_privilege(current_user,?,'SELECT')",[$table])) {
            throw new RuntimeException('Rates process can read '.$table);
        }
    }
    if ($db->fetchOne("SELECT count(*) FROM rate_plan WHERE series='GEL'")!==1) {
        throw new RuntimeException('Duplicate series');
    }
    $db->executeStatement("INSERT INTO market_rates(code,day,n,d,source) VALUES('XAU','2021-11-29',3100,1,'fiat')");
    $db->executeStatement("UPDATE market_rates SET n=3110.34768 WHERE code='XAU' AND day='2021-11-29'");
    $db->executeStatement("INSERT INTO live_rates VALUES ('GEL',now(),1,3,'fiat'),('XMR',now(),125,1.25,'crypto')");
    $db->executeStatement('RESET ROLE');
    if (!$db->fetchOne("SELECT 1 FROM rate_corrections WHERE code='XAU' AND day='2021-11-29' AND n=3100")) {
        throw new RuntimeException('Lost previous daily quote');
    }
    $db->executeStatement("UPDATE objects SET hidden=true WHERE id='oldfee'");
    $db->executeStatement("UPDATE objects SET excluded=true WHERE id='store'");
    $db->executeStatement("UPDATE objects SET debt=true WHERE id='friend'");
    $db->executeStatement("UPDATE objects SET preferred='rub',allowed=ARRAY['rub'] WHERE id='other'");
    $db->executeStatement("UPDATE objects SET allowed=ARRAY['fiat'] WHERE id='cash'");
    $insert = static function ($op,$date,$kind,$account,$ref,$asset,$minor,$note='') use ($db) {
        $db->executeStatement("INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author)
            VALUES('personal',?,?::timestamp,?::timestamp AT TIME ZONE 'Europe/Berlin','archive',?,?,?,?,?,?,'{}','me')",
            [$op,$date,$date,$kind,$account,$ref,$asset,$minor,$note]);
    };
    foreach ([['bank','eur',234000],['cash','eur',12450],['other','rub',862000],['reserve','eur',75000],
        ['joint1','eur',28550],['joint2','eur',61000],['stellar','mtl',4034567000],['stellar','xlm',890000009],
        ['store','eur',100000],['coins','btc',1245678],['coins','usd',12500],['friend','eur',4550],['friend','usd',-6030]] as $i=>$a) {
        $insert('o'.$i,'2001-01-01','opening',$a[0],null,$a[1],$a[2]);
    }
    $d = new DateTimeImmutable('yesterday', new DateTimeZone('Europe/Berlin'));
    $day = $d->format('Y-m-d');
    $insert('transfer1',"$day 19:40",'transfer','bank',null,'eur',-3000,'Пополнение наличных');
    $insert('transfer1',"$day 19:40",'transfer','cash',null,'eur',3000,'Пополнение наличных');
    $insert('group1',"$day 18:18",'expense','bank','food','eur',-1560,'Продукты на неделю');
    $insert('group1',"$day 18:18",'expense','bank','home','eur',-510,'Губки и мыло');
    $insert('d3',"$day 15:02",'expense','cash','bus','eur',-320,'Автобус [поездка] туда и [Поездка] обратно [Зимняя поездка]');
    $insert('d2',"$day 12:08",'income','bank','wage','eur',12000,'Консультация ［Поездка］');
    // Old imports predate entries.mentions.
    $db->executeStatement("UPDATE entries SET tags=ARRAY['t1'] WHERE book='personal' AND op IN ('d2','d3')");
    $insert('d1',"$day 08:42",'expense','cash','cafe','eur',-560,'Кофе и круассан');
    $insert('r',"$day 08:09",'expense','other','bus','rub',-6000,'Метро');
    $insert('fx',"$day 07:25",'exchange','bank',null,'eur',-9700,'Обмен');
    $insert('fx',"$day 07:25",'exchange','bank',null,'usd',10000,'Обмен');
    for ($i=1; $i<=360; ++$i) {
        $date = $d->modify("-$i days")->format('Y-m-d').' 10:10:10';
        $category = ['food','cafe','home','hobby','food','bus'][$i%6];
        $insert("s$i",$date,'expense','bank',$category,'eur',-(70+$i*787%2800), 'Покупка');
        if ($i%15===0) {
            $insert("i$i",$date,'income','bank','wage','eur',29000,'От клиента');
        }
    }
});

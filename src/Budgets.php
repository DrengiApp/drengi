<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class Budgets
{
    public function __construct(private Connection $db) {}

    public static function name(mixed $value): string
    {
        Problem::check(is_string($value) && preg_match('/\S/u',$value) && mb_strlen($value)<=80
            && !preg_match('/[\p{Cc}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u',$value),'Введи имя или название до 80 знаков.');
        return trim($value);
    }

    public function firstBook(mixed $fields): array
    {
        Problem::check(is_array($fields),'Проверь настройки первого бюджета.');
        return $this->create(['name'=>$fields['name']??null,'profile'=>$fields['profile']??null,'main'=>$fields['main']??'eur']);
    }

    public function create(array $p, bool $first=false): array
    {
        $book = 'b'.bin2hex(random_bytes(12));
        $title = self::name($p['name']??'');
        $profile = self::name($p['profile']??'');
        $main = $p['main']??'eur';
        Problem::check(in_array($main,['eur','usd','rub','btc','eurmtl'],true),'Выбери основную валюту.');
        $account = $first ? self::name($p['firstAccount']??'') : null;
        $zone = $first ? Clock::preference($p['timezone']??null,device:true) : null;
        Database::inBook($this->db,$book,static function(Connection $db) use ($title,$profile,$main,$account,$zone,$p) {
            InstallationRights::requireCreation($db);
            $db->fetchOne('SELECT create_book(?,?)',[$title,$profile]);
            ResourcePolicy::installed()?->created($db);
            self::setId($db,$p,creating:true);
            self::starter($db,$main,$account);
            if ($account!==null) {
                $db->executeStatement("UPDATE book_members SET timezone=?
                    WHERE book=current_setting('drengi.book') AND member='me'",[$zone]);
            }
        },true,'me');
        return compact('book');
    }

    /** The caller has already staged and validated a file in this transaction. */
    public function createFromArchive(string $book, array $p, bool $historical): void
    {
        $title = self::name($p['name']??'');
        $profile = self::name($p['profile']??'');
        Database::inBook($this->db,$book,static function(Connection $db) use ($title,$profile,$historical,$p) {
            InstallationRights::requireCreation($db);
            Problem::check(!$db->fetchOne('SELECT 1 FROM public.books'),
                'Бюджет по этой проверке уже создан. Открой «Мои бюджеты».',409);
            $creator = $historical ? 'u'.bin2hex(random_bytes(12)) : 'me';
            $db->executeStatement('SET CONSTRAINTS ALL DEFERRED');
            $db->fetchOne('SELECT public.create_import_book(?,?,?,
                (SELECT jsonb_agg(to_jsonb(u)) FROM pg_temp.archive_users u))',[$title,$profile,$creator]);
            $db->fetchOne("SELECT set_config('drengi.member',?,true)",[$creator]);
            ResourcePolicy::installed()?->created($db);
            self::setId($db,$p,creating:true);
            if (!$historical) $db->executeStatement("DELETE FROM pg_temp.objects WHERE id='me'");
        },true);
    }

    public static function localOwner(Connection $db): void
    {
        $db->executeStatement("INSERT INTO book_members(book,member,user_id,admin)
            SELECT 'personal','me',id,true FROM app_users WHERE launcher");
        ResourcePolicy::installed()?->created($db);
    }

    public static function starter(Connection $db, string $main='eur', ?string $account=null): void
    {
        $db->executeStatement(<<<'SQL'
            INSERT INTO assets (book,id,name,code,scale,main,crypto,hidden,position,instrument)
            SELECT current_setting('drengi.book'),x.id,x.name,x.code,x.scale,x.id=?,x.crypto,false,x.position,i.id
            FROM (VALUES ('eur','€','EUR',2,false,1),('usd','$','USD',2,false,2),
                ('rub','₽','RUB',2,false,3),('btc','₿','BTC',8,true,4),('eurmtl','EURMTL','EURMTL',7,true,5)
            ) x(id,name,code,scale,crypto,position) LEFT JOIN instruments i ON i.legacy=x.code
            SQL,[$main]);
        $db->executeStatement(<<<'SQL'
            INSERT INTO objects (book,id,name,kind,position)
            SELECT current_setting('drengi.book'),x.* FROM (VALUES
                ('cash',?,'account',1),('card','Карта','account',2),
                ('food','Продукты','category',1),('fee','Комиссия','category',2)
            ) x(id,name,kind,position)
            WHERE x.id<>'card' OR CAST(? AS text) IS NULL
            SQL,[$account??'Наличные',$account]);
        DefaultArticles::install($db);
    }

    public function viewer(array $p): array
    {
        $access = $this->db->fetchAssociative('SELECT member,address AS "bookId",slot=4 AS "idLocked"
            FROM my_books JOIN current_book_address USING(book)');
        if (!$access || ($p['member']??$access['member'])!==$access['member']) {
            throw new Problem('У тебя нет доступа к этому бюджету.',403,['unavailable'=>true]);
        }
        $this->db->fetchOne("SELECT set_config('drengi.member',?,true)",[$access['member']]);
        $viewer = $this->db->fetchAssociative("SELECT m.member,m.timezone,m.admin,m.preferences,m.access_id,o.name,o.icon,b.generation,b.name AS title,b.default_timezone
            FROM book_members m JOIN books b USING(book) JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
            WHERE o.kind='author'");
        if (!$viewer || ($p['access']??$viewer['access_id'])!==$viewer['access_id']) {
            throw new Problem('Доступ к бюджету изменился. Открой его заново.',403,['unavailable'=>true]);
        }
        $viewer['preferences'] = json_decode($viewer['preferences'],false,16,JSON_THROW_ON_ERROR);
        return $viewer+$access;
    }

    public function people(bool $admin, bool $canReset): array
    {
        $reset = $canReset ? ',EXISTS(SELECT FROM resettable_otp WHERE member=book_people.id) AS "canResetOtp"' : '';
        $zone = $admin ? ',(SELECT timezone FROM service_timezones WHERE member=book_people.id) AS timezone' : '';
        $people = $this->db->fetchAllAssociative("SELECT *$reset$zone FROM book_people
            ORDER BY admin DESC,active DESC,linked DESC,lower(name),id");
        $invitations = $admin ? $this->db->fetchAllAssociative("SELECT i.id,i.target,coalesce(p.name,i.suggested_name) AS name,
            extract(epoch FROM i.expires)::bigint AS expires, r.id IS NOT NULL AND p.linked IS NOT TRUE AS \"canRegister\"
            FROM book_invitations i LEFT JOIN book_people p ON i.target=p.id LEFT JOIN registration_invites r ON r.id=i.id
            WHERE i.expires>now() ORDER BY i.expires") : [];
        $canInviteUser = $admin && $this->db->fetchOne('SELECT "canInviteUser" FROM my_rights');
        return compact('people','invitations','canInviteUser');
    }

    public function peopleTotals(): array
    {
        // Count each operation once for its original author and once for the linked profile.
        $totals = $this->db->fetchAllKeyValue("SELECT id,count(*) AS total FROM (
            SELECT DISTINCT a.id,e.op FROM entries e JOIN book_people p ON p.id=e.author
            CROSS JOIN LATERAL (VALUES (p.id),(p.assigned_to)) a(id)
            WHERE e.kind<>'opening' AND a.id IS NOT NULL
        ) ops GROUP BY id");
        return ['totals'=>(object)$totals];
    }

    private function invitation(array $p, ?string $digest): array
    {
        $token = $p['token']??null;
        $error = 'Ссылка недействительна, истекла или уже использована. Попроси новую у администратора бюджета.';
        if ($digest===null) {
            Problem::check(is_string($token) && preg_match('/^[a-f0-9]{64}$/D',$token),$error,410);
            $digest = hash('sha256',$token);
        }
        $this->db->fetchOne("SELECT set_config('drengi.invite',?,false)",[$digest]);
        $invite = $this->db->fetchAssociative('SELECT book,name,target,profile,returning_member,
            NOT returning_member AND EXISTS(SELECT FROM registration_invites WHERE requested) AS "canRegister"
            FROM invitation_info');
        Problem::check((bool)$invite,$error,410);
        return $invite;
    }

    public function preview(array $p, ?string $digest=null): array
    {
        $invite = $this->invitation($p,$digest);
        $invite['assigned'] = $invite['target']!==null || $invite['returning_member'];
        unset($invite['target']);
        return $invite;
    }

    public function join(array $p, Accounts $accounts, ?callable $register=null, ?string $digest=null): array
    {
        $book = $this->invitation($p,$digest)['book'];
        return Database::inBook($this->db,$book,function () use ($p,$accounts,$register,$book,$digest) {
            // Resolve the target again under the same lock as revocation, profile edits and import.
            if ($register) InstallationRights::lock($this->db);
            $invitation = $this->invitation($p,$digest);
            Problem::check(!$register || !$invitation['returning_member'],'Войди в прежний аккаунт этого участника.',409);
            Problem::check(!$register || $invitation['canRegister'],'По этой ссылке можно войти только с существующим аккаунтом.',403);
            if ($register) $register();
            // Reactivating a former membership must take the same lock as inserting a new user_id.
            else $this->db->fetchOne('SELECT 1 FROM app_users WHERE id=? FOR KEY SHARE',[$p['identity']]);
            $accounts->current($register ? [] : $p);
            $name = $invitation['target']!==null || $invitation['returning_member'] ? $invitation['profile']
                : self::name($p['profile']??$invitation['profile']);
            $member = 'u'.bin2hex(random_bytes(12));
            Problem::check((bool)$this->db->fetchOne('SELECT accept_invitation(?,?)',[$name,$member]),
                'Профиль уже занят или у тебя есть другая запись в этом бюджете. Ссылка не принята.',409);
            ResourcePolicy::installed()?->joined($this->db);
            return compact('book');
        },true);
    }

    public function createServiceAccount(array $p): array
    {
        $name = self::name($p['name']??null);
        Problem::check(!$this->db->fetchOne('SELECT 1 FROM book_people WHERE active AND service AND lower(name)=lower(?)',[$name]),
            'Сервисный аккаунт с таким именем уже есть. Выбери его в списке.',409);
        $id = 'u'.bin2hex(random_bytes(12));
        $this->db->fetchOne('SELECT create_service_account(?,?)',[$name,$id]);
        if (isset($p['timezone'])) $this->serviceTimezone($id,$p['timezone'],null);
        return compact('id');
    }

    private function serviceTimezone(string $id, mixed $next, mixed $previous): void
    {
        $next = Clock::preference($next);
        Problem::check($previous===null || is_string($previous),'Проверь прежний часовой пояс.');
        Problem::check($this->db->executeStatement('UPDATE service_timezones SET timezone=?
            WHERE member=? AND timezone IS NOT DISTINCT FROM CAST(? AS text)',[$next,$id,$previous])===1,
            'Часовой пояс или доступ уже изменился. Открой профиль заново.',409);
    }

    public static function invitationHours(array $p): int
    {
        $hours = array_key_exists('hours',$p) ? $p['hours'] : 1;
        Problem::check(is_int($hours) && $hours>=1 && $hours<=2147483647,'Укажи целое число часов от 1.');
        return $hours;
    }

    public function invite(array $p): array
    {
        $hours = self::invitationHours($p);
        $target = $p['target']??null;
        $name = trim($p['profile']??'');
        $name = $name==='' ? null : self::name($name);
        $this->db->executeStatement('DELETE FROM book_invitations WHERE expires<=now()');
        if ($target!==null) {
            Problem::check(is_string($target) && $name===null && $this->db->fetchOne(
                'SELECT 1 FROM book_people WHERE id=? AND NOT active AND NOT service AND assigned_to IS NULL',[$target]),
                'Выбери свободный профиль без привязки.',409);
            Problem::check(!$this->db->fetchOne('SELECT 1 FROM book_invitations WHERE target=?',[$target]),
                'Для этого профиля уже есть ссылка. Сначала отзови её.',409);
        }
        $token = bin2hex(random_bytes(32));
        InstallationRights::lock($this->db);
        $result = $this->db->fetchAssociative("INSERT INTO book_invitations(book,issuer,digest,target,suggested_name,expires,registration)
            VALUES(current_setting('drengi.book'),current_setting('drengi.member'),?,?,?,now()+CAST(? AS integer)*interval '1 hour',
                EXISTS(SELECT FROM my_rights WHERE \"canInviteUser\") AND NOT EXISTS(SELECT FROM book_people WHERE id=? AND linked))
            RETURNING id,extract(epoch FROM expires)::bigint AS expires,registration AS \"canRegister\"",
            [hash('sha256',$token),$target,$name,$hours,$target]);
        return $result+compact('token');
    }

    public function revoke(array $p): array
    {
        Problem::check($this->db->executeStatement('DELETE FROM book_invitations WHERE id::text=?',[$p['id']??''])===1,
            'Ссылка уже недействительна.',409);
        return ['ok'=>true];
    }

    public function assignAuthor(array $p, array $viewer): array
    {
        Problem::check($viewer['admin'],'Только для администратора бюджета.',403);
        $target = $p['target']??null;
        $member = $p['memberId']??null;
        $previous = $p['previous']??null;
        Problem::check(is_string($target) && array_key_exists('memberId',$p) && ($member===null || is_string($member))
            && is_array($previous) && array_key_exists('assigned_to',$previous) && array_key_exists('memberName',$previous),
            'Проверь автора и участника.');
        $db = $this->db;
        $ghost = $db->fetchAssociative('SELECT g.name,g.assigned_to,m.name AS assigned_name FROM book_people g
            LEFT JOIN book_people m ON m.id=g.assigned_to WHERE g.id=? AND NOT g.linked AND NOT g.active',[$target]);
        Problem::check($ghost && $ghost['name']===($previous['name']??null) && $ghost['assigned_to']===$previous['assigned_to']
            && $member!==$ghost['assigned_to'],'Профиль уже изменился или занят. Обнови список.',409);
        $name = null;
        if ($member!==null) {
            Problem::check($member!==$target && !$db->fetchOne('SELECT 1 FROM public.objects WHERE assigned_to=?',[$target]),
                'Нельзя привязать автора к себе или создать цепочку привязок.',409);
            Problem::check(!$db->fetchOne('SELECT 1 FROM book_invitations WHERE target=? AND expires>now()',[$target]),
                'Для этого профиля действует приглашение. Сначала отзови ссылку.',409);
            $name = $db->fetchOne('SELECT name FROM book_people WHERE id=? AND active AND linked AND assigned_to IS NULL',[$member]);
        }
        Problem::check($name!==false && $name===$previous['memberName'],'Участник изменился или потерял доступ. Обнови список.',409);

        // Only the attribution changes. Entries and previous versions keep their original author.
        Problem::check($db->executeStatement("UPDATE public.objects SET assigned_to=? WHERE id=? AND kind='author'
            AND book_admin() AND assigned_to IS NOT DISTINCT FROM ?",[$member,$target,$ghost['assigned_to']])===1,
            'Профиль или доступ изменился. Обнови список.',409);
        $describe = static fn(?string $owner) => json_encode(['id'=>$target,
            'name'=>$ghost['name'].($owner===null ? ' · без привязки' : ' → '.$owner)],JSON_THROW_ON_ERROR);
        $op = 'author-'.$target;
        if (strlen($op)>160) $op = 'author-'.hash('sha256',$target);
        $db->executeStatement(<<<'SQL'
            INSERT INTO public.history(book,op,action,actor,actor_id,reason,prior,result,request,fingerprint)
            VALUES(current_setting('drengi.book'),?,'assign',?,?,'',?,?,gen_random_uuid(),'')
            SQL,[$op,$viewer['name'],$viewer['member'],$describe($ghost['assigned_name']),$describe($name)]);
        return ['ok'=>true];
    }

    public function resetMemberOtp(array $p, Accounts $accounts): array
    {
        $target = $p['target']??null;
        Problem::check(is_string($target) && is_string($p['previous']??null));
        $id = $this->db->fetchOne('SELECT u.id FROM app_users u JOIN resettable_otp r ON r.user_id=u.id
            WHERE r.member=? FOR UPDATE OF u',[$target]);
        $accounts->requireRecent($p);
        // Take a fresh snapshot after waiting for any concurrent invitation or budget creation.
        Problem::check($id && $this->db->fetchOne('SELECT 1 FROM resettable_otp r JOIN book_people p ON p.id=r.member
            WHERE r.user_id=? AND r.member=? AND p.name=?',[$id,$target,$p['previous']]),
            'Сброс недоступен. Обнови список или обратись к администратору установки.',403);
        TwoFactor::reset($this->db,$id);
        return ['ok'=>true];
    }

    public function access(array $p, array $viewer): array
    {
        $target = $p['target']??'';
        $role = $p['role']??'';
        Problem::check(is_string($target) && in_array($role,['member','admin','leave'],true));
        Problem::check($viewer['admin'] || ($target===$viewer['member'] && $role==='leave'),'Недостаточно прав.',403);
        $row = $this->db->fetchAssociative('SELECT name,admin,service FROM book_people WHERE id=? AND active',[$target]);
        Problem::check(empty($row['service']) || $role==='leave','Сервисному аккаунту нельзя назначить роль.',403);
        Problem::check($row && $row['name']===($p['previous']??null) && $row['admin']===($p['wasAdmin']??null),
            'Участник уже изменился. Обнови список.',409);
        ResourcePolicy::installed()?->changeAccess($this->db,$target,$role);
        Problem::check((bool)$this->db->fetchOne('SELECT change_access(?,?)',[$target,$role]),
            'В бюджете должен остаться хотя бы один администратор.',409);
        return ['ok'=>true];
    }

    public function profile(array $p, array $viewer): array
    {
        $target = $p['target']??'';
        Problem::check($target===$viewer['member'] || $viewer['admin'],'Менять чужой профиль может только администратор.',403);
        $name = self::name($p['name']??'');
        $icon = $p['icon']??null;
        Icons::check($this->db,$icon);
        $before = $this->db->fetchAssociative('SELECT name,icon,active,service FROM book_people WHERE id=?',[$target]);
        Problem::check($before && ($p['previous']['name']??null)===$before['name']
            && ($p['previous']['icon']??null)===$before['icon'] && ($p['previous']['active']??null)===$before['active'],
            'Профиль уже изменился. Открой его заново.',409);
        if (array_key_exists('timezone',$p)) {
            Problem::check($viewer['admin'] && $before['active'] && $before['service'],
                'Менять здесь можно только пояс активного сервисного аккаунта.',403);
            Problem::check(array_key_exists('timezone',$p['previous']),'Передай прежний часовой пояс.');
            $this->serviceTimezone($target,$p['timezone'],$p['previous']['timezone']);
        }
        $this->db->executeStatement("UPDATE objects SET name=?,icon=? WHERE id=? AND kind='author'",[$name,$icon,$target]);
        return compact('name','icon');
    }

    // Called under the book write lock. Selecting any previous ID also consumes a change.
    private static function setId(Connection $db, array $p, bool $creating=false): void
    {
        if (!array_key_exists('bookId',$p) || ($creating && $p['bookId']==='')) return;
        $id = $p['bookId'];
        if (!is_string($id) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/iD',$id)) {
            throw new Problem('Введи до 64 знаков. Начни с латинской буквы или цифры, дальше можно также «-» и «_».',422,['field'=>'bookId']);
        }
        $id = strtolower($id);
        $current = $db->fetchAssociative('SELECT address,slot FROM current_book_address');
        if ($id===$current['address']) return;
        Problem::check($creating || ($p['previousId']??null)===$current['address'],'ID бюджета уже изменён. Обнови страницу.',409);
        $slot = $current['slot']+1;
        Problem::check($slot<=4,'ID этого бюджета больше нельзя изменить.',409);
        if ($db->executeStatement("UPDATE book_addresses SET slot=?
            WHERE book=current_setting('drengi.book') AND address=?",[$slot,$id])) return;
        if (preg_match('/^b[0-9a-f]{24}$/D',$id)) {
            throw new Problem('Этот ID зарезервирован. Выбери другой.',422,['field'=>'bookId']);
        }
        if (!$db->executeStatement("INSERT INTO book_addresses(address,book,slot)
            VALUES (?,current_setting('drengi.book'),?) ON CONFLICT DO NOTHING",[$id,$slot])) {
            throw new Problem('Этот ID бюджета уже занят. Выбери другой.',409,['field'=>'bookId']);
        }
    }

    public function rename(array $p): array
    {
        $name = self::name($p['name']??'');
        Problem::check($this->db->executeStatement('UPDATE books SET name=? WHERE name=?',[$name,$p['previous']??null])===1,
            'Название бюджета изменилось. Обнови страницу.',409);
        if (array_key_exists('defaultTimezone',$p)) {
            $zone = Clock::preference($p['defaultTimezone']);
            Problem::check(array_key_exists('previousTimezone',$p) && ($p['previousTimezone']===null || is_string($p['previousTimezone'])),
                'Передай прежний часовой пояс бюджета.');
            Problem::check($this->db->executeStatement('UPDATE books SET default_timezone=? WHERE public.book_admin()
                AND default_timezone IS NOT DISTINCT FROM CAST(? AS text)',[$zone,$p['previousTimezone']])===1,
                'Часовой пояс бюджета изменился. Обнови страницу.',409);
        }
        self::setId($this->db,$p);
        return compact('name');
    }

    public function deleteBook(array $p, Accounts $accounts, string $secret): array
    {
        ResourcePolicy::installed()?->deleting($this->db);
        // Review and execution both take the book lock. Always count rows again, including both transfer legs.
        $book = $this->db->fetchAssociative(<<<'SQL'
            SELECT book,name,generation,
                (SELECT count(*) FROM entries WHERE kind<>'opening') AS entries,
                (SELECT max(version) FROM history) AS revision,
                (SELECT json_agg(address ORDER BY slot) FROM book_addresses a WHERE a.book=books.book) AS addresses,
                (SELECT json_agg(p ORDER BY id) FROM book_people p WHERE linked) AS members,
                (SELECT json_agg(id ORDER BY id) FROM book_invitations) AS invites,
                (SELECT json_agg(id ORDER BY id) FROM book_key_ids) AS keys
            FROM books
            SQL);
        $confirm = hash_hmac('sha256',json_encode([$book,$p['access']],JSON_THROW_ON_ERROR),$secret);
        $apply = array_key_exists('confirm',$p);
        Problem::check(!$apply || (is_string($p['confirm']) && hash_equals($confirm,$p['confirm'])),
            'Бюджет или сеанс изменился. Проверь удаление заново.',409);
        $sensitive = $book['entries']>20;
        if ($sensitive) $accounts->requireRecent($p,allowPassword:true);
        if (!$apply) {
            return ['deleted'=>false,'name'=>$book['name'],'entries'=>$book['entries'],'sensitive'=>$sensitive,'confirm'=>$confirm];
        }
        Problem::check(!$sensitive || ($p['allData']??false)===true,'Подтверди удаление бюджета со всеми данными.');
        Problem::check((bool)$this->db->fetchOne('SELECT delete_book()'),'Удаление недоступно. Проверь права и подтверди вход заново.',403);
        return ['deleted'=>true];
    }

    public function preferences(array $p): array
    {
        $values = $p['values']??null;
        Problem::check(is_array($values) && count($values)>0);
        $favorites = [
            'favoriteAccounts'=>"objects WHERE kind IN ('account','folder')",
            'favoriteCategories'=>"objects WHERE kind='category' AND NOT is_default",
            'favoriteSources'=>"objects WHERE kind='source' AND NOT is_default",
            'favoriteTags'=>"objects WHERE kind='tag'",
            'favoriteAssets'=>'assets WHERE NOT main',
        ];
        foreach ($values as $field=>$value) {
            $valid = match ($field) {
                'headerColor' => in_array($value,['','rose','coral','orange','amber','lime','green',
                    'teal','cyan','blue','indigo','violet','pink'],true),
                'defaultAccount','balanceUnit','reportUnit','statementUnit' => is_string($value) &&
                    ($value==='' || ($field==='defaultAccount'
                        ? $this->db->fetchOne("SELECT 1 FROM objects WHERE kind='account' AND id=?",[$value])
                        : $this->db->fetchOne('SELECT 1 FROM assets WHERE id=?',[$value]))),
                'tags','debts','archive','zeros','includeExcluded','dailyFollowForm','reportByAccount',
                'balanceConvert','reportCurrent','statementCurrent','receiptAuto' => is_bool($value),
                default => isset($favorites[$field]) && self::idList($value) && (!$value || count($value)===(int)$this->db->fetchOne(
                    "SELECT count(*) FROM ".$favorites[$field]." AND id IN (SELECT jsonb_array_elements_text(?::jsonb))",
                    [json_encode($value,JSON_THROW_ON_ERROR)])),
            };
            Problem::check($valid,'Проверь личные настройки бюджета.');
        }
        $this->db->executeStatement("UPDATE book_members SET preferences=preferences||CAST(? AS jsonb)
            WHERE member=current_setting('drengi.member') AND book=current_setting('drengi.book')",
            [json_encode($values,JSON_THROW_ON_ERROR)]);
        return ['ok'=>true];
    }

    private static function idList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value) && count($value)<=4000
            && array_all($value,static fn($v)=>is_string($v) && strlen($v)<=256 && !str_contains($v,"\0"));
    }
}

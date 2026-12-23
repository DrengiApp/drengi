<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\{Cookie,Response};

final class Accounts
{
    private ?string $cookieValue = null;
    private readonly string $ipBucket;

    public function __construct(private Connection $db, private string $digest, string $ip='local')
    {
        $this->ipBucket = hash('sha256','ip:'.$ip);
        // A fresh non-persistent connection per HTTP request.
        $this->db->fetchOne("SELECT set_config('drengi.session',?,false)",[$digest]);
    }

    public function current(array $p, bool $optional=false): ?array
    {
        $user = $this->db->fetchAssociative('SELECT u.id,u.login,u.launcher,u.theme FROM app_users u
            JOIN sessions s ON s.user_id=u.id WHERE s.digest=? AND s.expires>now() AND NOT u.service',[$this->digest]);
        if (!$user && $optional) return null;
        Problem::check((bool)$user,'Войди в свой аккаунт.',401);
        Problem::check(!array_key_exists('identity',$p) || $user['id']===$p['identity'],
            'В этом браузере сменился аккаунт. Войди заново.',401);
        return $user;
    }

    public function overview(): array
    {
        $user = $this->current([]);
        $books = $this->db->fetchAllAssociative("SELECT book,name,profile,admin,
            array_to_json(ARRAY(SELECT address FROM book_addresses a WHERE a.book=m.book AND slot>0 ORDER BY slot DESC)) AS logins
            FROM my_books m
            ORDER BY book='personal' DESC,lower(name),book");
        foreach ($books as &$book) $book['logins'] = json_decode($book['logins']);
        return compact('user','books');
    }

    public function start(string $id): void
    {
        $this->cookieValue = bin2hex(random_bytes(32));
        $this->db->executeStatement('DELETE FROM sessions WHERE expires<=now() OR digest=?',[$this->digest]);
        $this->digest = hash('sha256',$this->cookieValue);
        $this->db->executeStatement("INSERT INTO sessions(digest,expires,user_id) VALUES (?,now()+interval '30 days',?)",
            [$this->digest,$id]);
        $this->db->fetchOne("SELECT set_config('drengi.session',?,false)",[$this->digest]);
    }

    public function cookie(Response $response, string $name): Response
    {
        if ($this->cookieValue!==null) {
            $secure = (bool)getenv('DRENGI_ORIGIN');
            $response->headers->setCookie(Cookie::create($name,$this->cookieValue,time()+2592000,
                $secure?'/':'/api',null,$secure,true,false,'strict'));
        }
        return $response;
    }

    private static function login(array $p): string
    {
        $login = mb_strtolower(trim($p['login']??''));
        Problem::check($login!=='' && mb_strlen($login)<=64 && !str_contains($login,"\0"),'Введи логин до 64 символов.');
        return $login;
    }

    private static function passwordInput(mixed $s): string
    {
        Problem::check(is_string($s),'Введи пароль.');
        Problem::check(mb_strlen($s)<=256,'Пароль слишком длинный. Максимум 256 символов.');
        return $s;
    }

    // Reserve an attempt before password verification, outside any transaction rolled back on failure.
    public function limit(?array $credentials): void
    {
        $this->db->executeStatement('DELETE FROM login_limits WHERE until_at<=now()');
        $limits = [$this->ipBucket=>60];
        // Trying to register a name must not lock that person's existing account.
        if ($credentials) $limits[hash('sha256','login:'.self::login($credentials))] = 10;
        foreach ($limits as $key=>$max) {
            $n = $this->db->fetchOne("INSERT INTO login_limits VALUES (?,1,now()+interval '10 minutes')
                ON CONFLICT(bucket) DO UPDATE SET attempts=login_limits.attempts+1 RETURNING attempts",[$key]);
            Problem::check($n<=$max,'Слишком много попыток. Повтори через 10 минут.',429);
        }
    }

    private function reservePasswordCheck(): void
    {
        if (!$this->db->isTransactionActive()) throw new \LogicException('Password checks require a transaction.');
        // Take one slot per scope without waiting. Commit or rollback releases both, even on a failed login.
        foreach ([$this->ipBucket=>[1,2], 'password'=>[3,4,5,6]] as $bucket=>$slots) {
            foreach ($slots as $slot) {
                if ($this->db->fetchOne('SELECT pg_try_advisory_xact_lock(?,hashtext(?))',[$slot,$bucket])) continue 2;
            }
            throw new Problem('Сейчас много запросов на проверку пароля. Повтори через несколько секунд.',429);
        }
    }

    public function signIn(array $p, ?array $current): void
    {
        $login = self::login($p);
        Problem::check(!$current || $current['login']===$login,
            'В браузере открыт другой аккаунт. Сначала выйди из него или открой приватное окно.',409);
        $password = self::passwordInput($p['password']??'');
        $this->reservePasswordCheck();
        $user = $this->db->fetchAssociative('SELECT id,password_hash FROM app_users WHERE login=? FOR SHARE',[$login]);
        if (!$user) password_hash($password,PASSWORD_ARGON2ID);
        Problem::check($user && password_verify($password,$user['password_hash']),'Неверный логин или пароль.',401);
        $this->db->executeStatement('DELETE FROM login_limits WHERE bucket=?',[hash('sha256','login:'.$login)]);
        if (!$current) $this->start($user['id']);
    }

    public function theme(array $p, array $user): void
    {
        Problem::check(in_array($p['theme']??'', ['dark','light'],true));
        $this->db->executeStatement('UPDATE app_users SET theme=? WHERE id=?',[$p['theme'],$user['id']]);
    }

    // Registration is reachable only when accepting an invitation or claiming an empty server.
    public function credentials(array $p, ?array $user): void
    {
        $login = self::login($p);
        // Validate new names here so a previously registered account can still sign in.
        Problem::check(preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_.-]{0,63}$/uD',$login)===1,
            'Начни логин с буквы или цифры. Допустимы буквы, цифры, точка, дефис и подчёркивание.');
        $password = self::passwordInput($p['password']??'');
        Problem::check(mb_strlen($password)>=15 && trim($password)!=='' && !preg_match('/[\x00\r\n]/',$password),
            'Введи хотя бы 15 символов. Пароль не может состоять из одних пробелов.');
        $this->reservePasswordCheck();
        if ($user) {
            $hash = $this->db->fetchOne('SELECT password_hash FROM app_users WHERE id=? FOR UPDATE',[$user['id']]);
            Problem::check($hash===null && $user['launcher'] || is_string($hash)
                && password_verify(self::passwordInput($p['currentPassword']??''),$hash),'Неверный текущий пароль.',403);
        }
        $next = password_hash($password,PASSWORD_ARGON2ID);
        try {
            if ($user) {
                $this->db->executeStatement('UPDATE app_users SET login=?,password_hash=? WHERE id=?',[$login,$next,$user['id']]);
                $this->db->executeStatement('DELETE FROM sessions WHERE user_id=? AND digest<>?',[$user['id'],$this->digest]);
                $id = $user['id'];
            } else {
                $id = $this->db->fetchOne('INSERT INTO app_users(login,password_hash) VALUES(?,?) RETURNING id',[$login,$next]);
            }
        } catch (UniqueConstraintViolationException) {
            throw new Problem('Этот логин уже занят. Войди в свой аккаунт или выбери другой логин.',409);
        }
        $this->start($id);
    }
}

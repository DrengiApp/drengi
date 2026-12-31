<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpFoundation\{Cookie,Response};

final class Accounts
{
    // Not a password hash. NULL is reserved for accounts without a login, including the local launcher.
    public const DISABLED_PASSWORD = '!';
    public const RESET_MESSAGE = 'Пароль сброшен после 30 неверных кодов подряд. Обратись за новым паролем к администратору установки.';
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
        $user = $this->db->fetchAssociative('SELECT u.id,u.login,u.launcher,s.public_id AS "sessionId",s.masked,
            u.telegram_sub IS NOT NULL AS telegram,u.otp_secret IS NOT NULL AS otp,
            u.passkey_handle IS NOT NULL AND (SELECT passkeys<>\'off\' FROM login_options) AS passkey,
            cardinality(u.otp_recovery) AS "recoveryLeft", u.password_hash IS NOT DISTINCT FROM ? AS "passwordReset"
            FROM app_users u JOIN sessions s ON s.user_id=u.id WHERE s.digest=? AND s.expires>now() AND NOT u.service',
            [self::DISABLED_PASSWORD,$this->digest]);
        if (!$user && $optional) return null;
        Problem::check((bool)$user,'Войди в свой аккаунт.',401);
        Problem::check(!array_key_exists('identity',$p) || $user['id']===$p['identity'],
            'В этом браузере сменился аккаунт. Войди заново.',401);
        return $user;
    }

    public function canConfirm(array $p): bool
    {
        $user = $this->current($p);
        return $user['otp'] || $user['passkey'];
    }

    public function overview(): array
    {
        $user = $this->current([]);
        $user += $this->db->fetchAssociative('SELECT * FROM my_rights') ?: [];
        if ($policy=ResourcePolicy::installed()) $user['bookQuota'] = $policy->account($this->db);
        if ($user['telegram']) {
            $profile = $this->db->fetchOne('SELECT telegram_profile FROM app_users WHERE id=?',[$user['id']]);
            if ($profile) $user['telegramProfile'] = json_decode($profile,true);
        }
        return ['user'=>$user,'books'=>$this->books($user['id'])];
    }

    private function books(string $id): array
    {
        $books = $this->db->fetchAllAssociative("SELECT book,name,profile,admin,header_color AS \"headerColor\",
            array_to_json(ARRAY(SELECT address FROM book_addresses a WHERE a.book=m.book ORDER BY slot DESC)) AS ids
            FROM my_book_overview m
            ORDER BY array_position((SELECT book_order FROM app_users WHERE id=?),book),
                book='personal' DESC,lower(name),book",[$id]);
        foreach ($books as &$book) $book['ids'] = json_decode($book['ids']);
        return $books;
    }

    public function moveBook(array $p, array $user): void
    {
        $this->db->transactional(function () use ($p,$user) {
            $this->db->fetchOne('SELECT id FROM app_users WHERE id=? FOR UPDATE',[$user['id']]);
            $ids = array_column($this->books($user['id']),'book');
            Problem::check(($p['previous']??null)===$ids,'Список бюджетов изменился. Повтори перемещение.',409);
            $from = $p['from']??null;
            $to = $p['to']??null;
            Problem::check(is_int($from) && is_int($to) && isset($ids[$from],$ids[$to]),'Проверь позицию бюджета.');
            if ($from===$to) return;
            $moved = array_splice($ids,$from,1);
            array_splice($ids,$to,0,$moved);
            $this->db->executeStatement('UPDATE app_users SET book_order=ARRAY(SELECT jsonb_array_elements_text(?::jsonb)) WHERE id=?',
                [json_encode($ids,JSON_THROW_ON_ERROR),$user['id']]);
        });
    }

    public function start(string $id, ?string $factor=null, bool $masked=false): void
    {
        $this->cookieValue = bin2hex(random_bytes(32));
        // Keep the mask when reauthentication rotates this browser's cookie.
        $old = $this->digest;
        $this->digest = hash('sha256',$this->cookieValue);
        $this->db->executeStatement("WITH previous AS (
                DELETE FROM sessions WHERE expires<=now() OR digest=? RETURNING user_id,expires,masked
            )
            INSERT INTO sessions(digest,expires,user_id,verified_by,verified_until,masked)
            VALUES (?,now()+interval '30 days',?,?,CASE WHEN ?::text IS NOT NULL THEN clock_timestamp()+interval '10 minutes' END,
                ?::boolean OR EXISTS(SELECT 1 FROM previous WHERE user_id=? AND expires>now() AND masked))",
            [$old,$this->digest,$id,$factor,$factor,$masked?'true':'false',$id]);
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

    private static function newLogin(array $p): string
    {
        $login = self::login($p);
        // Validate new names here so a previously registered account can still sign in.
        Problem::check(preg_match('/^[\p{L}\p{N}][\p{L}\p{N}_.-]{0,63}$/uD',$login)===1,
            'Начни логин с буквы или цифры. Допустимы буквы, цифры, точка, дефис и подчёркивание.');
        return $login;
    }

    private static function passwordInput(#[\SensitiveParameter] mixed $s): string
    {
        Problem::check(is_string($s) && mb_check_encoding($s,'UTF-8'),'Введи пароль.');
        Problem::check(mb_strlen($s)<=256,'Пароль слишком длинный. Максимум 256 символов.');
        return $s;
    }

    private static function newPassword(#[\SensitiveParameter] mixed $input): string
    {
        $password = self::passwordInput($input);
        Problem::check(mb_strlen($password)>=15 && trim($password)!=='' && !preg_match('/[\x00\r\n]/',$password),
            'Введи хотя бы 15 символов. Пароль не может состоять из одних пробелов.');
        return $password;
    }

    // Console only. Do not change sessions, second factors or the IP rate limit.
    public static function resetPassword(Connection $db, string $login, #[\SensitiveParameter] string $password): void
    {
        $login = self::login(['login'=>$login]);
        $hash = password_hash(self::newPassword($password),PASSWORD_ARGON2ID);
        $db->transactional(static function () use ($db,$login,$hash) {
            Problem::check($db->executeStatement('UPDATE app_users SET password_hash=?,otp_failures=0
                WHERE login=? AND NOT service',[$hash,$login])===1,'Аккаунт с таким логином не найден.');
            $db->executeStatement('DELETE FROM login_limits WHERE bucket=?',[hash('sha256','login:'.$login)]);
        });
    }

    // Console only. A passwordless account can be recovered without changing its ID or memberships.
    public static function resetPasskeys(Connection $db, string $id, ?string $login, #[\SensitiveParameter] ?string $password): void
    {
        $db->transactional(static function () use ($db,$id,$login,$password) {
            $row = $db->fetchAssociative('SELECT login,passkey_handle,telegram_sub IS NOT NULL AND
                (SELECT login_box IS NOT NULL FROM login_options) AS telegram FROM app_users
                WHERE id::text=? AND NOT service AND passkey_handle IS NOT NULL FOR UPDATE',[$id]);
            Problem::check((bool)$row,'Аккаунт с таким ID Дренег и ключами доступа не найден.');
            if ($login!==null) {
                Problem::check($row['login']===null,'У аккаунта уже есть логин. Для смены пароля используй reset-password.');
                $name = self::newLogin(['login'=>$login]);
                $hash = password_hash(self::newPassword($password),PASSWORD_ARGON2ID);
                try {
                    $db->executeStatement('UPDATE app_users SET login=?,password_hash=? WHERE id=?',[$name,$hash,$id]);
                } catch (UniqueConstraintViolationException) {
                    throw new Problem('Этот логин уже занят.');
                }
            } else {
                Problem::check($row['login']!==null || $row['telegram'],'Для восстановления доступа укажи новый логин после ID Дренег.');
            }
            $db->executeStatement('DELETE FROM passkeys WHERE handle=?',[$row['passkey_handle']]);
            $db->executeStatement('UPDATE app_users SET passkey_handle=NULL WHERE id=?',[$id]);
            $db->executeStatement('DELETE FROM sessions WHERE user_id=?',[$id]);
        });
    }

    private static function limitBucket(array $credentials): string
    {
        // The ID of an account without a login comes from the database, never from the sign-in form.
        return hash('sha256',!isset($credentials['login']) && isset($credentials['id'])
            ? 'telegram:'.$credentials['id'] : 'login:'.self::login($credentials));
    }

    // Reserve an attempt before password verification, outside any transaction rolled back on failure.
    public function limit(?array $credentials): void
    {
        $this->db->executeStatement('DELETE FROM login_limits WHERE until_at<=now()');
        $limits = [$this->ipBucket=>60];
        // Trying to register a name must not lock that person's existing account.
        if ($credentials) $limits[self::limitBucket($credentials)] = 10;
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

    public function withPasswordVerification(callable $action): mixed
    {
        $out = $this->db->transactional(function () use ($action) {
            try {
                return $action();
            } catch (OtpFailure $failure) {
                // Still holding the same account lock as password_verify. Report the rejection only after commit.
                $count = $this->db->fetchOne('UPDATE app_users SET otp_failures=(otp_failures+1)%30
                    WHERE id=? RETURNING otp_failures',[$failure->userId]);
                if ($count!==0) return $failure->reason;
                $this->db->executeStatement('UPDATE app_users SET password_hash=? WHERE id=?',
                    [self::DISABLED_PASSWORD,$failure->userId]);
                return new Problem(self::RESET_MESSAGE,422,['step'=>'passwordReset']);
            }
        });
        if ($out instanceof Problem) throw $out;
        return $out;
    }

    public function signIn(array $p, ?array $current, bool $allowRecovery=true): void
    {
        $login = self::login($p);
        Problem::check(!$current || $current['login']===$login,
            'В браузере открыт другой аккаунт. Сначала выйди из него или открой приватное окно.',409);
        $password = self::passwordInput($p['password']??'');
        $this->reservePasswordCheck();
        $user = $this->db->fetchAssociative('SELECT id,login,password_hash,otp_secret,otp_step FROM app_users WHERE login=? FOR UPDATE',[$login]);
        $active = $user && $user['password_hash']!==self::DISABLED_PASSWORD;
        if (!$active) password_hash($password,PASSWORD_ARGON2ID);
        Problem::check($active && password_verify($password,$user['password_hash']),'Неверный логин или пароль.',401);
        $factor = $this->finishVerification($user,$p,$allowRecovery);
        if (!$current || $factor!==null) $this->start($user['id'],$factor);
    }

    public function registerTelegram(string $subject, ?string $installationInvite=null): void
    {
        try {
            $id = $installationInvite===null
                ? $this->db->fetchOne('INSERT INTO app_users(telegram_sub) VALUES(?) RETURNING id',[$subject])
                : $this->db->fetchOne('SELECT register_invited_user(?,NULL,NULL,?)',[$installationInvite,$subject]);
        } catch (UniqueConstraintViolationException) {
            throw new Problem('Этот Telegram уже подключён. Начни вход заново.',409);
        }
        Problem::check((bool)$id,InstallationInvites::GONE,410);
        $this->start($id);
    }

    public function telegramSignIn(string $subject, string $version, array $p, string $choice): void
    {
        $row = $this->db->fetchAssociative('SELECT id,login,otp_secret,otp_step,launcher,password_hash,
            EXISTS(SELECT FROM server_setup WHERE owner_id=u.id) AS owner
            FROM app_users u WHERE telegram_sub=? AND auth_version=? AND NOT service FOR UPDATE',[$subject,$version]);
        Problem::check((bool)$row,'Привязка Telegram изменилась. Начни вход заново.',409);
        if ($row['password_hash']===self::DISABLED_PASSWORD) throw new Problem(self::RESET_MESSAGE,403);
        $recover = $choice==='recover';
        $reauth = $choice==='reauth';
        if ($reauth) {
            Problem::check($row['id']===$this->current($p)['id'],'Аккаунт изменился. Повтори подтверждение.',409);
        }
        if ($recover) {
            Problem::check($row['login']!==null && !$row['launcher'] && !$row['owner'] && $row['otp_secret']!==null,
                'Для восстановления нужен ранее подключённый код из приложения. Владельцу доступна только консоль.',403);
            $password = self::newPassword($p['password']??null);
            $this->reservePasswordCheck();
        }
        try {
            $factor = $this->finishVerification($row,$p,!$recover && (!$reauth || ($p['appOnly']??true)===false));
        } catch (OtpFailure $failure) {
            // The password was not presented. Only the rate limit applies to this attempt.
            throw $failure->reason;
        }
        if ($recover) {
            $this->db->executeStatement('UPDATE app_users SET password_hash=? WHERE id=?',
                [password_hash($password,PASSWORD_ARGON2ID),$row['id']]);
            $this->db->executeStatement('DELETE FROM sessions WHERE user_id=?',[$row['id']]);
        }
        // Only an explicit, session-bound confirmation opens the ten-minute window.
        $this->start($row['id'],$reauth ? ($factor??'telegram') : null);
    }

    public function setTelegram(?string $subject, ?array $confirmation): void
    {
        Problem::check($subject!==null || !ResourcePolicy::installed()?->requiresTelegram(),
            'На этой установке нельзя отключить Telegram самостоятельно.',403);
        // A newly created account or a just-completed password sign-in already proved control.
        $row = $confirmation===null ? $this->current([]) : $this->confirm($confirmation);
        Problem::check($row['login']!==null,'Сначала задай логин и пароль.',403);
        try {
            $changed = $this->db->executeStatement('UPDATE app_users SET telegram_sub=?,telegram_profile=NULL WHERE id=? AND NOT service
                AND (telegram_sub IS NULL)=(?::text IS NOT NULL)',[$subject,$row['id'],$subject]);
        } catch (UniqueConstraintViolationException) {
            throw new Problem('Этот Telegram уже подключён к другому аккаунту.',409);
        }
        Problem::check($changed===1,'Привязка уже менялась. Сначала проверь настройки аккаунта.',409);
        $this->db->executeStatement('DELETE FROM sessions WHERE user_id=? AND digest<>?',[$row['id'],$this->digest]);
        if ($confirmation!==null) $this->start($row['id']);
    }

    private function finishVerification(array $row, array $p, bool $allowRecovery): ?string
    {
        $factor = null;
        if ($row['otp_secret']!==null) {
            $code = $p['otp']??'';
            if (!is_string($code) || trim($code)==='') throw new Problem('Введи одноразовый код из приложения.',422,['step'=>'otp']);
            try {
                if ($allowRecovery && strlen($code)>6) {
                    TwoFactor::useRecovery($this->db,$row['id'],$code);
                    $factor = 'recovery';
                } else {
                    $step = TwoFactor::step($row['id'],$row['otp_secret'],$code,$row['otp_step']);
                    $this->db->executeStatement('UPDATE app_users SET otp_step=?,otp_failures=0 WHERE id=?',[$step,$row['id']]);
                    $factor = 'app';
                }
            } catch (Problem $e) {
                if ($e->getCode()!==422) throw $e;
                throw new OtpFailure($row['id'],$e);
            }
        }
        if ($row['login']!==null || !$row['launcher']) {
            $this->db->executeStatement('DELETE FROM login_limits WHERE bucket=?',[self::limitBucket($row)]);
        }
        return $factor;
    }

    public function lockedAccount(array $p): array
    {
        $row = $this->db->fetchAssociative('SELECT id,login,launcher,password_hash,otp_secret,otp_step,
            passkey_handle,telegram_sub IS NOT NULL AS telegram
            FROM app_users WHERE id=? FOR UPDATE',[$p['identity']]);
        // A concurrent password change or factor reset may have revoked this session while we waited.
        $row['passkey'] = $this->current($p)['passkey'];
        return $row;
    }

    private function confirm(array $p, bool $allowRecovery=false): array
    {
        $this->reservePasswordCheck();
        $row = $this->lockedAccount($p);
        if ($row['password_hash']===self::DISABLED_PASSWORD) throw new Problem(self::RESET_MESSAGE,403,['step'=>'passwordReset']);
        Problem::check($row['password_hash']===null && $row['launcher'] || $row['password_hash']!==null
            && password_verify(self::passwordInput($p['currentPassword']??''),$row['password_hash']),'Неверный текущий пароль.',403);
        $row['factor'] = $this->finishVerification($row,$p,$allowRecovery);
        return $row;
    }

    public function reauthenticate(array $p): array
    {
        $row = $this->confirm($p,allowRecovery:($p['appOnly']??true)===false);
        Problem::check($row['factor']!==null || (($p['passwordOnly']??false)===true && $row['password_hash']!==null),
            'Сначала подключи одноразовые коды в своём аккаунте.',403);
        $this->start($row['id'],$row['factor']??'password');
        return $this->overview();
    }

    // Check inside the protected write. A successful action never extends the session's verification.
    public function requireRecent(array $p, bool $allowRecovery=false, bool $allowPassword=false): void
    {
        $row = $this->lockedAccount($p);
        $passwordOnly = $row['otp_secret']===null;
        $key = $row['passkey'];
        Problem::check(!$passwordOnly || $allowPassword || $key,'Сначала подключи одноразовые коды или ключ доступа.',403);
        if ($row['password_hash']===null && !$row['telegram'] && !$key) {
            throw new Problem('Сначала задай логин и пароль в настройках аккаунта.',403,['step'=>'credentials']);
        }
        $factor = $this->db->fetchOne('SELECT verified_by FROM sessions WHERE digest=? AND user_id=?
            AND expires>clock_timestamp() AND verified_until>clock_timestamp() FOR SHARE',[$this->digest,$row['id']]);
        if ($factor==='passkey' && $key) return;
        $verified = $passwordOnly ? $allowPassword &&
            (($factor==='password' && $row['password_hash']!==null) || ($factor==='telegram' && $row['telegram']))
            : $factor==='app' || ($allowRecovery && $factor==='recovery');
        if (!$verified) {
            throw new Problem('Подтверди вход ещё раз.',403,['step'=>'reauth','appOnly'=>!$allowRecovery,'passwordOnly'=>$passwordOnly && $allowPassword]);
        }
    }

    public function changeOtp(string $action, array $p, bool $masked): array
    {
        $id = $p['identity'];
        if ($action==='otpDisable' || $action==='otpRegenerate') {
            Problem::check($this->current($p)['otp'],'Сначала подключи одноразовые коды.',403);
            $this->requireRecent($p,allowRecovery:true);
            if ($action==='otpDisable') {
                TwoFactor::reset($this->db,$id);
                $this->start($id,masked:$masked);
                return $this->overview();
            }
        } else {
            if ($action==='otpSetup' && (($p['telegram']??false)===true || ($p['recent']??false)===true)) {
                $this->requireRecent($p,allowPassword:true);
                $row = $this->lockedAccount($p);
                if (($p['telegram']??false)===true) Problem::check($row['telegram'],'Telegram не подключён.',403);
            } else {
                $row = $action==='otpEnable' ? $this->lockedAccount($p) : $this->confirm($p);
            }
            Problem::check($row['otp_secret']===null,'Настройки уже изменились. Обнови страницу.',409);
            if ($action==='otpSetup') return TwoFactor::setup($this->db,$this->digest,$row);
            $box = $this->db->fetchOne('SELECT otp_draft FROM sessions WHERE digest=? AND otp_until>clock_timestamp() FOR UPDATE',
                [$this->digest]);
            Problem::check(is_string($box),'Время настройки истекло. Получи новый QR-код.',410);
            $step = TwoFactor::step($id,$box,$p['otp']??null,null);
            $this->db->executeStatement('UPDATE app_users SET otp_secret=?,otp_step=? WHERE id=?',[$box,$step,$id]);
            $this->db->executeStatement('DELETE FROM sessions WHERE user_id=?',[$id]);
            $this->start($id,masked:$masked);
        }
        $codes = TwoFactor::issueRecovery($this->db,$id);
        return $this->overview()+['recoveryCodes'=>$codes];
    }

    public function maskAmounts(array $p, array $user): void
    {
        Problem::check(is_bool($p['masked']??null));
        Problem::check(($p['sessionId']??null)===$user['sessionId'],'Сеанс изменился. Обнови страницу.',409);
        $changed = $this->db->executeStatement('UPDATE sessions SET masked=? WHERE digest=? AND expires>clock_timestamp()',
            [$p['masked']?'true':'false',$this->digest]);
        Problem::check($changed===1,'Войди в свой аккаунт.',401);
    }

    // The caller must enforce the installation policy, invitation or initial setup code.
    public function credentials(array $p, ?array $user, ?string $installationInvite=null): void
    {
        $login = self::newLogin($p);
        $password = self::newPassword($p['password']??'');
        if ($user && $user['login']===null && ($user['telegram'] || $user['passkey'])) {
            $this->requireRecent($p,allowPassword:true);
            $this->reservePasswordCheck();
        } elseif ($user) $this->confirm($p,allowRecovery:true);
        else $this->reservePasswordCheck();
        $next = password_hash($password,PASSWORD_ARGON2ID);
        try {
            if ($user) {
                $this->db->executeStatement('UPDATE app_users SET login=?,password_hash=? WHERE id=?',[$login,$next,$user['id']]);
                $this->db->executeStatement('DELETE FROM sessions WHERE user_id=? AND digest<>?',[$user['id'],$this->digest]);
                $id = $user['id'];
            } elseif ($installationInvite!==null) {
                $id = $this->db->fetchOne('SELECT register_invited_user(?,?,?)',[$installationInvite,$login,$next]);
                Problem::check((bool)$id,InstallationInvites::GONE,410);
            } else {
                $id = $this->db->fetchOne('INSERT INTO app_users(login,password_hash) VALUES(?,?) RETURNING id',[$login,$next]);
            }
        } catch (UniqueConstraintViolationException) {
            throw new Problem('Этот логин уже занят. Войди в свой аккаунт или выбери другой логин.',409);
        }
        $this->start($id);
    }
}

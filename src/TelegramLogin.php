<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class TelegramLogin
{
    private const EXPIRED = 'Попытка входа устарела. Начни заново в том же браузере.';
    private const CONFLICT = 'В этом браузере сменился аккаунт. Начни заново.';

    public function __construct(private Connection $db, private Accounts $accounts, private Budgets $budgets,
        private TelegramOidc $client, private string $version) {}

    public function begin(array $p, #[\SensitiveParameter] string $verifier): array
    {
        $intent = $p['intent']??null;
        $user = $this->accounts->current($p,true);
        Problem::check(in_array($intent,['login','link','recover','reauth'],true));
        Problem::check(in_array($intent,['link','reauth'],true)===(bool)$user,self::CONFLICT,409);
        if ($intent==='reauth') {
            Problem::check(isset($p['identity']) && $user['telegram'],'Сначала подключи Telegram к этому аккаунту.',403);
        } elseif ($user) {
            Problem::check(isset($p['identity']) && ($user['telegram'] || $user['login']!==null),'Для подключения Telegram нужны логин и пароль.',409);
            if ($user['telegram']) {
                Problem::check((bool)$this->db->fetchOne('SELECT 1 FROM login_options o WHERE o.chat_name IS NOT NULL
                    AND NOT EXISTS(SELECT FROM telegram_links l WHERE l.bot_id=o.bot_id)'),
                    'Telegram уже подключён. Открой настройки заново.',409);
            }
        }
        $this->accounts->limit(null);
        $invitation = null;
        if (isset($p['token'])) {
            Problem::check($intent==='login');
            if (InstallationInvites::matches($p['token'])) {
                $invitation = InstallationInvites::digest($p['token']);
                (new InstallationInvites($this->db))->preview($invitation);
            } else {
                $this->budgets->preview($p);
                $invitation = hash('sha256',$p['token']);
            }
        }
        $state = bin2hex(random_bytes(32));
        $this->db->executeStatement('DELETE FROM telegram_attempts WHERE expires<=now()');
        $this->db->executeStatement("INSERT INTO telegram_attempts(digest,version,intent,session_digest,invitation)
            VALUES(?,?,?,CASE WHEN ? IN ('link','reauth') THEN current_setting('drengi.session') END,?)",
            [hash('sha256',$state.$verifier),$this->version,$intent,$intent,$invitation]);
        return ['url'=>$this->client->url($state,$verifier)];
    }

    private function attempt(array $p, #[\SensitiveParameter] string $verifier, bool $lock=false): array
    {
        $state = $p['state']??null;
        Problem::check(is_string($state) && preg_match('/^[a-f0-9]{64}$/D',$state) && strlen($verifier)===64,self::EXPIRED,410);
        $row = $this->db->fetchAssociative("SELECT a.*,o.registration,o.bot_id,o.chat_name,o.first_book FROM telegram_attempts a
            JOIN login_options o USING(version) WHERE a.digest=? AND a.version=? AND a.expires>clock_timestamp()
            AND (a.session_digest IS NULL OR a.session_digest=current_setting('drengi.session'))".
            ($lock?' FOR UPDATE OF a':''),[hash('sha256',$state.$verifier),$this->version]);
        Problem::check((bool)$row,self::EXPIRED,410);
        $user = $this->accounts->current($p,true);
        Problem::check(($row['session_digest']!==null)===(bool)$user,self::CONFLICT,409);
        return $row;
    }

    public function exchange(#[\SensitiveParameter] array $p, #[\SensitiveParameter] string $verifier): array
    {
        $row = $this->attempt($p,$verifier);
        Problem::check($row['subject']===null,self::EXPIRED,410);
        $this->accounts->limit(null);
        Problem::check(is_string($p['code']??null),'Telegram не подтвердил вход.',403);
        $identity = $this->client->exchange($p['code'],$verifier);
        // The issuer is fixed and verified by TelegramOidc. Only sub identifies a person.
        $subject = $identity['sub'];
        $user = $this->db->fetchAssociative('SELECT id,auth_version,otp_secret IS NOT NULL AS otp,launcher,login IS NOT NULL AS password,
            EXISTS(SELECT FROM server_setup WHERE owner_id=u.id) AS owner FROM app_users u WHERE telegram_sub=?',[$subject]);
        $step = $row['intent'];
        $local = $row['session_digest']!==null ? $this->accounts->current($p) : null;
        if ($step==='reauth') {
            Problem::check($user && $user['id']===$local['id'],'Подтверди вход через Telegram, подключённый к этому аккаунту.',403);
        } elseif ($local && $local['telegram']) {
            // An older binding or a changed bot needs proof for the same account, never a new subject.
            Problem::check($user && $user['id']===$local['id'],'Выбери Telegram, уже подключённый к этому аккаунту Дренег.',409);
            Problem::check($identity['chatId']!==null,'Telegram не передал ID для личного чата.',409);
            $step = 'login';
        } elseif ($local) {
            Problem::check(!$user,'Этот Telegram уже подключён к аккаунту.',409);
        }
        if ($step==='recover') Problem::check($user && $user['password'] && $user['otp'] && !$user['owner'] && !$user['launcher'],
            'Восстановление недоступно. Нужны привязанный Telegram и приложение с кодами. Владельцу доступна только консоль.',403);
        if ($step==='login' && !$user) $step='choose';
        $installationInvite = $invite = null;
        if (InstallationInvites::matches($row['invitation'])) {
            $installationInvite = (new InstallationInvites($this->db))->preview($row['invitation']);
            Problem::check(!$user,'Этот Telegram уже подключён к аккаунту. Приглашение предназначено для нового аккаунта. Ссылка не использована.',409);
        } elseif ($row['invitation']!==null) {
            $invite = $this->budgets->preview([],$row['invitation']);
        }
        $canCreate = $invite ? $invite['canRegister'] : ($installationInvite!==null || $row['registration']!=='invite');
        Problem::check($this->db->executeStatement('UPDATE telegram_attempts SET subject=?,auth_version=?,chat_id=?,display_name=?,username=?
            WHERE digest=? AND subject IS NULL AND expires>clock_timestamp() AND version=(SELECT version FROM login_options)',
            [$subject,$user['auth_version']??null,$identity['chatId'],$identity['name'],$identity['username'],$row['digest']])===1,self::EXPIRED,410);
        $firstBook = $step==='choose' && $row['invitation']===null && $row['first_book'];
        return compact('step','invite','installationInvite','canCreate','firstBook')+['name'=>$identity['name'],'username'=>$identity['username'],'login'=>$local['login']??null,
            'otp'=>$local['otp']??$user['otp']??false];
    }

    public function complete(#[\SensitiveParameter] array $p, #[\SensitiveParameter] string $verifier): array
    {
        $row = $this->attempt($p,$verifier);
        Problem::check($row['subject']!==null,self::EXPIRED,410);
        $choice = $p['choice']??null;
        Problem::check(!InstallationInvites::matches($row['invitation']) || $choice==='register',
            'Это приглашение предназначено для нового аккаунта.',403);
        Problem::check(match($row['intent']) {
            'login'=>in_array($choice,['login','register','connect'],true),
            'link'=>$choice===($row['auth_version']===null ? 'link' : 'login'),
            'recover'=>$choice==='recover',
            'reauth'=>$choice==='reauth' && isset($p['identity']),
        });
        Problem::check(($row['auth_version']!==null)===in_array($choice,['login','recover','reauth'],true),
            'Выбери доступный способ входа.',409);
        $credentials = match($choice) {
            'link'=>$this->accounts->current($p),
            'connect'=>['login'=>$p['login']??null],
            'register'=>null,
            default=>$this->db->fetchAssociative('SELECT id,login FROM app_users WHERE telegram_sub=?',[$row['subject']]) ?: null,
        };
        $this->accounts->limit($credentials);
        return $this->accounts->withPasswordVerification(function () use ($p,$choice,$verifier) {
            $row = $this->attempt($p,$verifier,true);
            $subject = $row['subject'];
            $digest = $row['invitation'];
            $out = [];
            if ($choice==='register') {
                Problem::check($digest!==null || $row['registration']!=='invite','Нужно приглашение.',403);
                $manual = isset($p['login']) || isset($p['password']);
                if ($digest===null && !$manual) {
                    $this->accounts->registerTelegram($subject);
                } else {
                    $data = ['login'=>$p['login']??null,'password'=>$p['password']??null];
                    if (!$manual) {
                        $out['backup'] = $data = ['login'=>'user-'.bin2hex(random_bytes(6)),'password'=>bin2hex(random_bytes(16))];
                    }
                    if ($digest!==null && !InstallationInvites::matches($digest)) {
                        $out += $this->budgets->join($data+['profile'=>$p['profile']??null],$this->accounts,true,$digest);
                    } else {
                        $this->accounts->credentials($data,null,$digest);
                    }
                    $this->accounts->setTelegram($subject,null);
                }
                if ($digest===null && isset($p['firstBook'])) $out += $this->budgets->firstBook($p['firstBook']);
            } elseif ($choice==='link') {
                $user = $this->accounts->current($p);
                $this->accounts->setTelegram($subject,['identity'=>$user['id']]+$p);
            } else {
                if ($choice==='connect') {
                    $this->accounts->signIn($p,null,allowRecovery:false);
                    $this->accounts->setTelegram($subject,null);
                } else {
                    $this->accounts->telegramSignIn($subject,$row['auth_version'],$p,$choice);
                }
                if ($digest!==null) {
                    $book = $this->budgets->preview([],$digest)['book'];
                    if (!$this->db->fetchOne('SELECT 1 FROM my_books WHERE book=?',[$book])) {
                        $this->budgets->join(['identity'=>$this->accounts->current([])['id'],'profile'=>$p['profile']??null],
                            $this->accounts,false,$digest);
                    }
                    $out['book'] = $book;
                }
            }
            // Only publish signed profile fields once all required factors have succeeded.
            $profile = ['name'=>$row['display_name']??'','username'=>$row['username']??'','id'=>$row['chat_id']];
            $this->db->executeStatement('UPDATE app_users SET telegram_profile=? WHERE telegram_sub=?',
                [json_encode($profile,JSON_THROW_ON_ERROR),$subject]);
            // A completed sign-in or verified link identifies the sender. Budget consent is separate.
            if (in_array($row['intent'],['login','link'],true) && $row['bot_id'] && $row['chat_id']) {
                $id = $this->accounts->current([])['id'];
                $this->db->executeStatement('DELETE FROM telegram_links WHERE user_id=? AND (bot_id<>? OR chat_id<>?)',
                    [$id,$row['bot_id'],$row['chat_id']]);
                $linked = $this->db->executeStatement('INSERT INTO telegram_links(user_id,bot_id,chat_id)
                    SELECT ?,bot_id,? FROM login_options WHERE version=? AND bot_id=? ON CONFLICT DO NOTHING',
                    [$id,$row['chat_id'],$this->version,$row['bot_id']]);
                if ($linked && $row['chat_name'] && in_array($choice,['link','connect'],true)) $out['chat'] = $row['chat_name'];
            }
            $this->db->executeStatement('DELETE FROM telegram_attempts WHERE digest=?',[$row['digest']]);
            if ($choice==='reauth') $out['session'] = $this->accounts->overview();
            return $out+['ok'=>true];
        });
    }
}

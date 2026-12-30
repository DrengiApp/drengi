<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class TelegramSettings
{
    private const CHANGED = 'Настройки Telegram изменились. Открой их заново.';

    private SecretBox $box;

    public function __construct(private Connection $db, #[\SensitiveParameter] string $key, private \Closure $lookup=self::getMe(...))
    {
        $this->box = new SecretBox($key);
    }

    private static function getMe(#[\SensitiveParameter] string $token): array
    {
        // The Bot API requires the token in the path. Never log the URL or return the upstream error.
        $curl = curl_init('https://api.telegram.org/bot'.$token.'/getMe');
        curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>10,CURLOPT_MAXFILESIZE=>65536]);
        $body = curl_exec($curl);
        $status = curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        Problem::check(!in_array($status,[400,401,404],true),'Telegram не принял токен. Проверь его в BotFather.');
        Problem::check($status!==429,'Слишком много проверок. Попробуй позже.',429);
        $reply = is_string($body) ? json_decode($body,true,16) : null;
        Problem::check($status===200 && ($reply['ok']??null)===true && is_array($reply['result']??null),
            'Не удалось связаться с Telegram. Повтори проверку позже.',502);
        return $reply['result'];
    }

    private function verify(#[\SensitiveParameter] mixed $token): array
    {
        Problem::check(is_string($token) && preg_match('/^([1-9][0-9]{0,15}):[A-Za-z0-9_-]{20,128}$/D',$token,$match)===1,
            'Вставь токен бота целиком из BotFather.');
        $result = ($this->lookup)($token);
        Problem::check(($result['is_bot']??null)===true && is_int($result['id']??null) && (string)$result['id']===$match[1]
            && is_string($result['username']??null) && preg_match('/^[a-zA-Z0-9_]{1,64}$/D',$result['username'])===1
            && is_string($result['first_name']??null),'Telegram не подтвердил данные бота.',502);
        return ['id'=>$match[1],'username'=>$result['username'],'name'=>$result['first_name']];
    }

    public function client(string $origin, ?\Closure $transport=null): array
    {
        $row = $this->db->fetchAssociative('SELECT version,login_box FROM login_options');
        Problem::check(isset($row['login_box']),'Вход через Telegram недоступен.',403);
        $config = $this->box->read($row['login_box']);
        $args = [$config['id'],$config['secret'],$origin.'/auth/telegram'];
        if ($transport!==null) $args[] = $transport;
        return [new TelegramOidc(...$args),$row['version']];
    }

    public function receiver(?\Closure $transport=null): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM telegram_bot');
        if (!$row) return null;
        $token = $this->box->read($row['chat_box'])['token']??'';
        Problem::check(str_starts_with($token,$row['bot_id'].':'),'Проверь ключ подключения бота.',503);
        $client = $transport ? new TelegramApi($token,$transport) : new TelegramApi($token);
        return [$row['bot_id'],$row['version'],$client];
    }

    private function write(string $version, #[\SensitiveParameter] ?array $config): string
    {
        $box = $config===null ? null : $this->box->seal($config);
        $client = !isset($config['clientSecret']) ? null :
            $this->box->seal(['id'=>$config['bot']['id'],'secret'=>$config['clientSecret']]);
        $bot = $client===null ? null : $config['bot'];
        $chat = $bot && $config['chat'] ? $this->box->seal(['token'=>$config['token']]) : null;
        // Check the version and the session policy again after a potentially slow getMe.
        $next = $this->db->fetchOne("UPDATE installation_telegram SET box=?,login_box=?,bot_id=?,chat_name=?,chat_box=?,version=gen_random_uuid(),
            registration=CASE WHEN ?::text IS NULL AND registration='telegram' THEN 'invite' ELSE registration END
            WHERE version=? RETURNING version",[$box,$client,$bot['id']??null,$chat ? $bot['username'] : null,$chat,$client,$version]);
        Problem::check(is_string($next),self::CHANGED,409);
        return $next;
    }

    public function handle(string $action, #[\SensitiveParameter] array $p): array
    {
        $row = $this->db->fetchAssociative('SELECT version,box,registration,passkeys,login_box IS NOT NULL AS enabled,
            chat_box IS NOT NULL AS chatting FROM installation_telegram');
        Problem::check((bool)$row,'Подтверди доступ к управлению установкой.',403);
        $row['passkeys'] = Passkeys::mode($row['passkeys']);
        $version = $row['version'];
        $config = $row['box']===null ? null : $this->box->read($row['box']);
        if ($action!=='telegramSettings') Problem::check(($p['version']??null)===$version,self::CHANGED,409);
        if ($action==='registrationSave') {
            $mode = $p['registration']??null;
            Problem::check(in_array($mode,['invite','telegram','open'],true),'Выбери режим регистрации.');
            Problem::check($mode!=='open' || !ResourcePolicy::installed()?->requiresTelegram(),
                'На этой установке регистрация доступна только через Telegram.',403);
            Problem::check($mode!=='telegram' || $row['enabled'],'Сначала настрой вход через Telegram.');
            $keys = $p['passkeys']??$row['passkeys'];
            Problem::check(in_array($keys,['off','login','signup'],true),'Выбери режим ключей доступа.');
            Problem::check($keys===Passkeys::mode($keys),'Регистрация с ключом здесь недоступна.',403);
            $version = $this->db->transactional(function () use ($mode,$keys,$version) {
                $this->db->fetchOne("SELECT pg_advisory_xact_lock(0,hashtext('drengi.registration'))");
                $next = $this->db->fetchOne('UPDATE installation_telegram SET registration=?,passkeys=?,version=gen_random_uuid()
                    WHERE version=? RETURNING version',[$mode,$keys,$version]);
                Problem::check(is_string($next),self::CHANGED,409);
                if ($keys==='off') {
                    Problem::check(!$this->db->fetchOne('SELECT 1 FROM app_users WHERE passkey_handle IS NOT NULL
                        AND login IS NULL AND (telegram_sub IS NULL OR (SELECT login_box IS NULL FROM login_options))'),
                        'Есть аккаунты, которые могут войти только с ключом. Попроси их добавить запасной вход.',409);
                }
                return $next;
            });
            $row['passkeys'] = $keys;
            $row['registration'] = $mode;
        }
        if ($action==='telegramCheck') {
            return ['bot'=>$this->verify($p['token']??$config['token']??null)];
        }
        if ($action==='telegramRemove') {
            $config = null;
            $version = $this->write($version,null);
        } elseif ($action==='telegramSave') {
            $login = $p['login']??null;
            $chat = $p['chat']??null;
            Problem::check(is_bool($login) && is_bool($chat) && ($login || $chat),'Выбери хотя бы одно назначение бота.');
            $token = $p['token']??$config['token']??null;
            $bot = $this->verify($token);
            Problem::check($bot['id']===($p['botId']??null),'Бот изменился. Проверь токен заново.',409);
            $secret = null;
            if ($login) {
                $sameBot = $bot['id']===($config['bot']['id']??null);
                $secret = $p['clientSecret']??($sameBot ? $config['clientSecret'] : null);
                Problem::check(is_string($secret) && preg_match('/^[!-~]{1,512}$/D',$secret)===1 && $secret!==$token,
                    'Вставь Client Secret из раздела Login Widget этого бота.');
            }
            $config = compact('token','bot','chat')+['clientSecret'=>$secret];
            $version = $this->write($version,$config);
        }
        if ($action==='telegramRemove' || $action==='telegramSave') {
            $row['enabled'] = isset($config['clientSecret']);
            $row['chatting'] = $row['enabled'] && $config['chat'];
            if (!$row['enabled'] && $row['registration']==='telegram') $row['registration']='invite';
        }
        return ['registration'=>$row['registration'],'enabled'=>$row['enabled'],'chatting'=>$row['chatting'],
            'passkeys'=>$row['passkeys'],
            'telegramOnly'=>$this->db->fetchOne("SELECT count(*) FROM app_users WHERE telegram_sub IS NOT NULL AND login IS NULL
                AND (passkey_handle IS NULL OR ?='off')",[$row['passkeys']]),
            'version'=>$version,'bot'=>$config['bot']??null,'login'=>isset($config['clientSecret']),'chat'=>$config['chat']??false];
    }
}

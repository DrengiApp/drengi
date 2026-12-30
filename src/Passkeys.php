<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Webauthn\AttestationStatement\AttestationStatementSupportManager;
use Webauthn\CeremonyStep\CeremonyStepManagerFactory;
use Webauthn\Denormalizer\WebauthnSerializerFactory;
use Webauthn\{AuthenticatorAssertionResponseValidator,AuthenticatorAttestationResponseValidator,CredentialRecord,
    PublicKeyCredential,PublicKeyCredentialCreationOptions,PublicKeyCredentialRequestOptions};

final readonly class Passkeys
{
    private const EXPIRED = 'Запрос ключа устарел. Повтори действие в том же браузере.';
    private const INVALID = 'Не удалось проверить ключ доступа. Выбери ключ этого аккаунта или другой способ входа.';
    private const UNAVAILABLE = 'Ключи доступа отключены на этой установке.';
    private const CHANGED = 'Аккаунт или сеанс изменился. Обнови страницу.';

    public function __construct(private Connection $db, private Accounts $accounts, private Budgets $budgets, private string $origin) {}

    public static function mode(string $mode): string
    {
        return $mode==='signup' && ResourcePolicy::installed()?->requiresTelegram() ? 'login' : $mode;
    }

    // The operator's policy applies even to valid tickets and to requests started before a settings change.
    private function policy(string $intent, ?string $invitation): string
    {
        $row = $this->db->fetchAssociative('SELECT version,registration,passkeys FROM login_options');
        $mode = self::mode($row['passkeys']);
        Problem::check($mode!=='off',self::UNAVAILABLE,403);
        if ($intent==='signup') {
            Problem::check($mode==='signup','Регистрация с ключом доступа здесь недоступна.',403);
            Problem::check($invitation!==null || $row['registration']==='open','Нужно приглашение.',403);
        }
        return $row['version'];
    }

    private function account(string $intent, array $p): ?array
    {
        if ($intent==='login' || $intent==='signup') {
            Problem::check(!$this->accounts->current($p,true),self::CHANGED,409);
            return null;
        }
        Problem::check(isset($p['identity']),self::CHANGED,409);
        $user = $this->accounts->current($p);
        Problem::check(!$user['passwordReset'],Accounts::RESET_MESSAGE,403);
        if ($intent==='add') $this->accounts->requireRecent($p,allowPassword:true);
        else Problem::check($user['passkey'],self::INVALID,403);
        return $this->accounts->lockedAccount($p);
    }

    private static function encode(string $value): string
    {
        return sodium_bin2base64($value,SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
    }

    public function begin(array $p, #[\SensitiveParameter] string $binding): array
    {
        $intent = $p['intent']??null;
        Problem::check(in_array($intent,['login','signup','add','reauth'],true));
        $this->accounts->limit(null);
        return $this->db->transactional(function () use ($intent,$p,$binding) {
            $invitation = null;
            if (isset($p['token'])) {
                Problem::check($intent==='signup');
                if (InstallationInvites::matches($p['token'])) {
                    $invitation = InstallationInvites::digest($p['token']);
                } else {
                    Problem::check(is_string($p['token']) && preg_match('/^[a-f0-9]{64}$/D',$p['token'])===1);
                    $invitation = hash('sha256',$p['token']);
                }
            }
            $version = $this->policy($intent,$invitation);
            $user = $this->account($intent,$p);
            if (InstallationInvites::matches($invitation)) {
                (new InstallationInvites($this->db))->preview($invitation);
            } elseif ($invitation!==null) {
                Problem::check($this->budgets->preview([],$invitation)['canRegister'],
                    'По этой ссылке можно войти только с существующим аккаунтом.',403);
            }

            $host = parse_url($this->origin,PHP_URL_HOST);
            $options = ['challenge'=>self::encode(random_bytes(32)),'timeout'=>240000];
            $handle = $user['passkey_handle']??null;
            $keys = $handle ? $this->db->fetchAllAssociative("SELECT credential AS id,'public-key' AS type
                FROM passkeys WHERE handle=?",[$handle]) : [];
            $name = null;
            if ($intent==='add' || $intent==='signup') {
                $name = Budgets::name($p['name']??'Первый ключ');
                $handle ??= $this->db->fetchOne('SELECT gen_random_uuid()');
                $label = $user['login']??'Дреньги · '.substr($handle,0,8);
                $options += ['rp'=>['id'=>$host,'name'=>'Дреньги'],
                    'user'=>['id'=>self::encode($handle),'name'=>$label,'displayName'=>$label],
                    'pubKeyCredParams'=>[['type'=>'public-key','alg'=>-7],['type'=>'public-key','alg'=>-257]],
                    'authenticatorSelection'=>['residentKey'=>'required','requireResidentKey'=>true,'userVerification'=>'required'],
                    'attestation'=>'none','excludeCredentials'=>$keys];
            } else {
                $options += ['rpId'=>$host,'userVerification'=>'required','allowCredentials'=>$keys];
            }
            $this->db->executeStatement('DELETE FROM passkey_attempts WHERE expires<=now()');
            $this->db->executeStatement("INSERT INTO passkey_attempts(digest,version,intent,session_digest,invitation,options,name)
                VALUES(?,?,?,CASE WHEN ? IN ('add','reauth') THEN current_setting('drengi.session') END,?,?,?)",
                [hash('sha256',$options['challenge'].$binding),$version,$intent,$intent,$invitation,json_encode($options,JSON_THROW_ON_ERROR),$name]);
            return $options;
        });
    }

    public function finish(#[\SensitiveParameter] array $p, #[\SensitiveParameter] string $binding): array
    {
        $challenge = $p['challenge']??null;
        Problem::check(is_string($challenge) && strlen($challenge)===43 && strlen($binding)===64,self::EXPIRED,410);
        // Consume before verification. A bad response or rolled-back enrollment must not make a challenge reusable.
        $attempt = $this->db->fetchAssociative("DELETE FROM passkey_attempts WHERE digest=? AND expires>clock_timestamp()
            AND (session_digest IS NULL OR session_digest=current_setting('drengi.session')) RETURNING *",
            [hash('sha256',$challenge.$binding)]);
        Problem::check($attempt && $attempt['intent']===($p['intent']??null),self::EXPIRED,410);
        return $this->db->transactional(function () use ($p,$attempt) {
            $intent = $attempt['intent'];
            $invitation = $attempt['invitation'];
            $this->db->fetchOne("SELECT pg_advisory_xact_lock_shared(0,hashtext('drengi.registration'))");
            Problem::check($attempt['version']===$this->policy($intent,$invitation),self::EXPIRED,410);
            $user = $this->account($intent,$p);
            $id = $p['credential']['id']??null;
            Problem::check(is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,1364}$/D',$id)===1,self::INVALID,403);
            if ($intent==='login' || $intent==='reauth') {
                $key = $this->db->fetchAssociative('SELECT u.id,u.password_hash,k.handle,k.record
                    FROM passkeys k JOIN app_users u ON u.passkey_handle=k.handle
                    WHERE k.credential=? AND NOT u.service FOR UPDATE OF u,k',[$id]);
                Problem::check($key && (!$user || $key['id']===$user['id']),self::INVALID,403);
                $record = $this->verify($attempt,$p['credential'],$key);
                Problem::check($key['password_hash']!==Accounts::DISABLED_PASSWORD,Accounts::RESET_MESSAGE,403);
                $this->db->executeStatement('UPDATE passkeys SET record=?,used=clock_timestamp() WHERE credential=?',[$record,$id]);
                // Normal sign-in never grants the ten-minute permission.
                $this->accounts->start($key['id'],$intent==='reauth' ? 'passkey' : null);
                return $this->accounts->overview();
            }
            $record = $this->verify($attempt,$p['credential'],null);
            $handle = sodium_base642bin(json_decode($attempt['options'],true)['user']['id'],SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);
            $save = function () use ($user,$handle,$invitation,$attempt,$id,$record) {
                if ($user) {
                    Problem::check(($user['passkey_handle']??$handle)===$handle,self::CHANGED,409);
                    if (!$user['passkey_handle']) $this->db->executeStatement('UPDATE app_users SET passkey_handle=? WHERE id=?',[$handle,$user['id']]);
                } else {
                    $person = InstallationInvites::matches($invitation)
                        ? $this->db->fetchOne('SELECT register_invited_user(?,NULL,NULL,NULL,?)',[$invitation,$handle])
                        : $this->db->fetchOne('INSERT INTO app_users(passkey_handle) VALUES(?) RETURNING id',[$handle]);
                    Problem::check((bool)$person,InstallationInvites::GONE,410);
                    $this->accounts->start($person);
                }
                try {
                    return $this->db->fetchOne('INSERT INTO passkeys(credential,handle,name,record) VALUES(?,?,?,?) RETURNING id',
                        [$id,$handle,$attempt['name'],$record]);
                } catch (UniqueConstraintViolationException) {
                    throw new Problem('Этот ключ уже зарегистрирован. Попробуй другое хранилище.',409);
                }
            };
            if ($invitation!==null && !InstallationInvites::matches($invitation)) {
                $out = $this->budgets->join(['profile'=>$p['profile']??null],$this->accounts,$save,$invitation);
            } else {
                $addedKeyId = $save();
                $out = $intent==='signup' && $invitation===null && isset($p['firstBook']) ? $this->budgets->firstBook($p['firstBook']) : [];
                if ($intent==='add') $out['addedKeyId'] = $addedKeyId;
            }
            return $out+$this->accounts->overview();
        });
    }

    private function verify(array $attempt, #[\SensitiveParameter] array $input, ?array $key): string
    {
        $serializer = (new WebauthnSerializerFactory(new AttestationStatementSupportManager()))->create();
        $factory = new CeremonyStepManagerFactory();
        $factory->setAllowedOrigins([$this->origin]);
        $host = parse_url($this->origin,PHP_URL_HOST);
        try {
            $credential = $serializer->denormalize($input,PublicKeyCredential::class);
            $client = $credential->response->clientDataJSON;
            Problem::check($client->origin===$this->origin && !$client->crossOrigin);
            if ($key===null) {
                $options = $serializer->deserialize($attempt['options'],PublicKeyCredentialCreationOptions::class,'json');
                $record = (new AuthenticatorAttestationResponseValidator($factory->creationCeremony()))
                    ->check($credential->response,$options,$host);
            } else {
                $options = $serializer->deserialize($attempt['options'],PublicKeyCredentialRequestOptions::class,'json');
                $record = $serializer->deserialize($key['record'],CredentialRecord::class,'json');
                Problem::check($record->userHandle===$key['handle'] && $record->rpId===$host);
                $record = (new AuthenticatorAssertionResponseValidator($factory->requestCeremony()))
                    ->check($record,$credential->response,$options,$host,$attempt['intent']==='reauth'?$key['handle']:null);
            }
            Problem::check(self::encode($record->publicKeyCredentialId)===$input['id']);
            return $serializer->serialize($record,'json');
        } catch (\Throwable) {
            // Never expose the credential, signature or detailed parser errors to the client.
            throw new Problem(self::INVALID,403);
        }
    }

    public function manage(string $action, array $p): array
    {
        Problem::check(isset($p['identity']),self::CHANGED,409);
        return $this->db->transactional(function () use ($action,$p) {
            $this->accounts->current($p);
            $user = $this->accounts->lockedAccount($p);
            $handle = $user['passkey_handle'];
            if ($action==='passkeyRevoke') {
                $this->accounts->requireRecent($p,allowPassword:true);
                Problem::check(is_string($p['id']??null) && $this->db->executeStatement(
                    'DELETE FROM passkeys WHERE handle=? AND id::text=?',[$handle,$p['id']])===1,'Ключ уже отозван. Обнови список.',409);
                if (!$this->db->fetchOne('SELECT 1 FROM passkeys WHERE handle=?',[$handle])) {
                    Problem::check($user['login']!==null || ($user['telegram'] && $this->db->fetchOne('SELECT login_box IS NOT NULL FROM login_options')),
                        'Это последний способ входа. Сначала добавь другой ключ или пароль.',409);
                    $this->db->executeStatement('UPDATE app_users SET passkey_handle=NULL WHERE id=?',[$user['id']]);
                }
                $this->db->executeStatement("DELETE FROM sessions WHERE user_id=? AND digest<>current_setting('drengi.session')",[$user['id']]);
                $this->accounts->start($user['id']);
            }
            $keys = $this->db->fetchAllAssociative('SELECT id,name,extract(epoch FROM created)::bigint AS created,
                extract(epoch FROM used)::bigint AS used FROM passkeys WHERE handle=? ORDER BY created,id',[$handle]);
            return ['keys'=>$keys]+$this->accounts->overview();
        });
    }
}

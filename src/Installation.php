<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class Installation
{
    public function __construct(private Connection $db) {}

    /** Record the local write, never the date of a purchase or the history carried by a file. */
    public static function recordActivity(Connection $db, bool $operations=true, bool $import=false): void
    {
        if ($operations) {
            $db->executeStatement(<<<'SQL'
                UPDATE public.books SET first_operation_at=coalesce(first_operation_at,statement_timestamp()),
                    last_operation_at=statement_timestamp() WHERE book=current_setting('drengi.book')
                SQL);
        }
        if ($import) $db->executeStatement("INSERT INTO public.installation_events(kind) VALUES ('import')");
    }

    public function manage(string $action, #[\SensitiveParameter] array $p, Accounts $accounts): array
    {
        Problem::check(isset($p['identity']),'Обнови страницу перед управлением установкой.',409);
        Problem::check((bool)$this->db->fetchOne('SELECT 1 FROM installation_owner'),'Доступно только владельцу установки.',403);
        if ($action==='installationUsers' || $action==='installationUnlinkTelegram') {
            // Keep the owner's session locked and roll back the change if verification expires while waiting.
            return $this->db->transactional(function () use ($accounts,$action,$p) {
                $accounts->requireRecent($p);
                $users = new InstallationUsers($this->db);
                return $this->checked($action,$action==='installationUsers' ? $users->page($p) : $users->unlinkTelegram($p));
            });
        }
        // Release the account lock before counting entries or contacting Telegram. RLS enforces access again.
        $this->db->transactional(fn()=>$accounts->requireRecent($p));
        if ($action==='resourceAdmin') {
            $out = $this->db->transactional(fn()=>ResourcePolicy::required()->manage($this->db,$p));
        } elseif ($action==='installationStats') {
            $out = $this->db->fetchAssociative("SELECT *, (SELECT registration FROM login_options) AS registration,
                pg_total_relation_size('public.receipts')
                +pg_total_relation_size('public.receipt_rules')+pg_total_relation_size('public.receipt_files') AS receipts
                FROM installation_stats CROSS JOIN installation_activity");
            if ($out) {
                $out['invites'] += $this->db->fetchOne('SELECT count(*) FROM installation_invites WHERE expires>now()');
                $out['exports'] = BookExports::diskUsage();
            }
        } elseif (in_array($action,['installationInvites','createInstallationInvite','revokeInstallationInvite'],true)) {
            $out = $this->db->transactional(fn()=>(new InstallationInvites($this->db))->manage($action,$p));
        } elseif ($action==='installationRights' || $action==='saveInstallationRights') {
            $out = $this->db->transactional(fn()=>(new InstallationRights($this->db))->manage($p,$action==='saveInstallationRights'));
        } elseif ($action==='installationAi' || $action==='saveInstallationAi') {
            $out = $this->db->transactional(fn()=>(new AiSettings($this->db,self::secretKey('ai')))
                ->manage(true,$action==='saveInstallationAi',$p));
        } else {
            $out = (new TelegramSettings($this->db,self::secretKey('telegram')))->handle($action,$p);
        }
        return $this->checked($action,$out);
    }

    private function checked(string $action, array|false $out): array
    {
        $remaining = $this->db->fetchOne('SELECT floor(extract(epoch FROM deadline-clock_timestamp())*1000)::bigint
            FROM installation_owner WHERE confirmed');
        // Turning off the current verification method closes the panel immediately, after a successful save.
        if ($action==='registrationSave' && $out['passkeys']==='off' && !$remaining) return ['remainingMs'=>0]+$out;
        if (!$out || $remaining<=0) throw new Problem('Подтверди вход ещё раз.',403,['step'=>'reauth','appOnly'=>true]);
        return ['remainingMs'=>$remaining]+$out;
    }

    public static function secretKey(string $purpose): string
    {
        $key = @file_get_contents('/run/secrets/login');
        Problem::check(is_string($key) && strlen($key)===64,'Проверь ключ установки Дреньги.',503);
        return hash_hkdf('sha256',$key,SODIUM_CRYPTO_SECRETBOX_KEYBYTES,'drengi:'.$purpose);
    }

    /** Console only. Bind this empty ledger to the installation's private key and public address. */
    public function console(string $action): string
    {
        $origin = getenv('DRENGI_ORIGIN');
        $key = @file_get_contents('/run/secrets/login');
        Problem::check($origin && str_starts_with($origin,'https://') && is_string($key) && strlen($key)===64,
            'Проверь адрес и ключ установки.');
        $instance = hash_hmac('sha256','server-id',$key);
        return $this->db->transactional(function (Connection $db) use ($action,$origin,$instance) {
            if ($action==='init') {
                $db->executeStatement('LOCK TABLE server_setup IN EXCLUSIVE MODE');
                if (!$db->fetchOne('SELECT 1 FROM server_setup')) {
                    Problem::check(!$db->fetchOne('SELECT 1 FROM books') && !$db->fetchOne('SELECT 1 FROM sessions')
                        && !$db->fetchOne('SELECT 1 FROM app_users WHERE NOT launcher OR login IS NOT NULL'),
                        'В базе уже есть данные. Установка остановлена.');
                    $db->executeStatement('DELETE FROM app_users WHERE launcher AND login IS NULL');
                    $db->executeStatement('INSERT INTO server_setup(instance,origin) VALUES (?,?)',[$instance,$origin]);
                }
            }
            $row = $db->fetchAssociative('SELECT owner_id FROM server_setup WHERE instance=? AND origin=? FOR UPDATE',
                [$instance,$origin]);
            Problem::check((bool)$row,'Адрес или ключ не соответствует базе. Проверь каталог установки и том.');
            if ($action==='check') {
                return $row['owner_id'] ? 'Владелец настроен.' : 'Ожидается первый вход. Для замены кода выполни bin/drengi server code';
            }
            Problem::check($action==='init' || $action==='code');
            Problem::check(!$row['owner_id'],'Установка уже завершена. Войди по логину и паролю.');
            $code = bin2hex(random_bytes(8));
            $db->executeStatement("UPDATE server_setup SET digest=?,expires=now()+interval '15 minutes',attempts=5",
                [hash('sha256',$code)]);
            return 'Код установки на 15 минут · '.strtoupper(implode('-',str_split($code,4)));
        });
    }

    public function pending(): bool
    {
        return (bool)$this->db->fetchOne('SELECT 1 FROM server_setup WHERE owner_id IS NULL AND origin=?',
            [getenv('DRENGI_ORIGIN')]);
    }

    public function finish(array $p, Accounts $accounts, Budgets $budgets): array
    {
        Problem::check($this->pending(),'Установка завершена. Обнови страницу и войди в аккаунт.',410);
        $code = is_string($p['code']??null) ? strtolower(str_replace([' ','-'],'',$p['code'])) : '';
        $digest = hash('sha256',$code);
        $error = 'Проверь код установки. Новый код можно получить в консоли сервера.';
        // Count failed guesses outside the transaction. Field validation must leave a valid code usable.
        $failed = $this->db->executeStatement('UPDATE server_setup SET attempts=attempts-1
            WHERE owner_id IS NULL AND digest<>? AND expires>now() AND attempts>0',[$digest]);
        Problem::check(!$failed,$error,403);
        return $this->db->transactional(static function (Connection $db) use ($digest,$error,$accounts,$budgets,$p) {
            Problem::check((bool)$db->fetchOne('SELECT 1 FROM server_setup WHERE owner_id IS NULL
                AND digest=? AND expires>clock_timestamp() AND attempts>0 FOR UPDATE',[$digest]),$error,403);
            try {
                $accounts->credentials($p,null);
            } catch (Problem $e) {
                throw new Problem($e->getMessage(),$e->getCode(),['step'=>'account']);
            }
            $owner = $accounts->current([]);
            $db->executeStatement('UPDATE server_setup SET owner_id=?,digest=NULL,expires=NULL,attempts=0',
                [$owner['id']]);
            return $budgets->create($p,true);
        });
    }
}

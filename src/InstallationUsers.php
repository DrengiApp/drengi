<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Personal accounts, within the installation owner's verified transaction. */
final readonly class InstallationUsers
{
    private const CHANGED = 'Аккаунт изменился. Обнови список и проверь способы входа.';

    public function __construct(private Connection $db) {}

    public function page(array $p): array
    {
        $search = $p['search']??'';
        $telegram = $p['telegram']??false;
        $offset = $p['offset']??0;
        Problem::check(is_string($search) && mb_strlen($search)<=128 && !str_contains($search,"\0") && is_bool($telegram)
            && is_int($offset) && $offset>=0,'Проверь параметры поиска.');
        $where = $telegram ? 'u.telegram_sub IS NOT NULL' : 'true';
        $params = [];
        if (trim($search)!=='') {
            $where .= " AND strpos(replace(lower(concat_ws(' ',u.login,u.id,u.telegram_profile->>'name',
                '@'||(u.telegram_profile->>'username'),u.telegram_profile->>'id')),'ё','е'),replace(lower(?),'ё','е'))>0";
            $params[] = trim($search);
        }
        $rows = $this->rows($where,$params,$offset);
        $total = $rows[0]['total']??0;
        $users = array_map(fn($row)=>self::describe($row,$p['identity']),$rows);
        return ['users'=>$users,'total'=>$total];
    }

    private function rows(string $where, array $params, int $offset=0): array
    {
        return $this->db->fetchAllAssociative("SELECT u.id,u.login,u.telegram_sub IS NOT NULL AS telegram,
            u.telegram_profile,u.auth_version,u.otp_secret IS NOT NULL AS otp,
            u.password_hash IS NOT DISTINCT FROM ? AS reset,u.passkey_handle,
            (SELECT passkeys<>'off' FROM login_options) AS enabled,
            EXISTS(SELECT FROM passkeys WHERE handle=u.passkey_handle) AS has_key,
            floor(extract(epoch FROM u.created_at))::bigint AS created,
            (SELECT count(*) FROM sessions WHERE user_id=u.id AND expires>clock_timestamp()) AS sessions,
            count(*) OVER () AS total
            FROM app_users u WHERE NOT u.service AND $where
            ORDER BY u.created_at DESC NULLS LAST,u.id LIMIT 60 OFFSET ?",
            [Accounts::DISABLED_PASSWORD,...$params,$offset]);
    }

    private static function describe(array $row, string $owner): array
    {
        $key = $row['has_key'] && $row['enabled'] && getenv('DRENGI_ORIGIN');
        $backup = !$row['reset'] && ($row['login']!==null || $key);
        $user = ['id'=>$row['id'],'login'=>$row['login'],'created'=>$row['created'],'sessions'=>$row['sessions'],
            'telegram'=>$row['telegram'],'otp'=>$row['otp'],'passwordReset'=>$row['reset'],'passkey'=>$key,
            'canUnlink'=>$row['id']!==$owner && $row['telegram'] && $backup];
        if ($row['telegram_profile']) $user['telegramProfile'] = json_decode($row['telegram_profile'],true);
        if ($user['canUnlink']) {
            // A new binding, password, factor or displayed profile invalidates an open confirmation.
            $user['version'] = hash('sha256',$row['auth_version'].$row['passkey_handle'].$row['telegram_profile'].(int)$key);
        }
        return $user;
    }

    public function unlinkTelegram(array $p): array
    {
        $id = $p['id']??null;
        Problem::check(is_string($id) && !str_contains($id,"\0") && $id!==$p['identity'],'Выбери другой личный аккаунт.');
        // Coordinate with disabling passkeys and serialize with sign-in, key revocation and password changes.
        $this->db->fetchOne("SELECT pg_advisory_xact_lock_shared(0,hashtext('drengi.registration'))");
        Problem::check((bool)$this->db->fetchOne('SELECT id FROM app_users WHERE id::text=? AND NOT service FOR UPDATE',[$id]),
            self::CHANGED,409);
        $user = self::describe($this->rows('u.id=?',[$id])[0],$p['identity']);
        Problem::check($user['telegram'],self::CHANGED,409);
        Problem::check($user['canUnlink'],'Для отвязки нужен действующий пароль или ключ доступа.',409);
        Problem::check(($p['version']??null)===$user['version'],self::CHANGED,409);
        // The telegram_unlink trigger also retires the bot's access in every budget.
        $this->db->executeStatement('UPDATE app_users SET telegram_sub=NULL,telegram_profile=NULL WHERE id=?',[$id]);
        $this->db->executeStatement('DELETE FROM sessions WHERE user_id=?',[$id]);
        return ['ok'=>true];
    }
}

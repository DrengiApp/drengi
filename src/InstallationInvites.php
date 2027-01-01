<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class InstallationInvites
{
    public const GONE = 'Приглашение недействительно, истекло или уже использовано. Попроси новую ссылку у владельца установки.';
    private const FIELDS = 'name,create_book AS "canCreateBook",invite_user AS "canInviteUser"';

    public function __construct(private Connection $db) {}

    // Both the link and its stored digest are distinct from budget invitations.
    public static function matches(mixed $value): bool
    {
        return is_string($value) && str_starts_with($value,'i_');
    }

    public static function digest(mixed $token): string
    {
        Problem::check(is_string($token) && preg_match('/^i_[a-f0-9]{64}$/D',$token),self::GONE,410);
        return 'i_'.hash('sha256',$token);
    }

    public function preview(string $digest): array
    {
        $this->db->fetchOne("SELECT set_config('drengi.invite',?,false)",[$digest]);
        $info = $this->db->fetchAssociative('SELECT '.self::FIELDS.' FROM installation_invites
            WHERE digest=? AND expires>clock_timestamp()',[$digest]);
        Problem::check((bool)$info,self::GONE,410);
        return $info;
    }

    public function manage(string $action, array $p): array
    {
        $out = [];
        if (ResourcePolicy::installed()?->usesDefaultInviteRights()) {
            if ($action==='createInstallationInvite') InstallationRights::lock($this->db);
            $rights = $this->db->fetchAssociative(<<<'SQL'
                SELECT create_mode='all' AS "canCreateBook",invite_mode='all' AS "canInviteUser"
                FROM installation_rights
                SQL);
            Problem::check((bool)$rights,'Подтверди доступ к управлению установкой.',403);
            $out['defaultRights'] = $rights;
        }
        if ($action==='createInstallationInvite') {
            $hours = Budgets::invitationHours($p);
            $name = $p['name']??'';
            $name = is_string($name) && trim($name)==='' ? null : Budgets::name($name);
            foreach ($out['defaultRights']??[] as $key=>$allowed) {
                Problem::check(!array_key_exists($key,$p) || $p[$key]===$allowed,
                    'Права изменились. Нажми «Обновить» и проверь права перед созданием ссылки.',409);
                $p[$key] = $allowed;
            }
            Problem::check(is_bool($p['canCreateBook']??null) && is_bool($p['canInviteUser']??null),'Укажи оба права.');
            $token = 'i_'.bin2hex(random_bytes(32));
            $this->db->executeStatement('DELETE FROM installation_invites WHERE expires<=now()');
            $expires = $this->db->fetchOne("INSERT INTO installation_invites(digest,name,create_book,invite_user,expires)
                VALUES(?,?,?,?,now()+CAST(? AS integer)*interval '1 hour') RETURNING extract(epoch FROM expires)::bigint",
                [self::digest($token),$name,(int)$p['canCreateBook'],(int)$p['canInviteUser'],$hours]);
            $out += compact('token','expires');
        } elseif ($action==='revokeInstallationInvite') {
            Problem::check(is_string($p['id']??null) && $this->db->executeStatement(
                'DELETE FROM installation_invites WHERE id::text=?',[$p['id']])===1,self::GONE,410);
        }
        $out['invitations'] = $this->db->fetchAllAssociative('SELECT id,'.self::FIELDS.',
            extract(epoch FROM expires)::bigint AS expires FROM installation_invites
            WHERE expires>clock_timestamp() ORDER BY expires,id');
        return $out;
    }
}

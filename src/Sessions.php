<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class Sessions
{
    public function __construct(private Connection $db, private string $digest) {}

    public function manage(string $action, array $p): array
    {
        return $this->db->transactional(function () use ($action,$p) {
            $id = $p['identity'];
            if ($action==='revokeSession') {
                $target = $p['target']??null;
                Problem::check(is_string($target) && $target!=='' && !str_contains($target,"\0"),'Выбери сеанс.');
                // Serialize revocations with each other and with sign-in and account changes.
                $this->db->fetchOne('SELECT id FROM app_users WHERE id=? FOR UPDATE',[$id]);
                Problem::check((bool)$this->db->fetchOne('SELECT 1 FROM sessions
                    WHERE digest=? AND user_id=? AND expires>clock_timestamp() FOR UPDATE',[$this->digest,$id]),
                    'Войди в свой аккаунт.',401);
                $count = $this->db->executeStatement("DELETE FROM sessions WHERE user_id=? AND digest<>?
                    AND expires>clock_timestamp() AND (?='others' OR public_id::text=?)",[$id,$this->digest,$target,$target]);
                Problem::check($count>0 || $target==='others','Сеанс недоступен. Обнови список.',409);
            }
            $sessions = $this->db->fetchAllAssociative('SELECT public_id AS id,digest=? AS "current",
                floor(extract(epoch FROM created_at))::bigint AS created,floor(extract(epoch FROM expires))::bigint AS expires
                FROM sessions WHERE user_id=? AND expires>clock_timestamp()
                ORDER BY "current" DESC,created_at DESC,public_id',[$this->digest,$id]);
            Problem::check($sessions[0]['current']??false,'Войди в свой аккаунт.',401);
            return compact('sessions');
        });
    }
}

<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class ApiKeys
{
    public function __construct(private Connection $db) {}

    public function listing(bool $admin): array
    {
        $keys = $this->db->fetchAllAssociative('SELECT id,member,name,scope,extract(epoch FROM created_at)::bigint AS created
            FROM api_keys ORDER BY created_at DESC,id');
        $services = $admin ? $this->db->fetchAllAssociative('SELECT id,name FROM book_people
            WHERE active AND service ORDER BY lower(name),id') : [];
        return compact('keys','services');
    }

    public function issue(array $p, array $viewer): array
    {
        $name = Budgets::name($p['name']??null);
        $scope = $p['scope']??'identity';
        Problem::check(in_array($scope,['identity','balances','ledger'],true),'Выбери права ключа.');
        $owner = $p['owner']??null;
        if (array_key_exists('serviceName',$p)) {
            Problem::check($viewer['admin'],'Создавать сервисные аккаунты может только администратор бюджета.',403);
            Problem::check(!array_key_exists('owner',$p),'Выбери один аккаунт.');
            $profile = Budgets::name($p['serviceName']);
            Problem::check(!$this->db->fetchOne('SELECT 1 FROM book_people WHERE active AND service AND lower(name)=lower(?)',[$profile]),
                'Сервисный аккаунт с таким именем уже есть. Выбери его в списке.',409);
            $owner = 'u'.bin2hex(random_bytes(12));
            $this->db->fetchOne('SELECT create_service_account(?,?)',[$profile,$owner]);
        } elseif ($owner!==$viewer['member']) {
            Problem::check(is_string($owner) && $viewer['admin'] && $this->db->fetchOne(
                'SELECT 1 FROM book_people WHERE id=? AND active AND service',[$owner]),
                'Нельзя выпустить ключ для этого аккаунта.',403);
        }
        $token = 'drg_'.bin2hex(random_bytes(32));
        $id = $this->db->fetchOne("INSERT INTO api_keys(book,member,name,digest,scope)
            VALUES(current_setting('drengi.book'),?,?,?,?) ON CONFLICT (book,member,lower(name)) DO NOTHING RETURNING id",
            [$owner,$name,hash('sha256',$token),$scope]);
        Problem::check((bool)$id,'У этого аккаунта уже есть ключ с таким названием. Выбери другое.',409);
        return compact('id','owner','token');
    }

    public function revoke(array $p): array
    {
        Problem::check($this->db->executeStatement('DELETE FROM api_keys WHERE id::text=?',[$p['id']??''])===1,
            'Ключ уже отозван или недоступен. Обнови список.',409);
        return ['ok'=>true];
    }

    /** Inside Database::inBook, with an empty book only for discovery. Never use a browser session. */
    public function authenticate(string $authorization): array
    {
        $error = 'Укажи действующий API-ключ для этого бюджета.';
        Problem::check(preg_match('/^(?i:Bearer) +(drg_[a-f0-9]{64})$/D',$authorization,$match)===1,$error,401);
        $this->db->fetchOne("SELECT set_config('drengi.api_key',?,true)",[hash('sha256',$match[1])]);
        $identity = $this->db->fetchAssociative('SELECT * FROM api_identity');
        Problem::check((bool)$identity,$error,401);
        $this->db->fetchOne("SELECT set_config('drengi.book',?,true), set_config('drengi.member',?,true)",
            [$identity['book'],$identity['member']]);
        return $identity;
    }
}

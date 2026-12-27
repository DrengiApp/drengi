<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class ApiKeys
{
    private ?string $usedDigest = null;

    public function __construct(private readonly Connection $db) {}

    public function listing(string $owner, array $viewer): array
    {
        Problem::check($owner===$viewer['member'] || $viewer['admin'],'Нет доступа к ключам этого участника.',403);
        $keys = $this->db->fetchAllAssociative('SELECT id,member,name,scope,settlements,array_to_json(writes) AS writes,
            array_to_json(catalog_writes) AS "catalogWrites",floor(extract(epoch FROM created_at))::bigint AS created,
            floor(extract(epoch FROM last_used_at))::bigint AS "lastUsed",
            CASE WHEN created_at<tracked_since AND (last_used_at IS NULL OR last_used_at<tracked_since)
                THEN floor(extract(epoch FROM tracked_since))::bigint END AS "trackedSince",
            g.redirect_uri AS redirect,CASE WHEN isfinite(g.expires) THEN floor(extract(epoch FROM g.expires))::bigint END AS expires,
            g.duration IN (\'30d\',\'180d\') AND g.access_until IS NOT NULL AND g.expires>clock_timestamp() AS "canExtend"
            FROM api_keys LEFT JOIN oauth_grants g ON g.key_id=id WHERE member=? ORDER BY created_at DESC,id',[$owner]);
        foreach ($keys as &$key) {
            if ($key['redirect']===null) unset($key['redirect'],$key['expires'],$key['canExtend']);
            else $key['redirect'] = parse_url($key['redirect'],PHP_URL_HOST);
            if ($owner!==$viewer['member']) unset($key['canExtend']);
            $key['writes'] = json_decode($key['writes']);
            $key['catalogWrites'] = json_decode($key['catalogWrites']);
        }
        return compact('keys');
    }

    private static function rights(mixed $rights, array $allowed): string
    {
        Problem::check(is_array($rights) && array_is_list($rights)
            && array_all($rights,static fn($right)=>in_array($right,$allowed,true))
            && count($rights)===count(array_unique($rights)),'Проверь права на запись.');
        return json_encode($rights,JSON_THROW_ON_ERROR);
    }

    public function issue(array $p, array $viewer): array
    {
        $name = Budgets::name($p['name']??null);
        $scope = $p['scope']??'identity';
        $allowed = match ($scope) {
            'identity'=>[], 'catalog','balances'=>['create'], 'ledger'=>['create','update','void'],
            default=>throw new Problem('Выбери права ключа.'),
        };
        $settlements = $p['settlements']??false;
        Problem::check(is_bool($settlements) && (!$settlements || $scope==='ledger'),'Для взаиморасчётов нужен доступ к журналу.');
        $writes = self::rights($p['writes']??[],$allowed);
        $catalog = self::rights($p['catalogWrites']??[],$scope==='identity'?[]:['create','update','delete']);
        $owner = $p['owner']??null;
        if ($owner!==$viewer['member']) {
            Problem::check(is_string($owner) && $viewer['admin'] && $this->db->fetchOne(
                'SELECT 1 FROM book_people WHERE id=? AND active AND service',[$owner]),
                'Нельзя выпустить ключ для этого аккаунта.',403);
        }
        $token = 'drg_'.bin2hex(random_bytes(32));
        $id = $this->db->fetchOne("INSERT INTO api_keys(book,member,name,digest,scope,settlements,writes,catalog_writes)
            VALUES(current_setting('drengi.book'),?,?,?,?,?,ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb))),
                ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb))))
            ON CONFLICT (book,member,lower(name)) DO NOTHING RETURNING id",
            [$owner,$name,hash('sha256',$token),$scope,(int)$settlements,$writes,$catalog]);
        Problem::check((bool)$id,'У этого аккаунта уже есть ключ с таким названием. Выбери другое.',409);
        return compact('id','owner','token');
    }

    public function extend(array $p): array
    {
        Problem::check(is_string($p['id']??null) && is_int($p['previous']??null)
            && in_array($p['duration']??null,['180d','until_revoked'],true),'Проверь срок подключения.');
        Problem::check((bool)$this->db->fetchOne('SELECT oauth_extend(?,?,?)',[$p['id'],$p['previous'],$p['duration']]),
            'Подключение недоступно или срок изменился. Обнови список.',409);
        return ['ok'=>true];
    }

    public function revoke(array $p): array
    {
        Problem::check($this->db->executeStatement('DELETE FROM api_keys WHERE id::text=?',[$p['id']??''])===1,
            'Ключ уже отозван или недоступен. Обнови список.',409);
        return ['ok'=>true];
    }

    /** Inside Database::inBook, with an empty book only for discovery. Never use a browser session. */
    public function authenticate(string $authorization, ?string $resource=null): array
    {
        $this->usedDigest = null;
        $error = 'Укажи действующий API-ключ для этого бюджета.';
        Problem::check(preg_match('/^(?i:Bearer) +((?:drg|dga)_[a-f0-9]{64})$/D',$authorization,$match)===1,$error,401);
        $digest = hash('sha256',$match[1]);
        if (str_starts_with($match[1],'dga_')) {
            Problem::check($resource!==null,$error,401);
            $digest = $this->db->fetchOne('SELECT oauth_key(?,?)',[$digest,$resource]);
            Problem::check((bool)$digest,$error,401);
        }
        $this->db->fetchOne("SELECT set_config('drengi.api_key',?,true)",[$digest]);
        $identity = $this->db->fetchAssociative('SELECT * FROM api_identity');
        Problem::check((bool)$identity,$error,401);
        $identity['writes'] = json_decode($identity['writes']);
        $identity['catalogWrites'] = json_decode($identity['catalogWrites']);
        $this->db->fetchOne("SELECT set_config('drengi.book',?,true), set_config('drengi.member',?,true)",
            [$identity['book'],$identity['member']]);
        $identity += $this->db->fetchAssociative('SELECT address AS "bookId",default_timezone FROM current_book_address JOIN books USING(book)');
        $this->usedDigest = $digest;
        return $identity;
    }

    /** After the request transaction, including read-only requests and rolled back actions. */
    public function recordUse(): void
    {
        if ($this->usedDigest===null) return;
        try {
            $this->db->executeStatement('SELECT record_api_key_use(?)',[$this->usedDigest]);
        } catch (\Throwable $e) {
            // A tracking failure must not turn a committed operation into an API error.
            error_log('Drengi API key usage: '.$e::class);
        }
    }
}

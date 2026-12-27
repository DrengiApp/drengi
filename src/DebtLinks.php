<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class DebtLinks
{
    public const PROTOCOL=2;
    private const EXPIRED='Приглашение недействительно или уже использовано.';
    private const CHANGED='Связь изменилась. Открой взаиморасчёты заново.';

    public function __construct(private Connection $db,private string $origin) {}

    public static function publicOrigin(mixed $origin): bool
    {
        return is_string($origin) && strlen($origin)<=261 && preg_match('~^https://([a-z0-9.-]+\.[a-z]{2,63})$~D',$origin,$m)
            && filter_var($m[1],FILTER_VALIDATE_DOMAIN,FILTER_FLAG_HOSTNAME);
    }

    public static function route(Connection $db,#[\SensitiveParameter] string $token,bool $invite): array|false
    {
        return $db->fetchAssociative('SELECT book,id FROM debt_route(?,'.($invite?'true':'false').')',[hash('sha256',$token)]);
    }

    /** Called only with a book from debt_route or a reciprocal partner. Never accept a book from the browser here. */
    private function inside(string $book,bool $write,callable $action): mixed
    {
        $db=$this->db;
        $current=$db->fetchOne("SELECT current_setting('drengi.book')");
        Problem::check($book!==$current,'Выбери счёт другого бюджета.');
        if ($write) {
            Problem::check($db->fetchOne('SELECT pg_try_advisory_xact_lock(hashtextextended(?,0))',[$book]),
                'Встречный счёт занят. Повтори через несколько секунд.',409);
        }
        $db->fetchOne("SELECT set_config('drengi.book',?,true)",[$book]);
        try {
            return $action();
        } finally {
            $db->fetchOne("SELECT set_config('drengi.book',?,true)",[$current]);
        }
    }

    public function row(string $account,?string $id=null): array
    {
        $link=$this->db->fetchAssociative('SELECT * FROM debt_links WHERE account=? AND (expires IS NULL OR expires>now())',[$account]);
        if (!$link && $id===null) throw new Problem('У счёта нет взаиморасчётов.',404);
        Problem::check($link && ($id===null || $link['id']===$id),self::CHANGED,409);
        return $link;
    }

    public function local(array $link,callable $action,bool $write=false): mixed
    {
        $book=$this->db->fetchOne('SELECT book FROM debt_partners WHERE id=?',[$link['id']]);
        Problem::check((bool)$book,self::CHANGED,409);
        return $this->inside($book,$write,function() use ($link,$action) {
            $other=$this->db->fetchAssociative('SELECT * FROM debt_links WHERE id=? AND partner=? AND scope=?',
                [$link['partner'],$link['id'],$link['scope']]);
            Problem::check((bool)$other,self::CHANGED,409);
            return $action($other);
        });
    }

    public function peer(array $link,?string $balanceAt=null,bool $lock=false): ?array
    {
        if ($link['state']==='local') {
            return $this->local($link,fn($other)=>(new DebtLedger($this->db,$other))->read(balanceAt:$balanceAt),$lock);
        }
        return $link['replica']===null?null:json_decode($link['replica'],true,16,JSON_THROW_ON_ERROR);
    }

    private function available(string $account): void
    {
        $this->db->executeStatement('DELETE FROM debt_links WHERE account=? AND expires<=now()',[$account]);
        Problem::check((bool)$this->db->fetchOne("WITH RECURSIVE branch AS (
            SELECT id,parent,hidden FROM objects WHERE id=? AND debt AND kind='account'
            UNION SELECT o.id,o.parent,o.hidden FROM objects o JOIN branch b ON o.id=b.parent)
            SELECT bool_and(NOT hidden) FROM branch",[$account]),'Выбери действующий долговой счёт.');
        Problem::check(!$this->db->fetchOne('SELECT 1 FROM debt_links WHERE account=?',[$account]),
            'У счёта уже есть связь или приглашение.',409);
    }

    private function invite(string $account,string $scope): array
    {
        $this->available($account);
        $token=bin2hex(random_bytes(32));
        $code=$this->origin.'/#debt=link1-'.$scope.'-'.$token;
        $row=$this->db->fetchAssociative("INSERT INTO debt_links(account,issuer,state,scope,ticket,expires)
            VALUES (?,true,'invite',?,?,now()+interval '1 hour') RETURNING id,expires",
            [$account,$scope,hash('sha256',$token)]);
        return ['id'=>$row['id'],'code'=>$code,'expires'=>Clock::utc($row['expires'])];
    }

    private function join(string $account,#[\SensitiveParameter] string $code,string $scope): array
    {
        Problem::check(strlen($code)<400 && preg_match('~^([^#]+)/#debt=link1-(history|notes|balances)-([a-f0-9]{64})$~D',trim($code),$m),
            'Проверь ссылку или код взаиморасчётов.');
        [,$origin,$offered,$token]=$m;
        Problem::check($offered===$scope,'Условия обмена изменились.',409);
        $this->available($account);
        if ($origin!==$this->origin) {
            Problem::check(self::publicOrigin($this->origin) && self::publicOrigin($origin),
                'Для связи разных установок нужны два публичных HTTPS-адреса.');
            return (new DebtProtocol($this->db,$this->origin))->begin($account,$origin,$token,$scope);
        }
        $route=self::route($this->db,$token,true);
        Problem::check((bool)$route,self::EXPIRED,409);
        $id=$this->db->fetchOne("INSERT INTO debt_links(account,issuer,state,scope,partner)
            VALUES (?,false,'local',?,?) RETURNING id",[$account,$scope,$route['id']]);
        $this->inside($route['book'],true,function() use ($route,$token,$scope,$id) {
            Problem::check($this->db->executeStatement("UPDATE debt_links SET state='local',partner=?,ticket=NULL,expires=NULL
                WHERE id=? AND state='invite' AND scope=? AND ticket=? AND expires>clock_timestamp()",
                [$id,$route['id'],$scope,hash('sha256',$token)])===1,self::EXPIRED,409);
        });
        return compact('id');
    }

    /** A local compare-and-set token. No partner-supplied counters or budget identifiers. */
    public static function mapping(array $mine,array $peer): array
    {
        $pairs=$mine['pairs'];
        $proposals=array_values(array_filter($peer['pairs'],static fn($p)=>
            isset($mine['assets'][$p['peer']],$peer['assets'][$p['own']]) &&
            DebtComparison::compatible($mine['assets'][$p['peer']],$peer['assets'][$p['own']])));
        $units=static fn($side)=>array_map(static fn($u)=>[$u['key'],$u['instrument'],$u['scale'],$u['name'],$u['code']],$side['assets']);
        $revision=hash('sha256',json_encode([$pairs,$proposals,$units($mine),$units($peer)],JSON_THROW_ON_ERROR));
        return compact('pairs','proposals','revision');
    }

    private function matchCurrencies(array $link,array $p): void
    {
        $peer=$this->peer($link,lock:true);
        Problem::check((bool)$peer,'Дождись первой синхронизации.',409);
        $mine=(new DebtLedger($this->db,$link))->read(balanceAt:$peer['asOf']??Clock::utc('now'));
        Problem::check(($p['revision']??null)===self::mapping($mine,$peer)['revision'],
            'Сопоставление изменилось. Проверь валюты заново.',409);
        $pairs=$p['pairs']??null;
        Problem::check(is_array($pairs) && array_is_list($pairs),'Проверь пары валют.');
        foreach ($pairs as $pair) {
            $a=$pair['own']??null;
            $b=$pair['peer']??null;
            Problem::check(is_array($pair) && count($pair)===2 && is_string($a) && is_string($b)
                && isset($mine['assets'][$a],$peer['assets'][$b]),'Проверь валюты и повторы в списке.',409);
            Problem::check(DebtComparison::compatible($mine['assets'][$a],$peer['assets'][$b]),
                'Разные валюты ISO нельзя считать одной валютой.');
            unset($mine['assets'][$a],$peer['assets'][$b]);
        }
        $this->db->executeStatement('UPDATE debt_links SET mapping=? WHERE id=?',[json_encode($pairs,JSON_THROW_ON_ERROR),$link['id']]);
    }

    public function change(#[\SensitiveParameter] array $p): array
    {
        $account=$p['account']??'';
        $action=$p['action']??'';
        if ($action==='invite' || $action==='join') {
            $scope=$p['scope']??null;
            Problem::check(in_array($scope,['history','notes','balances'],true),'Подтверди условия обмена.');
            return $action==='invite'?$this->invite($account,$scope):$this->join($account,$p['code']??'',$scope);
        }
        $link=$this->row($account,$p['link']??'');
        $id=$link['id'];
        if ($action==='disconnect') {
            $this->db->executeStatement('DELETE FROM debt_links WHERE id=?',[$id]);
            return ['disconnected'=>true];
        }
        if ($action==='refresh' && $link['origin']) {
            $this->db->executeStatement('UPDATE debt_links SET due=now() WHERE id=? AND lease IS NULL',[$id]);
            return compact('id');
        }
        Problem::check(in_array($link['state'],['local','active'],true),'Подключение ещё не завершено.',409);
        if ($action==='currencies') {
            $this->matchCurrencies($link,$p);
        } elseif ($action==='stamp') {
            Problem::check($link['scope']!=='balances','В режиме «Только остатки» нет подтверждений.',409);
            $decision=array_intersect_key($p,array_flip(['through','quote','request']));
            Problem::check(preg_match(Editor::REQUEST_ID,$p['request']??'') && preg_match('/^[a-f0-9]{64}$/D',$p['quote']??''),
                'Обнови остатки перед подтверждением.');
            Problem::check(Clock::cutoff($p['through']??'')->getTimestamp()<=time(),'Нельзя подтвердить будущий остаток.');
            if ($this->db->fetchOne('SELECT 1 FROM debt_marks WHERE request=? AND account=?',[$p['request'],$account])) return compact('id');
            if ($link['state']==='local') {
                (new DebtLedger($this->db,$link))->stamp($this->peer($link,lock:true),$decision);
            } else {
                Problem::check(!$link['pending_mark'],'Дождись проверки предыдущего подтверждения.',409);
                $this->db->executeStatement('UPDATE debt_links SET pending_mark=?,mark_issue=NULL WHERE id=?',
                    [json_encode($decision,JSON_THROW_ON_ERROR),$id]);
            }
        } else {
            throw new Problem('Неизвестное действие.');
        }
        if ($link['origin']) $this->db->executeStatement('UPDATE debt_links SET due=now(),lease=NULL WHERE id=?',[$id]);
        return compact('id');
    }
}

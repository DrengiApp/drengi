<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class DebtLinks
{
    public const PROTOCOL=1;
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
            $other=$this->db->fetchAssociative('SELECT * FROM debt_links WHERE id=? AND partner=? AND notes=?',
                [$link['partner'],$link['id'],(int)$link['notes']]);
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

    private function invite(string $account,bool $notes): array
    {
        $this->available($account);
        $token=bin2hex(random_bytes(32));
        $code=$this->origin.'/#debt='.self::PROTOCOL.'-'.(int)$notes.'-'.$token;
        $row=$this->db->fetchAssociative("INSERT INTO debt_links(account,issuer,state,notes,ticket,expires)
            VALUES (?,true,'invite',?,?,now()+interval '1 hour') RETURNING id,expires",
            [$account,(int)$notes,hash('sha256',$token)]);
        return ['id'=>$row['id'],'code'=>$code,'expires'=>Clock::utc($row['expires'])];
    }

    private function join(string $account,#[\SensitiveParameter] string $code,bool $notes): array
    {
        Problem::check(strlen($code)<400 && preg_match('~^([^#]+)/#debt=([1-9][0-9]*)-([01])-([a-f0-9]{64})$~D',trim($code),$m),
            'Проверь ссылку или код взаиморасчётов.');
        [,$origin,$version,$scope,$token]=$m;
        Problem::check((int)$version===self::PROTOCOL,'Версии взаиморасчётов не совпадают. Обнови Дреньги.',409);
        Problem::check((int)$notes===(int)$scope,'Условия передачи примечаний изменились.',409);
        $this->available($account);
        if ($origin!==$this->origin) {
            Problem::check(self::publicOrigin($this->origin) && self::publicOrigin($origin),
                'Для связи разных установок нужны два публичных HTTPS-адреса.');
            return (new DebtProtocol($this->db,$this->origin))->begin($account,$origin,$token,$notes);
        }
        $route=self::route($this->db,$token,true);
        Problem::check((bool)$route,self::EXPIRED,409);
        $id=$this->db->fetchOne("INSERT INTO debt_links(account,issuer,state,notes,partner)
            VALUES (?,false,'local',?,?) RETURNING id",[$account,(int)$notes,$route['id']]);
        $this->inside($route['book'],true,function() use ($route,$token,$notes,$id) {
            Problem::check($this->db->executeStatement("UPDATE debt_links SET state='local',partner=?,ticket=NULL,expires=NULL
                WHERE id=? AND state='invite' AND notes=? AND ticket=? AND expires>clock_timestamp()",
                [$id,$route['id'],(int)$notes,hash('sha256',$token)])===1,self::EXPIRED,409);
        });
        return compact('id');
    }

    public static function mapping(array $link): array
    {
        return json_decode($link['mapping'],true,8,JSON_THROW_ON_ERROR);
    }

    public static function pairs(array $link): array
    {
        $pairs=self::mapping($link)['pairs'];
        return $link['issuer']?$pairs:array_map(array_reverse(...),$pairs);
    }

    private function matchCurrencies(array $link,array $p): void
    {
        $previous=self::mapping($link);
        Problem::check(($p['number']??null)===$previous['number'] && ($p['issuer']??null)===$previous['issuer'],
            'Сопоставление изменилось. Проверь валюты заново.',409);
        $own=(new DebtLedger($this->db,$link))->read()['assets'];
        $peer=$this->peer($link,lock:true)['assets']??[];
        $pairs=$p['pairs']??null;
        Problem::check(is_array($pairs) && array_is_list($pairs),'Проверь пары валют.');
        foreach ($pairs as $pair) {
            Problem::check(is_array($pair) && array_is_list($pair) && count($pair)===2
                && is_string($pair[0]) && is_string($pair[1]) && isset($own[$pair[0]],$peer[$pair[1]]),
                'Валюта исчезла из выписки. Проверь список.',409);
            unset($own[$pair[0]],$peer[$pair[1]]);
        }
        $mapping=json_encode(['number'=>$previous['number']+1,'issuer'=>$link['issuer'],
            'pairs'=>$link['issuer']?$pairs:array_map(array_reverse(...),$pairs)],JSON_THROW_ON_ERROR);
        $save=fn($row)=>$this->db->executeStatement('UPDATE debt_links SET mapping=? WHERE id=?',[$mapping,$row['id']]);
        if ($link['state']==='local') $this->local($link,$save,true);
        $save($link);
    }

    public function change(#[\SensitiveParameter] array $p): array
    {
        $account=$p['account']??'';
        $action=$p['action']??'';
        if ($action==='invite' || $action==='join') {
            Problem::check(is_bool($p['notes']??null),'Подтверди условия обмена.');
            return $action==='invite'?$this->invite($account,$p['notes']):$this->join($account,$p['code']??'',$p['notes']);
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
            $decision=array_intersect_key($p,array_flip(['through','quote','request']));
            Problem::check(preg_match(Editor::REQUEST_ID,$p['request']??'') && preg_match('/^[a-f0-9]{64}$/D',$p['quote']??''),
                'Обнови остатки перед подтверждением.');
            Problem::check(Clock::cutoff($p['through']??'')->getTimestamp()<=time(),'Нельзя подтвердить будущий остаток.');
            if ($this->db->fetchOne('SELECT 1 FROM debt_marks WHERE request=? AND account=?',[$p['request'],$account])) return compact('id');
            if ($link['state']==='local') {
                (new DebtLedger($this->db,$link))->stamp($this->peer($link,lock:true),self::pairs($link),$decision);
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

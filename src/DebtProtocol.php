<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** The public endpoint never dials a caller. A one-use ticket starts a two-way HTTPS handshake. */
final readonly class DebtProtocol
{
    private const OFFLINE='Нет связи с другой установкой.';
    private const BAD='Не удалось проверить ответ другой установки.';
    private const LIMIT=16777216;
    private const SECRET='/^[a-f0-9]{64}$/D';
    private SecretBox $keys;

    public function __construct(private Connection $db,private string $origin,?SecretBox $keys=null)
    {
        Problem::check(DebtLinks::publicOrigin($origin),'Нужен публичный адрес установки.',404);
        $this->keys=$keys??new SecretBox(Installation::secretKey('debts:'.$origin));
    }

    public function begin(string $account,string $origin,#[\SensitiveParameter] string $ticket,bool $notes): array
    {
        Problem::check(DebtLinks::publicOrigin($origin) && $origin!==$this->origin);
        $grant=bin2hex(random_bytes(32));
        $id=$this->db->fetchOne("INSERT INTO debt_links(account,issuer,state,notes,origin,digest,box,due,expires)
            VALUES (?,false,'join',?,?,?,?,now(),now()+interval '1 hour') RETURNING id",
            [$account,(int)$notes,$origin,hash('sha256',$grant),$this->keys->seal(compact('ticket','grant'))]);
        return compact('id');
    }

    public static function version(mixed $supported): int
    {
        Problem::check(is_array($supported) && array_is_list($supported) && $supported && count($supported)<=16
            && array_all($supported,static fn($v)=>is_int($v) && $v>0),self::BAD);
        if (!in_array(DebtLinks::PROTOCOL,$supported,true)) {
            throw new Problem(min($supported)>DebtLinks::PROTOCOL?'Обнови эту установку Дренег.':
                'Попроси другую сторону обновить Дреньги.',426);
        }
        return DebtLinks::PROTOCOL;
    }

    public function receive(#[\SensitiveParameter] string $authorization,#[\SensitiveParameter] array $p): array
    {
        Problem::check(preg_match('/^Bearer ([a-f0-9]{64})$/D',$authorization,$m)===1,'Нет доступа.',401);
        $version=self::version($p['versions']??null);
        $origin=$p['origin']??null;
        $action=$p['action']??null;
        $grant=$p['grant']??'';
        $notes=$p['notes']??null;
        Problem::check(DebtLinks::publicOrigin($origin) && $origin!==$this->origin && is_bool($notes)
            && in_array($action,['join','bind','read'],true)
            && ($action==='read'?is_string($p['etag']??''):is_string($grant) && preg_match(self::SECRET,$grant)));
        $route=DebtLinks::route($this->db,$m[1],$action==='join');
        Problem::check((bool)$route,'Связь закрыта.',410);
        $digest=hash('sha256',$m[1]);
        $result=Database::inBook($this->db,$route['book'],function(Connection $db) use (
            $action,$route,$digest,$notes,$origin,$grant,$version,$p
        ) {
            $id=$route['id'];
            $row=$db->fetchAssociative('SELECT id,account,notes,state,ticket,digest,origin,issuer,box,mapping
                FROM debt_links WHERE id=? AND (expires IS NULL OR expires>clock_timestamp())',[$id]);
            Problem::check($row && ($action==='join'?$row['ticket']:$row['digest'])===$digest,'Связь закрыта.',410);
            Problem::check($row['notes']===$notes,'Условия обмена не совпадают.',409);
            if ($action==='join' && $row['state']==='invite') {
                $callback=bin2hex(random_bytes(32));
                $db->executeStatement("UPDATE debt_links SET state='verify',origin=?,digest=?,box=?,due=now(),protocol=? WHERE id=?",
                    [$origin,hash('sha256',$callback),$this->keys->seal(['out'=>$grant,'grant'=>$callback]),$version,$id]);
                return [];
            }
            Problem::check($row['origin']===$origin,'Проверь установку.',403);
            if ($action==='bind' && $row['state']==='join') {
                $db->executeStatement("UPDATE debt_links SET state='active',box=?,expires=NULL,protocol=?,lease=NULL,due=now(),issue=NULL WHERE id=?",
                    [$this->keys->seal(['out'=>$grant]),$version,$id]);
                return [];
            }
            if ($action!=='read') {
                // A lost HTTP response must not create a second link or allow replacement of a credential.
                Problem::check(($action==='join'?$row['state']==='verify':!$row['issuer'] && $row['state']==='active')
                    && hash_equals($this->keys->read($row['box'])['out'],$grant),'Связь уже настроена.',409);
                return [];
            }
            Problem::check($row['state']==='active','Идёт подключение.',409);
            $data=(new DebtLedger($db,$row))->read();
            $etag=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
            return ['mapping'=>DebtLinks::mapping($row),'etag'=>$etag]+(($p['etag']??null)===$etag?[]:['data'=>$data]);
        },$action!=='read');
        return ['origin'=>$this->origin,'versions'=>[DebtLinks::PROTOCOL],'version'=>$version,'notes'=>$notes]+$result;
    }

    private static function send(string $origin,#[\SensitiveParameter] string $key,#[\SensitiveParameter] array $request): array
    {
        Problem::check(DebtLinks::publicOrigin($origin),self::BAD);
        $curl=curl_init($origin.'/api/debt-peer');
        $body='';
        $oversize=false;
        curl_setopt_array($curl,[CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROXY=>'',
            CURLOPT_RESOLVE=>PublicHttps::resolve($origin,self::OFFLINE),CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_TIMEOUT=>15,
            CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json'],
            // Keep the same bound for a streamed response without a Content-Length header.
            CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body,&$oversize): int {
                if (strlen($body)+strlen($chunk)>self::LIMIT) {
                    $oversize=true;
                    return 0;
                }
                $body.=$chunk;
                return strlen($chunk);
            },
            CURLOPT_POSTFIELDS=>json_encode($request,JSON_THROW_ON_ERROR),CURLOPT_MAXFILESIZE=>self::LIMIT]);
        WorkerStop::interruptible($curl);
        $ok=curl_exec($curl);
        $status=curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
        Problem::check(!$oversize && curl_errno($curl)!==CURLE_FILESIZE_EXCEEDED,'Встречная выписка больше 16 МиБ.',413);
        $reply=$ok?json_decode($body,true,16):null;
        if ($status===410 && ($reply['error']??null)==='gone' && ($reply['origin']??null)===$origin) {
            throw new Problem('Приглашение истекло или связь разорвана.',410);
        }
        if ($status===426) self::version($reply['versions']??null);
        Problem::check($status!==404,'Попроси другую сторону проверить адрес и обновить Дреньги.',404);
        Problem::check($status!==409,'Другая сторона не подтвердила условия обмена.',409);
        Problem::check($status===200 && is_array($reply),self::OFFLINE,502);
        return $reply;
    }

    /** No network calls in a database transaction. The worker discards a reply after a break or a newer request. */
    public function exchange(#[\SensitiveParameter] array $link,?\Closure $send=null): array
    {
        $keys=$this->keys->read($link['box']);
        $action=match($link['state']) {'join'=>'join','verify'=>'bind','active'=>'read'};
        $request=['action'=>$action,'origin'=>$this->origin,'versions'=>[DebtLinks::PROTOCOL],'notes'=>$link['notes']];
        if ($action==='read') $request['etag']=$link['etag'];
        else $request['grant']=$keys['grant'];
        $reply=($send??self::send(...))($link['origin'],$keys['ticket']??$keys['out'],$request);
        $version=self::version($reply['versions']??null);
        Problem::check(($reply['origin']??null)===$link['origin'] && ($reply['version']??null)===$version
            && ($reply['notes']??null)===$link['notes'],self::BAD);
        if ($action==='join') return ['wait'=>true];
        if ($action==='bind') return ['box'=>$this->keys->seal(['out'=>$keys['out']]),'version'=>$version];
        $etag=$reply['etag']??null;
        Problem::check(is_string($etag) && preg_match(self::SECRET,$etag),self::BAD);
        $mapping=$reply['mapping']??null;
        self::checkMapping($mapping);
        $data=$reply['data']??null;
        if ($data!==null) {
            self::validate($data,$link['notes']);
            Problem::check(hash_equals($etag,hash('sha256',json_encode($data,JSON_THROW_ON_ERROR))),self::BAD);
        } else {
            Problem::check($link['etag']===$etag,self::BAD);
        }
        return compact('data','etag','mapping','version');
    }

    private static function key(mixed $key): bool
    {
        return is_string($key) && preg_match('/^u[a-f0-9]{32}$/D',$key)===1;
    }

    private static function checkMapping(mixed $map): void
    {
        Problem::check(is_array($map) && count($map)===3 && is_int($map['number']??null) && $map['number']>=0
            && $map['number']<PHP_INT_MAX && is_bool($map['issuer']??null)
            && is_array($map['pairs']??null) && array_is_list($map['pairs']),self::BAD);
        $a=$b=[];
        foreach ($map['pairs'] as $pair) {
            Problem::check(is_array($pair) && array_is_list($pair) && count($pair)===2 && self::key($pair[0]) && self::key($pair[1])
                && !isset($a[$pair[0]]) && !isset($b[$pair[1]]),self::BAD);
            $a[$pair[0]]=$b[$pair[1]]=true;
        }
    }

    private static function amount(mixed $number): bool
    {
        return is_string($number) && preg_match('/^(0|-?[1-9]\d{0,39})$/D',$number)===1;
    }

    private static function unit(mixed $u): bool
    {
        return is_array($u) && self::key($u['key']??null) && is_string($u['code']??null)
            && is_string($u['name']??null) && mb_strlen($u['name'])<=160 && mb_strlen($u['code'])<=64
            && is_int($u['scale']??null) && $u['scale']>=0 && $u['scale']<=18;
    }

    /** Reject rather than retain unknown fields (including notes without consent). */
    public static function validate(mixed $data,bool $notes): void
    {
        Problem::check(is_array($data) && count($data)===3 && is_array($data['assets']??null)
            && is_array($data['rows']??null) && array_is_list($data['rows'])
            && is_array($data['marks']??null) && array_is_list($data['marks']),self::BAD);
        foreach ($data['assets'] as $key=>$u) {
            Problem::check(self::unit($u) && count($u)===6 && $key===$u['key'] && self::amount($u['opening']??null)
                && array_key_exists('instrument',$u) && ($u['instrument']===null
                    || is_string($u['instrument']) && strlen($u['instrument'])<=256),self::BAD);
        }
        $previous='';
        foreach ($data['rows'] as $r) {
            Problem::check(is_array($r) && count($r)===4+(int)$notes && self::key($r['asset']??null)
                && isset($data['assets'][$r['asset']]) && self::amount($r['minor']??null) && $r['minor']!=='0'
                && is_string($r['wall']??null) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',$r['wall'])
                && is_string($r['moment']??null) && $r['moment']>=$previous
                && (!$notes || is_string($r['note']??null) && mb_strlen($r['note'])<=32767),self::BAD);
            Clock::cutoff($r['moment']);
            $previous=$r['moment'];
        }
        foreach ($data['marks'] as $m) {
            Problem::check(is_array($m) && count($m)===3 && is_string($m['at']??null) && is_string($m['through']??null)
                && is_array($m['amounts']??null) && array_is_list($m['amounts']),self::BAD);
            Clock::cutoff($m['at']);
            Clock::cutoff($m['through']);
            Problem::check($m['through']<=$m['at'],self::BAD);
            $seen=[];
            foreach ($m['amounts'] as $u) {
                Problem::check(self::unit($u) && count($u)===5 && !isset($seen[$u['key']])
                    && self::amount($u['minor']??null) && $u['minor']!=='0',self::BAD);
                $seen[$u['key']]=true;
            }
        }
    }
}

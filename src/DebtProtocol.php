<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** The public endpoint never dials a caller. A one-use ticket starts a two-way HTTPS handshake. */
final readonly class DebtProtocol
{
    private const OFFLINE='Нет связи с другой установкой.';
    public const LIMIT=16777216;
    private const SECRET='/^[a-f0-9]{64}$/D';
    private const META=['origin','version','scope'];
    private SecretBox $keys;

    public function __construct(private Connection $db,private string $origin,?SecretBox $keys=null)
    {
        Problem::check(DebtLinks::publicOrigin($origin),'Нужен публичный адрес установки.',404);
        $this->keys=$keys??new SecretBox(Installation::secretKey('debts:'.$origin));
    }

    public function begin(string $account,string $origin,#[\SensitiveParameter] string $ticket,string $scope): array
    {
        Problem::check(DebtLinks::publicOrigin($origin) && $origin!==$this->origin);
        $grant=bin2hex(random_bytes(32));
        $id=$this->db->fetchOne("INSERT INTO debt_links(account,issuer,state,scope,origin,digest,box,due,expires)
            VALUES (?,false,'join',?,?,?,?,now(),now()+interval '1 hour') RETURNING id",
            [$account,$scope,$origin,hash('sha256',$grant),$this->keys->seal(compact('ticket','grant'))]);
        return compact('id');
    }

    public static function version(mixed $supported): int
    {
        DebtMessage::check(is_array($supported) && array_is_list($supported) && $supported && count($supported)<=16
            && array_all($supported,static fn($v)=>is_int($v) && $v>0 && $v<=65535)
            && count($supported)===count(array_unique($supported)),'versions');
        if (!in_array(DebtLinks::PROTOCOL,$supported,true)) {
            throw new Problem(min($supported)>DebtLinks::PROTOCOL?'Обнови эту установку Дренег.':
                'Попроси другую сторону обновить программу.',409,
                ['error'=>'unsupported_version','versions'=>[DebtLinks::PROTOCOL],'retryable'=>false]);
        }
        return DebtLinks::PROTOCOL;
    }

    public static function error(string $origin,Problem $e): array
    {
        $error=match($e->getCode()) {
            401,403=>'unauthorized',410=>'link_gone',413=>'too_large',503=>'unavailable',default=>'invalid_message',
        };
        return compact('origin')+$e->fields+['error'=>$error,'retryable'=>$e->getCode()===503];
    }

    public function receive(#[\SensitiveParameter] string $authorization,#[\SensitiveParameter] array $p): array
    {
        Problem::check(preg_match('/^Bearer ([a-f0-9]{64})$/D',$authorization,$m)===1,'Нет доступа.',401);
        $origin=$p['origin']??null;
        $action=$p['action']??null;
        $grant=$p['grant']??null;
        $scope=$p['scope']??null;
        DebtMessage::check(in_array($action,['join','bind','read'],true),'action');
        if ($action!=='join') DebtMessage::check(is_int($p['version']??null) && $p['version']>0 && $p['version']<=65535,'version');
        $version=self::version($action==='join'?($p['versions']??null):[$p['version']]);
        DebtMessage::check(DebtLinks::publicOrigin($origin) && $origin!==$this->origin,'origin');
        DebtMessage::check(in_array($scope,['history','notes','balances'],true),'scope');
        DebtMessage::fields($p,['action','origin','scope',$action==='join'?'versions':'version',$action==='read'?'revision':'grant']);
        if ($action!=='read') {
            DebtMessage::check(is_string($grant) && preg_match(self::SECRET,$grant) && !hash_equals($m[1],$grant),'grant');
        } elseif (array_key_exists('revision',$p)) {
            DebtMessage::check($scope!=='balances','revision');
            DebtMessage::revision($p['revision']);
        }
        $route=DebtLinks::route($this->db,$m[1],$action==='join');
        Problem::check((bool)$route,'Связь закрыта.',410);
        $digest=hash('sha256',$m[1]);
        $result=Database::inBook($this->db,$route['book'],function(Connection $db) use (
            $action,$route,$digest,$scope,$origin,$grant,$version,$p
        ) {
            $id=$route['id'];
            $row=$db->fetchAssociative('SELECT id,account,scope,state,ticket,digest,origin,issuer,box,mapping,protocol
                FROM debt_links WHERE id=? AND (expires IS NULL OR expires>clock_timestamp())',[$id]);
            Problem::check($row && ($action==='join'?$row['ticket']:$row['digest'])===$digest,'Связь закрыта.',410);
            if ($row['scope']!==$scope) throw new Problem('Условия обмена не совпадают.',409,['error'=>'scope_mismatch']);
            if ($action==='join' && $row['state']==='invite') {
                $callback=bin2hex(random_bytes(32));
                $db->executeStatement("UPDATE debt_links SET state='verify',origin=?,digest=?,box=?,due=now(),protocol=? WHERE id=?",
                    [$origin,hash('sha256',$callback),$this->keys->seal(['out'=>$grant,'grant'=>$callback]),$version,$id]);
                return [];
            }
            Problem::check($row['origin']===$origin,'Проверь установку.',403);
            DebtMessage::check($row['protocol']===null || $row['protocol']===$version,'version');
            if ($action==='bind' && $row['state']==='join') {
                $db->executeStatement("UPDATE debt_links SET state='active',box=?,expires=NULL,protocol=?,lease=NULL,due=now(),issue=NULL WHERE id=?",
                    [$this->keys->seal(['out'=>$grant]),$version,$id]);
                return [];
            }
            if ($action!=='read') {
                if (!(($action==='join'?$row['state']==='verify':!$row['issuer'] && $row['state']==='active')
                    && hash_equals($this->keys->read($row['box'])['out'],$grant))) {
                    throw new Problem('Связь уже настроена.',409,['error'=>'grant_conflict']);
                }
                return [];
            }
            if ($row['state']!=='active') throw new Problem('Идёт подключение.',409,['error'=>'pairing_pending','retryable'=>true]);
            $data=(new DebtLedger($db,$row))->read();
            $data['assets']=array_values($data['assets']);
            if ($scope==='balances') {
                $balances=array_map(static function($u) {
                    $u['minor']=$u['opening'];
                    unset($u['opening']);
                    return $u;
                },$data['assets']);
                return ['kind'=>'balances','asOf'=>$data['asOf'],'balances'=>$balances,'pairs'=>$data['pairs']];
            }
            $revision=hash('sha256',json_encode($data,JSON_THROW_ON_ERROR));
            if (($p['revision']??null)===$revision) return ['kind'=>'unchanged','revision'=>$revision];
            return ['kind'=>'snapshot','revision'=>$revision,'data'=>$data];
        },$action!=='read');
        return ['origin'=>$this->origin,'version'=>$version,'scope'=>$scope]+$result;
    }

    private static function send(string $origin,#[\SensitiveParameter] string $key,#[\SensitiveParameter] array $request): array
    {
        Problem::check(DebtLinks::publicOrigin($origin),'Проверь адрес другой установки.');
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
        if ($oversize || curl_errno($curl)===CURLE_FILESIZE_EXCEEDED) {
            throw new Problem('Встречная выписка больше 16 МиБ.',413,['retryable'=>false]);
        }
        $type=strtolower(trim(explode(';',curl_getinfo($curl,CURLINFO_CONTENT_TYPE)??'')[0]));
        Problem::check($ok && $type==='application/json',self::OFFLINE,502);
        try {
            $reply=DebtMessage::decode($body);
        } catch (\JsonException) {
            throw new Problem('В ответе другой установки нет корректного JSON.',502);
        }
        if ($status!==200) self::failure($origin,$status,$reply);
        return $reply;
    }

    /** A proxy's 410 or an unrelated JSON error must never erase a working link. */
    public static function failure(string $origin,int $status,array $reply): never
    {
        Problem::check(($reply['origin']??null)===$origin && is_bool($reply['retryable']??null),self::OFFLINE,502);
        $error=$reply['error']??null;
        if ($status===410 && $error==='link_gone' && !$reply['retryable'] && count($reply)===3) {
            throw new Problem('Приглашение истекло или связь разорвана.',410,['error'=>'link_gone','retryable'=>false]);
        }
        if ($status===409 && $error==='unsupported_version') self::version($reply['versions']??null);
        $message=match ([$status,$error]) {
            [409,'pairing_pending']=>'Идёт подключение.',
            [409,'scope_mismatch']=>'Условия обмена не совпадают. Создай новую ссылку.',
            [409,'grant_conflict']=>'Приглашение уже использовано. Создай новую ссылку.',
            [401,'unauthorized'],[403,'unauthorized']=>'Другая сторона отклонила доступ.',
            [413,'too_large']=>'Встречная выписка больше 16 МиБ.',
            [400,'invalid_message'],[422,'invalid_message'],[422,'invalid_amount']=>'Другая сторона отклонила запрос.',
            default=>throw new Problem(self::OFFLINE,502),
        };
        throw new Problem($message,$status,['retryable'=>$error==='pairing_pending']);
    }

    /** No network calls in a database transaction. The worker discards a reply after a break or a newer request. */
    public function exchange(#[\SensitiveParameter] array $link,?\Closure $send=null): array
    {
        $keys=$this->keys->read($link['box']);
        $action=match($link['state']) {'join'=>'join','verify'=>'bind','active'=>'read'};
        $scope=$link['scope'];
        $version=$link['protocol']??DebtLinks::PROTOCOL;
        $request=['action'=>$action,'origin'=>$this->origin,'scope'=>$scope]
            +($action==='join'?['versions'=>[DebtLinks::PROTOCOL]]:['version'=>$version]);
        if ($action!=='read') $request['grant']=$keys['grant'];
        elseif ($scope!=='balances' && $link['cached'] && $link['revision']!==null) $request['revision']=$link['revision'];
        $reply=($send??self::send(...))($link['origin'],$keys['ticket']??$keys['out'],$request);
        DebtMessage::check(($reply['origin']??null)===$link['origin'],'origin');
        DebtMessage::check(($reply['version']??null)===$version,'version');
        DebtMessage::check(($reply['scope']??null)===$scope,'scope','scope_mismatch');
        if ($action!=='read') {
            DebtMessage::fields($reply,self::META);
            if ($action==='join') return ['wait'=>true,'version'=>$version];
            return ['box'=>$this->keys->seal(['out'=>$keys['out']]),'version'=>$version];
        }
        $kind=$reply['kind']??null;
        if ($scope==='balances') {
            DebtMessage::check($kind==='balances','kind','scope_mismatch');
            DebtMessage::fields($reply,[...self::META,'kind','asOf','balances','pairs']);
            return ['data'=>DebtMessage::balances($reply),'revision'=>null];
        }
        $revision=$reply['revision']??null;
        if (array_key_exists('revision',$reply)) DebtMessage::revision($revision);
        if ($kind==='unchanged') {
            DebtMessage::fields($reply,[...self::META,'kind','revision']);
            DebtMessage::check(isset($request['revision']) && $revision===$request['revision'],'revision');
            return ['data'=>null,'revision'=>$revision];
        }
        DebtMessage::check($kind==='snapshot','kind');
        DebtMessage::fields($reply,[...self::META,'kind','revision','data']);
        return ['data'=>DebtMessage::snapshot($reply['data']??null,$scope==='notes'),'revision'=>$revision];
    }
}

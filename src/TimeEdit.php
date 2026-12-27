<?php
declare(strict_types=1);

namespace Drengi;

use DateTimeImmutable as Date;
use DateTimeZone as Zone;
use Doctrine\DBAL\Connection;

/** A preview is stateless. The token freezes the selection, its versions and the proposed clocks. */
final readonly class TimeEdit
{
    private Reports $read;
    private PostingRules $posting;
    private Zone $viewer;

    public function __construct(private Connection $db,private string $zone,private string $session,
                                private string $member='me',private ?string $apiKeyId=null)
    {
        $this->viewer=Clock::zone($zone);
        $this->read=new Reports($db,$zone);
        $this->posting=new PostingRules($db,$zone);
    }

    /** Normalize REST objects and MCP arguments before the idempotency check. */
    public static function external(\stdClass $body): array
    {
        $q=(array)$body;
        if (array_key_exists('rules',$q)) {
            Problem::check(is_array($q['rules']) && array_is_list($q['rules']),'Передай список правил.');
            foreach ($q['rules'] as &$rule) {
                Problem::check(is_object($rule) || is_array($rule),'Проверь правило.');
                $rule=(array)$rule;
                if (isset($rule['filter'])) {
                    Problem::check(is_array($rule['filter']) || is_object($rule['filter']),'Проверь отбор.');
                    $f=(array)$rule['filter'];
                    Problem::check(!array_diff(array_keys($f),['from','to','account','asset','type','category','source',
                        'tag','author','text',...TimeFilter::FIELDS]),'Неизвестный параметр отбора.');
                    Problem::check(!isset($f['category'],$f['source']),'Выбери категорию или источник.');
                    foreach (['account','asset','category','source','author','tag'] as $field) {
                        if (isset($f[$field])) self::id($f[$field]);
                    }
                    if (isset($f['category']) || isset($f['source'])) $f['ref']=$f['category']??$f['source'];
                    ksort($f);
                    $rule['filter']=$f;
                }
                ksort($rule);
            }
        }
        ksort($q);
        return $q;
    }

    private static function id(mixed $id): void
    {
        Problem::check(is_string($id) && preg_match('/^[A-Za-z0-9_-]{1,160}$/D',$id)===1,'Проверь идентификатор.');
    }

    private static function version(mixed $v): int
    {
        Problem::check(is_string($v) && ctype_digit($v) && (string)(int)$v===$v,'Передай текущую версию строкой.');
        return (int)$v;
    }

    private function rules(array $q): array
    {
        $rules=$q['rules']??[];
        if (isset($q['undoVersion'])) {
            Problem::check(!isset($q['rules']),'Для отмены укажи только версию правки.');
            $until=self::version($q['undoVersion']);
            $header=$this->db->fetchOne("SELECT result FROM history WHERE version=? AND action='bulk'
                AND op LIKE 'time-%' AND fingerprint<>''",[$until]);
            Problem::check((bool)$header,'Правка времени не найдена в этом бюджете.',404);
            $undo=json_decode($header,true,8,JSON_THROW_ON_ERROR);
            return [[],[],$undo+compact('until')];
        }
        Problem::check(is_array($rules) && array_is_list($rules) && $rules && count($rules)<=100,'Передай от 1 до 100 правил.');
        $actions=[];
        foreach ($rules as $rule) {
            Problem::check(is_array($rule),'Проверь правило.');
            if (isset($rule['id'])) {
                self::id($rule['id']);
                self::version($rule['expectedVersion']??null);
            } else {
                $f=$rule['filter']??null;
                Problem::check(is_array($f) && !array_diff(array_keys($f),['from','to','after','since','account','asset','type','category',
                    'source','ref','exactRef','kind','tag','exceptions','author','min','max','text',...TimeFilter::FIELDS]),
                    'Укажи операцию с версией или фильтр журнала.');
                foreach ($f as $key=>$v) {
                    Problem::check($key==='exactRef'?is_bool($v):is_string($v) && !str_contains($v,"\0"),'Проверь отбор.');
                }
                Problem::check(isset($f['timeBasis']) ? !isset($f['from']) && !isset($f['to'])
                    : isset($f['from'],$f['to']) && !isset($f['fromAt']) && !isset($f['beforeAt']),
                    'Укажи обе даты или точный интервал.');
                $kind=$f['type']??$f['kind']??'';
                Problem::check(($kind==='' && !isset($f['type'])) || in_array($kind,['income','expense','transfer','exchange'],true),
                    'Выбери вид операции. У начальных остатков нет времени.');
            }
            $actions[]=new TimeRule($rule,$this->viewer);
        }
        return [$rules,$actions,null];
    }

    private function restore(array $group): array
    {
        $prior=array_column(json_decode($group['prior'],true,16,JSON_THROW_ON_ERROR),null,'id');
        $rows=$group['lines'];
        foreach ($rows as &$row) {
            $saved=$prior[$row['id']]??null;
            Problem::check($saved!==null,'После правки изменился состав операции.');
            foreach (['wall','moment','zone'] as $field) $row[$field]=$saved[$field];
            $row['when']=(new Date($row['moment']))->setTimezone($this->viewer)->format(Clock::FORMAT);
        }
        return $rows;
    }

    private function proposal(array $group,array $rules,array $actions): array
    {
        $before=$group['lines'];
        $idx=$group['idx'];
        $after=[];
        try {
            Problem::check($before!==[],'Операция удалена или недоступна.');
            Problem::check($before[0]['kind']!=='opening','Начальные остатки не меняются.');
            if ($group['edited']!==null) {
                Problem::check((string)$group['edited']===$group['version'],'После правки операция уже менялась.');
                $after=$this->restore($group);
            } else {
                Problem::check($idx!==null,'Операция попала в несколько правил.');
                $rule=$rules[$idx];
                Problem::check(!isset($rule['id']) || $rule['expectedVersion']===$group['version'],'Версия операции изменилась.');
                if ($group['hits']!==null && $group['hits']<count($before)) {
                    foreach (['wall','moment','zone'] as $key) {
                        Problem::check(count(array_unique(array_column($before,$key)))===1,
                            'У позиций разное время. Отбор охватывает только часть операции.');
                    }
                }
                $after=array_map($actions[$idx]->change(...),$before);
                if (count($after)>1) {
                    $sameDay=static fn($k)=>count(array_unique(array_map(static fn($r)=>substr($r[$k],0,10),$after)))===1;
                    if (array_intersect(['transfer','exchange'],array_column($after,'kind'))) {
                        Problem::check(count(array_unique(array_column($after,'wall')))===1
                            && count(array_unique(array_map(static fn($r)=>strtotime($r['moment']),$after)))===1,
                            'У сторон операции и комиссии должно быть одно время.');
                    } else Problem::check($sameDay('when') || $sameDay('wall'),'Позиции окажутся в разные дни.');
                }
            }
            $this->posting->check($before,$after,bulk:true);
        } catch (Problem $e) {
            $locked=($e->fields['code']??'')==='account_reconciled';
            return ['after'=>$locked?$after:[],'status'=>$locked?'locked':'conflict','issue'=>$e->getMessage()]+$e->fields;
        }
        return ['after'=>$after,'status'=>$after===$before?'same':'change'];
    }

    private function time(array $row): array
    {
        return TimeFilter::details($row)+['occurredAt'=>Clock::utc($row['moment']),
            'localTime'=>(new Date($row['moment']))->setTimezone($this->viewer)->format('c')];
    }

    private function item(array $group,array $proposal,?string $crossing): array
    {
        $lines=[];
        foreach ($group['lines'] as $i=>$row) {
            if ($row['kind']==='opening') continue;
            $scale=$this->posting->assets[$row['asset']]['scale'];
            $lines[]=['id'=>$row['id'],'type'=>$row['kind'],'accountId'=>$row['account'],'authorId'=>$row['author'],
                'categoryId'=>$row['kind']==='expense'?$row['ref']:null,'sourceId'=>$row['kind']==='income'?$row['ref']:null,
                'assetId'=>$row['asset'],'minor'=>$row['minor'],'amount'=>bcdiv($row['minor'],'1'.str_repeat('0',$scale),$scale),
                'note'=>$row['note'],'before'=>$this->time($row),
                'after'=>isset($proposal['after'][$i])?$this->time($proposal['after'][$i]):null];
        }
        unset($proposal['after']);
        return ['id'=>$group['id'],'version'=>$group['version'],'rule'=>$group['idx']===null?null:$group['idx']+1,
            'crossing'=>$crossing,'lines'=>$lines]+$proposal;
    }

    public function preview(mixed $q): array
    {
        return $this->run($q,null,'');
    }

    /** Called under the same book lock and request ID check as an ordinary edit. */
    public function apply(mixed $q,string $actor,string $reason): array
    {
        return $this->run($q,$actor,$reason);
    }

    private function run(mixed $q,?string $actor,string $reason): array
    {
        $apply=$actor!==null;
        $extra=$apply?['excludeIds','excludeBlocked']:['offset','limit','status'];
        Problem::check(is_array($q) && !array_diff(array_keys($q),['rules','undoVersion','previewToken',...$extra])
            && !in_array(null,$q,true),'Проверь параметры правки времени.');
        $limit=$q['limit']??60;
        $offset=$q['offset']??0;
        $filter=$q['status']??null;
        $counts=['change'=>0,'same'=>0,'locked'=>0,'conflict'=>0];
        $crossings=['year'=>0,'month'=>0,'day'=>0];
        Problem::check(is_int($limit) && $limit>=1 && $limit<=100 && is_int($offset) && $offset>=0
            && ($filter===null || is_string($filter) && isset($counts[$filter])),'Проверь страницу предпросмотра.');
        $exclude=$q['excludeIds']??[];
        $skip=$q['excludeBlocked']??false;
        Problem::check(is_bool($skip) && is_array($exclude) && array_is_list($exclude),'Проверь список исключений.');
        foreach ($exclude as $id) self::id($id);
        $exclude=array_fill_keys($exclude,true);
        [$rules,$actions,$undo]=$this->rules($q);
        $token=$q['previewToken']??null;
        if ($token!==null || $offset || $apply) {
            Problem::check(is_string($token) && preg_match('/^(\d{1,19})\.[0-9a-f]{64}$/D',$token,$m)===1,
                'Сначала проверь изменения.');
            $lastId=(int)$m[1];
        } else {
            $lastId=(int)$this->db->fetchOne('SELECT coalesce(max(id),0) FROM entries');
        }
        $book=$this->db->fetchAssociative('SELECT book,generation FROM books');
        $hash=hash_init('sha256');
        hash_update($hash,json_encode([$book,$this->member,$this->apiKeyId,$this->zone,$rules,$undo,$lastId],JSON_THROW_ON_ERROR));
        $items=[];
        $total=$matched=$operations=$excluded=0;
        $blocked=null;
        foreach ($this->read->timeGroups($rules,$lastId,$undo) as $group) {
            $proposal=$this->proposal($group,$rules,$actions);
            hash_update($hash,json_encode([$group['id'],$group['version'],$group['idx'],$group['lines'],$proposal],JSON_THROW_ON_ERROR));
            $status=$proposal['status'];
            ++$counts[$status];
            ++$total;
            $crossing=null;
            if ($status==='change') {
                foreach ($crossings as $part=>$n) {
                    $length=match ($part) {'year'=>4,'month'=>7,'day'=>10};
                    foreach ($proposal['after'] as $i=>$line) {
                        if (substr($line['when'],0,$length)!==substr($group['lines'][$i]['when'],0,$length)) {
                            ++$crossings[$part];
                            $crossing??=$part;
                            break;
                        }
                    }
                }
            }
            if (isset($exclude[$group['id']])) ++$excluded;
            elseif ($status==='change') ++$operations;
            elseif (!$skip && ($status==='locked' || $status==='conflict') && (!$blocked || $status==='locked')) $blocked=$proposal;
            if (!$apply && (!$filter || $filter===$status) && $matched++>=$offset && count($items)<$limit) {
                $items[]=$this->item($group,$proposal,$crossing);
            }
        }
        Problem::check(!$undo || $total===$undo['operations'],'История группы неполна. Отмена недоступна.',409);
        $previewToken=$lastId.'.'.hash_hmac('sha256',hash_final($hash),$this->session);
        if ($token!==null && !hash_equals($previewToken,$token)) {
            throw new Problem('Выборка изменилась. Проверь изменения заново.',409,['code'=>'preview_changed']);
        }
        if (!$apply) {
            $nextOffset=$matched>$offset+$limit?$offset+$limit:null;
            return compact('previewToken','total','counts','crossings','items','nextOffset')+['timezone'=>$this->zone];
        }
        if ($blocked) throw new Problem($blocked['issue'],409,['code'=>$blocked['code']??'time_conflict']);
        Problem::check($excluded===count($exclude),'В списке исключений есть посторонняя операция.');
        Problem::check($operations>0,'Нет изменений.');
        $since=$this->read->version();
        $reason=($undo?'Отмена правки времени':'Правка времени').($reason!==''?' · '.$reason:'');
        $batch=new BulkEdit($this->db,$this->zone,$this->session,$this->member,$this->apiKeyId);
        $names=TagNotes::names($this->db);
        $snapshot=static fn($row)=>TagNotes::snapshot($row,$names);
        $history=$updates=[];
        $written=0;
        // Re-read in the locked transaction. Hold only a batch in memory, never the full ledger.
        foreach ($this->read->timeGroups($rules,$lastId,$undo) as $group) {
            if (isset($exclude[$group['id']])) continue;
            $proposal=$this->proposal($group,$rules,$actions);
            if ($proposal['status']!=='change') continue;
            $prior=array_map($snapshot,$group['lines']);
            $result=array_map($snapshot,$proposal['after']);
            foreach ($result as $row) $updates[]=$row;
            $history[]=['op'=>$group['id']]+compact('prior','result');
            ++$written;
            if (count($updates)>=250) $batch->flush($updates,$history,$actor,$reason,timeOnly:true);
        }
        Problem::check($written===$operations,'Выборка изменилась.',409);
        if ($updates) $batch->flush($updates,$history,$actor,$reason,timeOnly:true);
        return ['bulk',null,compact('since','operations')+['undoVersion'=>$q['undoVersion']??null],$reason.' · операций '.$operations];
    }
}

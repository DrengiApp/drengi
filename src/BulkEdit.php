<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class BulkEdit
{
    private const FIELDS = [
        'account'=>'account','accountOut'=>'account','accountIn'=>'account',
        'asset'=>'asset','assetOut'=>'asset','assetIn'=>'asset',
        'category'=>'category','source'=>'source','tagAdd'=>'tag','tagRemove'=>'tag','comment'=>null,
    ];

    public function __construct(private Connection $db, private string $zone, private string $session='', private string $member='me',
                                private ?string $apiKeyId=null) {}

    public function preview(array $q): array
    {
        return $this->run($q,null);
    }

    /** Only called by Editor after taking the book lock and checking the request key. */
    public function apply(array $q, string $actor): array
    {
        $plan=$this->run($q,$actor);
        $reason=$plan['reason'].' · операций '.$plan['operations'].' · позиций '.$plan['lines'];
        return [$plan['source']?'merge':'bulk',$plan['source'],$plan['target'],$reason];
    }

    private function run(array $q, ?string $actor): array
    {
        $read=new Reports($this->db,$this->zone);
        $field=$q['field']??null;
        $value=$q['value']??null;
        $merge=array_key_exists('merge',$q);
        $from=$q['merge']??null;
        $filter=$q['filter']??[];
        $offset=$q['offset']??0;
        Problem::check(is_string($field) && is_string($value) && $value!=='' && !str_contains($value,"\0")
            && is_int($offset) && $offset>=0 && is_array($filter));
        if ($merge) {
            Problem::check(is_string($from) && $from!=='' && !array_key_exists('filter',$q)
                && in_array($field,['folder','account','category','source','tag','asset'],true));
        } else {
            Problem::check(array_key_exists($field,self::FIELDS) && isset($filter['from'],$filter['to'])
                && !array_diff(array_keys($filter),['from','to','after','since','account','asset','ref','exactRef','kind','type','tag','exceptions','author','min','max','text',...TimeFilter::FIELDS]));
            foreach ($filter as $key=>$v) Problem::check($key==='exactRef'?is_bool($v):is_string($v));
        }
        $context=[$this->db->fetchOne("SELECT current_setting('drengi.book')"),$q['generation']??null,
            $this->member,$q['access']??null,$this->zone,$read->version(),$field,$value,$from,$filter];
        $token=hash_hmac('sha256',json_encode($context,JSON_THROW_ON_ERROR),$this->session);
        $apply=$actor!==null;
        if ($apply || $offset) {
            if (!is_string($q['token']??null) || !hash_equals($token,$q['token'])) {
                throw new Problem('Выборка изменилась. Проверь изменения заново.',409,['code'=>'preview_changed']);
            }
        }
        $catalog=new CatalogMerge($this->db);
        $source=$merge?$catalog->item($field,$from):null;
        $kind=$merge?$field:self::FIELDS[$field];
        $target=$kind?$catalog->item($kind,$value):['name'=>'Дополнен комментарий'];
        if (!$kind) Problem::check(trim($value)!=='' && mb_strlen($value)<=1500,'Введи текст до 1 500 знаков.');
        $links=$merge?$catalog->links($source,$target,$apply):[];
        $reason=$merge?'Объединение · '.$source['name'].' → '.$target['name']:match ($field) {
            'tagAdd'=>'Добавлен тег «'.$target['name'].'»',
            'tagRemove'=>'Снят тег «'.$target['name'].'»',
            'comment'=>'Дополнен комментарий',
            default=>match ($kind) {
                'source'=>'Источник', 'category'=>'Категория', 'account'=>'Счёт', 'asset'=>'Валюта',
            }.' → '.$target['name'],
        };
        $rules=new PostingRules($this->db,$this->zone);
        $notes=new TagNotes(TagNotes::names($this->db));
        $editor=$apply ? new Editor($this->db,$this->zone,$this->member,$actor) : null;
        $create=fn($name)=>$editor ? $editor->addTag($name,$this->apiKeyId) : '@'.$name;
        $matched=$operations=$lines=$openings=0;
        $rows=$updates=$history=[];
        foreach ($read->batchLines($filter,$from,$field) as $group) {
            ++$matched;
            $prior=$result=[];
            foreach ($group as $old) {
                $hit=$old['matched'];
                unset($old['matched']);
                $new=$hit?self::change($old,$field,$value,$from,$rules->assets,$notes,$create):$old;
                $old=TagNotes::snapshot($old,$notes->names);
                $new=TagNotes::snapshot($new,$notes->names);
                $prior[]=$old;
                $result[]=$new;
                if ($new===$old) continue;
                if ($old['kind']==='opening') ++$openings;
                if ($apply) $updates[]=$new;
                elseif ($lines>=$offset && $lines<$offset+60) $rows[]=[$old,$new];
                ++$lines;
            }
            if ($prior===$result) continue;
            ++$operations;
            $rules->check($prior,$result,bulk:true,mergedAsset:$field==='asset'?$from:null);
            if (in_array($kind,['account','asset'],true)) self::checkPair($prior,$result,$field);
            if ($apply) {
                $history[]=['op'=>$prior[0]['op']]+compact('prior','result');
                if (count($updates)>=250) $this->flush($updates,$history,$actor,$reason);
            }
        }
        if ($apply) {
            Problem::check($lines>0 || $merge,'Нет изменений.');
            if ($updates) $this->flush($updates,$history,$actor,$reason);
            if ($merge) CatalogTree::deleteItem($this->db,$field,$from);
        }
        return compact('source','target','links','matched','operations','lines','openings','rows','token','reason');
    }

    private static function change(array $r, string $field, string $value, ?string $from, array $assets,
                                   TagNotes $notes, callable $create): array
    {
        switch ($field) {
            case 'category':
            case 'source':
                if ($r['kind']===($field==='category'?'expense':'income')) $r['ref']=$value;
                break;
            case 'account':
            case 'accountIn':
            case 'accountOut':
                if ($field==='account' || ($r['kind']==='transfer' && ($r['minor']>0)===($field==='accountIn'))) {
                    $r['account']=$value;
                }
                break;
            case 'asset':
            case 'assetIn':
            case 'assetOut':
                if ($field!=='asset' && (!in_array($r['kind'],['transfer','exchange'],true)
                    || ($r['minor']>0)!==($field==='assetIn'))) break;
                $delta=$assets[$value]['scale']-$assets[$r['asset']]['scale'];
                $factor='1'.str_repeat('0',abs($delta));
                if ($delta<0) {
                    Problem::check(bcmod($r['minor'],$factor)==='0','Не хватает точности целевой валюты. Округление изменит сумму.');
                    $r['minor']=bcdiv($r['minor'],$factor,0);
                } elseif ($delta>0) {
                    $r['minor']=bcmul($r['minor'],$factor,0);
                    Problem::check(bccomp(ltrim($r['minor'],'-'),(string)PHP_INT_MAX,0)<=0,'Сумма превышает предел целевой валюты.');
                }
                $r['asset']=$value;
                break;
            case 'tag':
                $r=TagNotes::remap($r,static fn($id)=>$id===$from?$value:$id,$notes->names)+$r;
                break;
            case 'tagAdd':
                if (!in_array($value,$r['tags'],true)) {
                    $r['tags'][]=$value;
                    if (isset($r['mentions'])) $r['mentions']['manual'][]=$value;
                }
                Problem::check(count($r['tags'])<=50,'У одной из позиций уже 50 тегов.');
                break;
            case 'tagRemove':
                if (in_array($value,$r['tags'],true)) $r=TagNotes::detach($r,[$value],$notes->names,true)+$r;
                break;
            case 'comment':
                $r['note'].=($r['note']===''?'':"\n").trim($value);
                $r=$notes->link($r['note'],TagNotes::manual($r),$create)+$r;
                Problem::check(count($r['tags'])<=50,'У одной из позиций больше 50 тегов.');
                Problem::check(mb_strlen($r['note'])<=1500,'Комментарий получится длиннее 1 500 знаков.');
        }
        return $r;
    }

    private static function checkPair(array $prior, array $result, string $field): void
    {
        foreach ($result as $i=>$r) {
            if (!in_array($r['kind'],['exchange','transfer'],true)) continue;
            if ($r['minor']<0) $debit=$i;
            else $credit=$i;
        }
        if (!isset($debit,$credit)) return;
        $a=$result[$debit];
        $b=$result[$credit];
        PostingRules::pair($a,$b);
        Problem::check($field!=='asset' || $prior[$debit]['asset']!==$prior[$credit]['asset'] || $a['asset']===$b['asset'],
            'Выбрана только одна сторона перевода. Уточни фильтр или выбери сторону явно.');
    }

    public function flush(array &$updates, array &$history, string $actor, string $reason, bool $timeOnly=false): void
    {
        $sql=$timeOnly ? <<<'SQL'
            UPDATE entries e SET wall=v.wall,moment=v.moment,zone=v.zone
            FROM jsonb_to_recordset(CAST(? AS jsonb)) v(id bigint,op text,wall timestamp,moment timestamptz,zone text)
            WHERE e.id=v.id AND e.op=v.op
            SQL : <<<'SQL'
            UPDATE entries e SET account=v.account,ref=v.ref,asset=v.asset,minor=v.minor,note=v.note,tags=v.tags,mentions=v.mentions
            FROM jsonb_to_recordset(CAST(? AS jsonb))
                v(id bigint,op text,account text,ref text,asset text,minor bigint,note text,tags text[],mentions jsonb)
            WHERE e.id=v.id AND e.op=v.op
            SQL;
        $n=$this->db->executeStatement($sql,[json_encode($updates,JSON_THROW_ON_ERROR)]);
        Problem::check($n===count($updates),'Выборка изменилась. Проверь изменения заново.',409);
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO history(book,op,action,actor,actor_id,reason,prior,result,request,fingerprint,api_key_id)
            SELECT current_setting('drengi.book'),op,'edit',?,?,?,prior,result,gen_random_uuid(),'',?
            FROM jsonb_to_recordset(CAST(? AS jsonb)) v(op text,prior jsonb,result jsonb)
            SQL,[$actor,$this->member,$reason,$this->apiKeyId,json_encode($history,JSON_THROW_ON_ERROR)]);
        $updates=$history=[];
    }
}

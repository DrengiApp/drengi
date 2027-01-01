<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\{ArrayParameterType,Connection};

/** Links identify whole transactions. Neither the URL nor a backlink grants access. */
final readonly class OperationLinks
{
    private const PATH = '/#t/([a-zA-Z0-9_-]{1,128})/([a-zA-Z0-9_-]{12})/([a-zA-Z0-9_-]{1,160})';
    private const ERROR = 'Операция по ссылке недоступна. Проверь ссылку и доступ к бюджету.';

    public function __construct(private Connection $db, private string $zone) {}

    /** A restore can reuse operation IDs. Keep the internal generation out of shared URLs. */
    public static function stamp(string $generation,string $op): string
    {
        return strtr(substr(base64_encode(hash('sha256',$generation.'/'.$op,true)),0,12),'+/','-_');
    }

    public static function url(string $address,string $generation,string $op): string
    {
        return Api::origin().'/#t/'.rawurlencode($address).'/'.self::stamp($generation,$op).'/'.rawurlencode($op);
    }

    public function web(string $op): string
    {
        $b=$this->db->fetchAssociative('SELECT address,generation FROM current_book_address JOIN books USING(book)');
        return self::url($b['address'],$b['generation'],$op);
    }

    private function summary(array $row,string $op,bool $incoming=false,bool $details=true): array
    {
        $link=['budgetId'=>$row['address'],'transactionId'=>$op,'incoming'=>$incoming,
            'links'=>['web'=>self::url($row['address'],$row['generation'],$op)]];
        if (!$details) return $link;
        return $link+['budgetName'=>$row['title'],'kind'=>$row['kind'],'account'=>$row['account'],
            'article'=>$row['article'],'note'=>$row['note'],
            'when'=>(new \DateTimeImmutable($row['moment']))->setTimezone(Clock::zone($this->zone))->format(Clock::FORMAT),
            'minor'=>$row['minor'],'asset'=>json_decode($row['asset'],true,flags:JSON_THROW_ON_ERROR)];
    }

    private function target(mixed $url,string $op): array
    {
        Problem::check(is_string($url) && preg_match('~^'.preg_quote(Api::origin(),'~').self::PATH.'$~D',$url,$m),self::ERROR);
        $row=$this->db->fetchAssociative("SELECT *,book=current_setting('drengi.book') AS local
            FROM public.operation_target(public.resolve_book(?),?)",[$m[1],$m[3]]);
        Problem::check($row && self::stamp($row['generation'],$m[3])===$m[2],self::ERROR);
        Problem::check(!$row['local'] || $m[3]!==$op,'Нельзя связать операцию с собой.');
        return $row+['target'=>$m[3]];
    }

    public function preview(mixed $note,mixed $op): array
    {
        Problem::check(is_string($op) && is_string($note) && mb_strlen($note)<=6000);
        $data=['lines'=>[compact('note')]];
        [$targets,,$externalLinks]=$this->extract($data,[],$op,true);
        return ['note'=>$data['lines'][0]['note'],'externalLinks'=>$externalLinks,'related'=>array_values(array_map(
            fn($t)=>$this->summary($t,$t['target']),$targets))];
    }

    /** Resolve local transaction links first. Other web addresses stay plain attachments. */
    public function extract(array &$data,array $before,string $op,bool $allowed,array $current=[]): array
    {
        $data+=['related'=>[],'removeRelated'=>[]];
        foreach (['related','removeRelated'] as $key) {
            $values=$data[$key];
            Problem::check(is_array($values) && array_is_list($values) && count($values)<=32
                && array_all($values,static fn($u)=>is_string($u)),'Укажи до 32 связанных операций.');
        }
        $urls=$data['related'];
        $found=[];
        $old=array_column($before,'note','id');
        Problem::check(is_array($data['lines']??null),'Нужны позиции операции.');
        foreach ($data['lines'] as &$line) {
            $note=$line['note']??null;
            if (!is_string($note) || !str_contains($note,'://') || (is_string($line['id']??null) && $note===($old[$line['id']]??null))) continue;
            $line['note']=ExternalLinks::extract($note,$found);
        }
        $pasted=[];
        foreach (array_keys($found) as $url) {
            if (str_starts_with($url,Api::origin().'/#t/')) $urls[]=$url;
            else $pasted[]=['url'=>$url];
        }
        $data+=['externalLinks'=>[],'removeExternalLinks'=>[]];
        $external=ExternalLinks::merge($current,$data['externalLinks'],$data['removeExternalLinks'],$pasted);
        if (!$urls && !$data['removeRelated']) return [[],[],$external];
        Problem::check($allowed,'Для связи операций нужен доступ к журналу.',403);
        Problem::check($before || !$data['removeRelated'],'Связь можно снять при редактировании.');
        $add=$this->resolve($urls,$op);
        $remove=$this->resolve($data['removeRelated'],$op);
        Problem::check(!array_intersect_key($add,$remove),'Нельзя добавить и снять одну и ту же связь.');
        return [$add,$remove,$external];
    }

    private function resolve(array $urls,string $op): array
    {
        $targets=[];
        foreach (array_unique($urls) as $url) {
            Problem::check(count($targets)<32,'Можно указать до 32 связанных операций.');
            $t=$this->target($url,$op);
            $targets[$t['book'].'/'.$t['target']]=$t;
        }
        return $targets;
    }

    public function save(string $op,array $targets,array $remove): void
    {
        // An omitted or empty list cannot remove a link, even if the editor cannot see it.
        foreach ($remove as $t) {
            $deleted=$this->db->executeStatement("DELETE FROM operation_links WHERE book=current_setting('drengi.book')
                AND op=? AND target_book=? AND target_op=?",[$op,$t['book'],$t['target']]);
            Problem::check($deleted===1,'Исходящая связь не найдена. Открой операцию заново.',409);
        }
        foreach ($targets as $t) {
            $this->db->executeStatement("INSERT INTO operation_links(book,op,target_book,target_op,target_generation)
                VALUES (current_setting('drengi.book'),?,?,?,?) ON CONFLICT DO NOTHING",
                [$op,$t['book'],$t['target'],$t['local']?null:$t['generation']]);
        }
    }

    /** Both directions share the same access rules and restore checks. */
    private const EDGES=<<<'SQL'
            WITH edges AS (
                SELECT op,target_book AS peer,target_op AS target,false AS incoming,target_generation AS generation
                FROM operation_links WHERE book=current_setting('drengi.book') AND op IN (?)
                UNION ALL
                SELECT target_op,book,op,true,NULL FROM operation_links
                WHERE target_book=current_setting('drengi.book') AND target_op IN (?)
                    AND (target_generation IS NULL OR target_generation=(SELECT generation FROM books))
            ), visible AS (
                SELECT e.op,e.target,e.incoming,t.* FROM edges e
                CROSS JOIN LATERAL public.operation_target(e.peer,e.target) t
                WHERE e.generation IS NULL OR e.generation=t.generation
            )
            SQL;

    public function counts(array $ops): array
    {
        if (!$ops) return [];
        $type=ArrayParameterType::STRING;
        return $this->db->fetchAllKeyValue(self::EDGES.' SELECT op,sum(n) FROM (
            SELECT op,count(DISTINCT (book,target)) n FROM visible GROUP BY op
            UNION ALL SELECT op,jsonb_array_length(urls) FROM operation_urls WHERE op IN (?)
            ) counts GROUP BY op',[$ops,$ops,$ops],[$type,$type,$type]);
    }

    public function related(array $ops,bool $details=false): array
    {
        if (!$ops) return [];
        $sql=self::EDGES.' SELECT * FROM visible ORDER BY incoming,moment DESC,book,target';
        $type=ArrayParameterType::STRING;
        $related=[];
        foreach ($this->db->iterateAssociative($sql,[$ops,$ops],[$type,$type]) as $row) {
            $item=$this->summary($row,$row['target'],$row['incoming'],$details);
            $related[$row['op']][$item['links']['web']]??=$item;
        }
        return array_map('array_values',$related);
    }
}

<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/** Both passes run under the ordinary budget lock. No server-side upload survives the request. */
final readonly class TransactionImport
{
    public function __construct(private Connection $db, private string $zone, private array $viewer, private string $session) {}

    public function run(?UploadedFile $upload, array $p): array
    {
        Problem::check($upload && $upload->isValid() && $upload->getSize()>0 && $upload->getSize()<=BookArchive::MAX_ZIP,
            'Выбери таблицу или архив до 64 МиБ.');
        $sourceZone = Clock::zone($p['sourceZone']??$this->zone)->getName();
        $author = $p['author']??$this->viewer['member'];
        Problem::check(is_string($author) && ($author===$this->viewer['member'] || $this->viewer['admin']),
            'Выбрать другого автора может только администратор бюджета.',403);
        $person = $this->db->fetchAssociative('SELECT name,active FROM book_people WHERE id=? AND assigned_to IS NULL',[$author]);
        Problem::check((bool)$person,'Автор недоступен в этом бюджете.',409);
        $apply = array_key_exists('confirm',$p);
        Problem::check(!isset($p['undo']) && !isset($p['destination']) && ($apply || !isset($p['selected'])),'Проверь режим импорта.');
        Problem::check(strlen($p['options']??'')<=6*1024*1024 && strlen($p['selected']??'')<=1200000,
            'Слишком много параметров импорта. Раздели файл на части.');
        $options = json_decode($p['options']??'{}',true,8,JSON_THROW_ON_ERROR);
        Problem::check(is_array($options) && !array_diff(array_keys($options),['choices','columns','sheet','tagMode'])
            && is_int($options['sheet']??0) && is_array($options['choices']??[]),'Проверь параметры импорта.');
        $book = $this->db->fetchAssociative('SELECT book,generation FROM books');
        $context = [$book,$this->viewer['member'],$this->viewer['access_id'],$this->viewer['admin'],$author,$person,
            $this->zone,$sourceZone,$options,$upload->getClientOriginalName(),hash_file('sha256',$upload->getPathname())];
        $read = new Reports($this->db,$this->zone);
        $token = hash_hmac('sha256',json_encode(['append-v4',$context,$read->version()],JSON_THROW_ON_ERROR),$this->session);
        if ($apply) {
            $request = $p['request']??null;
            $selected = json_decode($p['selected']??'[]',true,4,JSON_THROW_ON_ERROR);
            Problem::check(is_string($request) && preg_match('/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D',$request)
                && is_array($selected) && array_is_list($selected) && count($selected)>0 && count($selected)<=150000
                && array_all($selected,static fn($n)=>is_int($n) && $n>0)
                && count(array_unique($selected,SORT_NUMERIC))===count($selected),'Выбери операции для добавления.');
            $fingerprint = hash('sha256',json_encode(['append',$context,$p['confirm'],$selected],JSON_THROW_ON_ERROR));
            $done = $this->db->fetchAssociative('SELECT fingerprint,result FROM history WHERE request=?',[$request]);
            if ($done) {
                Problem::check(hash_equals($done['fingerprint'],$fingerprint),'Запрос уже выполнен с другими данными.',409);
                return ['applied'=>true,'replayed'=>true]+json_decode($done['result'],true,8,JSON_THROW_ON_ERROR);
            }
            Problem::check(is_string($p['confirm']) && hash_equals($token,$p['confirm']),
                'Файл, настройки или бюджет изменились. Обнови предпросмотр.',409);
        }
        $file = new TransactionFile(TagNotes::mode($options['tagMode']??'link'));
        $file->read($this->db,$upload,$sourceZone,$options['columns']??null,$options['sheet']??0);
        $choices=$options['choices']??[];
        if ($choices && $file->tagMode!=='link') {
            foreach ($file->notes->mentioned as $key=>$_) {
                if (!isset($file->items['t:'.$key])) unset($choices['t:'.$key]);
            }
        }
        $map = new TransactionMap($this->db,$this->zone,$file->items,$choices);
        if ($apply) return $this->save($file,$map,$selected,$author,$request,$fingerprint);

        $duplicates = new ImportDuplicates($this->db,$file,$this->zone,$sourceZone);
        $rows = [];
        $tz = Clock::zone($this->zone);
        foreach ($file->rows() as [$number,$lines,$error,$sample,$wall]) {
            $duplicate = null;
            $ignored = false;
            if (!$error) {
                try {
                    $mapped = $map->operation($lines);
                    // A transfer is one observation for the file, never evidence for either owner's clock.
                    $accounts = array_unique(array_column($lines,'account'));
                    $duplicate = $duplicates->check($mapped,$number,$wall,count($accounts)===1 ? $accounts[0] : null);
                } catch (Problem $e) {
                    $error = $e->getMessage();
                    $ignored = $e->fields['ignored']??false;
                }
            }
            foreach ($lines as &$line) {
                if (!$error && isset($line['mentions'])) $line['note']=$map->note($line)['note'];
                $line['when'] = (new \DateTimeImmutable($line['moment']))->setTimezone($tz)->format('Y-m-d H:i:s');
                unset($line['moment'],$line['zone']);
            }
            unset($line);
            $rows[] = compact('number','lines','error','ignored','duplicate','sample');
            Problem::check(memory_get_usage(true)<345*1024*1024,'Предпросмотр слишком большой. Раздели файл на части.');
        }
        return ['applied'=>false,'confirm'=>$token,'items'=>array_values($map->items),'rows'=>$rows,'author'=>$author,
            'mentioned'=>array_values($file->notes->mentioned),
            'newTags'=>array_column(array_filter($map->proposed,static fn($item)=>$item['kind']==='tag'),'name'),
            'columns'=>$file->columns,'sheets'=>$file->sheets,'format'=>$file->format,'openings'=>$file->openings,
            'zoneHint'=>$duplicates->zoneHint(),'warnings'=>array_values(array_unique($file->warnings))];
    }

    private function save(TransactionFile $file, TransactionMap $map, array $selected, string $author,
                          string $request, string $fingerprint): array
    {
        Problem::check(max($selected)<=$file->count,'Проверь номера выбранных строк.');
        ResourcePolicy::installed()?->operations($this->db,count($selected));
        $wanted = array_fill_keys($selected,true);
        $created = $batch = [];
        $member = $this->viewer['member'];
        $actor = $this->viewer['name'];
        $editor = new Editor($this->db,$this->zone,$member,$actor,$this->session);
        $resolve = function (?string $id) use (&$created,$map,$editor): ?string {
            if ($id===null || !isset($map->proposed[$id])) return $id;
            return $created[$id] ??= $editor->run('add',$map->proposed[$id]+[
                'request'=>$this->db->fetchOne('SELECT gen_random_uuid()'),
            ])['op'];
        };
        foreach ($file->rows() as $i=>[$number,$lines,$error]) {
            if (!isset($wanted[$i])) continue;
            try {
                if ($error) throw new Problem($error);
                $rows = $map->operation($lines);
                $op = 'n'.bin2hex(random_bytes(12));
                if (isset($lines[0]['externalLinks'])) $rows[0]['urls']=$lines[0]['externalLinks'];
                foreach ($rows as $row) {
                    foreach (['account','asset','ref'] as $key) $row[$key]=$resolve($row[$key]);
                    TagNotes::translate($row,$resolve);
                    $batch[] = compact('op','author')+$row;
                }
                if (count($batch)>=500) $this->flush($batch);
            } catch (Problem $e) {
                throw new Problem('Строка '.$number.'. '.$e->getMessage(),$e->getCode());
            }
        }
        if ($batch) $this->flush($batch);
        $result = ['added'=>count($selected),'created'=>count($created)];
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO history(book,op,action,actor,actor_id,reason,result,request,fingerprint)
            VALUES(current_setting('drengi.book'),?,'bulk',?,?,?,?,?,?)
            SQL,['import-'.bin2hex(random_bytes(12)),$actor,$member,'Импорт операций · '.$result['added'],
            json_encode($result,JSON_THROW_ON_ERROR),$request,$fingerprint]);
        Installation::recordActivity($this->db,import:true);
        return ['applied'=>true,'replayed'=>false]+$result;
    }

    private function flush(array &$batch): void
    {
        $this->db->executeStatement(<<<'SQL'
            WITH input AS (
                SELECT * FROM jsonb_to_recordset(CAST(? AS jsonb)) v(op text,wall timestamp,moment timestamptz,zone text,
                    kind text,account text,ref text,asset text,minor bigint,note text,tags text[],author text,mentions jsonb,urls jsonb)
            ), links AS (
                INSERT INTO operation_urls(book,op,urls)
                SELECT current_setting('drengi.book'),op,urls FROM input WHERE urls IS NOT NULL RETURNING op,urls
            ), added AS (
                INSERT INTO entries(book,op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author,mentions)
                SELECT current_setting('drengi.book'),op,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author,mentions
                FROM input
                RETURNING id,op,original,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author,mentions
            ), snapshots AS (
                SELECT op,jsonb_agg(to_jsonb(a)||jsonb_build_object('id',id::text,'minor',minor::text,'when',timezone(?,moment),
                    'tagNames',(SELECT jsonb_object_agg(t.id,t.name) FROM objects t WHERE t.kind='tag' AND t.id=ANY(a.tags))) ORDER BY id) AS lines
                FROM added a GROUP BY op
            )
            INSERT INTO history(book,op,action,actor,actor_id,reason,result,request,fingerprint)
            SELECT current_setting('drengi.book'),op,'create',?,?,'Импорт операций',
                CASE WHEN urls IS NULL THEN lines ELSE jsonb_set(lines,'{0,externalLinks}',urls) END,gen_random_uuid(),''
            FROM snapshots LEFT JOIN links USING(op)
            SQL,[json_encode($batch,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$this->zone,$this->viewer['name'],$this->viewer['member']]);
        $batch = [];
    }
}

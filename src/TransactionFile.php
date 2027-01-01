<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use ZipArchive;

/** One review row is an indivisible operation, possibly with several postings. */
final class TransactionFile
{
    public array $items = [];
    public ?array $columns = null;
    public array $sheets = [];
    public array $warnings = [];
    public string $format = 'Таблица операций';
    public int $openings = 0;
    public int $count = 0;
    public int $first = PHP_INT_MAX;
    public int $last = PHP_INT_MIN;
    public array $walls = [];
    private array $keys = [];
    private int $nextItem=0;
    private \SplTempFileObject $rows;

    public TagNotes $notes;

    public function __construct(public readonly string $tagMode='link')
    {
        $this->notes=new TagNotes([]);
        $this->rows = new \SplTempFileObject(4194304);
    }

    public static function key(string $text): string
    {
        return str_replace('ё','е',mb_convert_case(trim(preg_replace('/\s+/u',' ',$text)),MB_CASE_FOLD,'UTF-8'));
    }

    public function item(string $kind, string $name, array $extra=[], ?string $id=null): string
    {
        $name = trim($name);
        Problem::check($name!=='' && mb_strlen($name)<=512,'Проверь название в справочнике.');
        $key = $kind.':'.match (true) {
            $id!==null=>'id:'.$id,
            $extra['is_default']??false=>'default',
            $kind==='tag'=>'name:'.TagNotes::key($name),
            default=>'name:'.self::key($name),
        };
        if (!isset($this->keys[$key])) {
            Problem::check(count($this->items)<20000,'В файле слишком много элементов справочников.');
            // Toggling comment links changes which tags are present, never the identity of another choice.
            $index = $this->keys[$key] = $kind==='tag' ? 't:'.TagNotes::key($name) : 'i'.$this->nextItem++;
            $this->items[$index] = compact('kind','name')+$extra+['path'=>$name,'uses'=>0];
        }
        $index = $this->keys[$key];
        if (isset($extra['scale'])) $this->items[$index]['scale'] = max($this->items[$index]['scale'],$extra['scale']);
        return $index;
    }

    public function row(string $number, array $lines, ?string $error=null, string $sample=''): void
    {
        Problem::check(++$this->count<=150000,'Больше 150 000 операций. Раздели файл на части.');
        $used = [];
        $wall = null;
        $floating = true;
        foreach ($lines as $index=>$line) {
            $floating = $floating && $line['floating'] && ($wall===null || $wall===$line['wall']);
            $wall = $line['wall'];
            unset($lines[$index]['floating']);
            foreach ([$line['account'],$line['asset'],$line['ref'],...$line['tags']] as $key) {
                if ($key!==null) $used[$key] = true;
            }
            $time = strtotime($line['moment']);
            $this->first = min($this->first,$time);
            $this->last = max($this->last,$time);
        }
        $wall = !$error && $floating && $wall!==null ? strtotime($wall.' UTC') : null;
        if ($wall!==null) $this->walls[$wall] = $wall;
        foreach ($used as $key=>$_) ++$this->items[$key]['uses'];
        $data = json_encode([$number,$lines,$error,$sample,$wall],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
        Problem::check($this->rows->fwrite($data)===strlen($data),'Не удалось подготовить строки импорта.',500);
    }

    public function rows(): \Generator
    {
        $this->rows->rewind();
        for ($i=1;$i<=$this->count;++$i) yield $i=>json_decode($this->rows->fgets(),true,12,JSON_THROW_ON_ERROR);
    }

    public function read(Connection $db, UploadedFile $file, string $zone, ?array $columns=null, int $sheet=0): void
    {
        $path = $file->getPathname();
        $signature = file_get_contents($path,false,null,0,32);
        try {
            if (str_starts_with($signature,"PK\x03\x04")) {
                $zip = new ZipArchive();
                Problem::check($zip->open($path,ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true,'Не удалось открыть ZIP.');
                [$names,$prefix] = BookArchive::inspect($zip);
                if (isset($names['xl/workbook.xml'])) {
                    (new TransactionTable($this,$zone,$columns))->spreadsheet(new TransactionSpreadsheet($zip,$sheet));
                } elseif (isset($names['content.xml'],$names['mimetype'])
                    && $zip->getFromName('mimetype',128)===TransactionOds::MIME) {
                    (new TransactionTable($this,$zone,$columns))->spreadsheet(new TransactionOds($zip,$sheet));
                } elseif ($prefix!==null || (count($names)===1 && self::backup($zip->getFromName(array_key_first($names),32)))) {
                    [$source,,$this->format,$native,,$this->warnings] = (new BookArchive($db))->stage($zip,$zone,operations:true,tagMode:$this->tagMode);
                    $this->notes=$source->notes??$this->notes;
                    $this->archive($db,$native);
                } else {
                    $this->format = 'Таблицы Дребеденег';
                    (new TransactionTable($this,$zone,$columns))->zip($zip,array_keys($names));
                }
                $zip->close();
            } elseif (str_starts_with($signature,"\xd0\xcf\x11\xe0")) {
                throw new Problem('Сохрани книгу Excel без пароля в формате XLSX или CSV.');
            } elseif (self::backup($signature)) {
                $this->format = 'Расширенный формат Дребеденег';
                $source = new BookData($db);
                $source->tagMode=$this->tagMode;
                $stream = fopen($path,'rb');
                try { $this->warnings = DrebedengiBackup::read($stream,$source,$zone,operations:true); }
                finally { fclose($stream); }
                $source->check(false,null);
                $this->notes=$source->notes??$this->notes;
                $this->archive($db,false);
            } else {
                (new TransactionTable($this,$zone,$columns))->table($file->getClientOriginalName(),file_get_contents($path));
            }
        } catch (\Doctrine\DBAL\Exception\DriverException $e) {
            if (in_array(substr($e->getSQLState()??'',0,2),['22','23'],true)) throw new Problem('Проверь данные и связи в файле.');
            throw $e;
        }
        if ($this->notes->warning) $this->warnings[]=$this->notes->warning;
        $this->items = array_filter($this->items,static fn($item)=>$item['uses']>0);
        Problem::check($this->count>0,'В файле нет операций для добавления. Начальные остатки не переносятся.');
    }

    public static function backup(string $signature): bool
    {
        return str_starts_with(ltrim($signature,"\xEF\xBB\xBF \t\n\r"),'[currency]');
    }

    private function archive(Connection $db, bool $native): void
    {
        $objects = $db->fetchAllAssociativeIndexed("SELECT id,name,parent,kind,debt,is_default,description FROM pg_temp.objects WHERE kind<>'author'");
        $ids = $assets = $scales = [];
        foreach ($db->fetchAllAssociative('SELECT id,name,code,crypto,scale,instrument,auto_rate FROM pg_temp.assets ORDER BY id') as $asset) {
            $id = $asset['id'];
            $scales[$id] = $asset['scale'];
            $name = $asset['name'];
            unset($asset['id'],$asset['name']);
            $assets[$id] = $this->item('asset',$name,$asset,$id);
        }
        ksort($objects,SORT_STRING);
        foreach ($objects as $id=>$o) {
            if ($o['kind']==='folder') continue;
            $path = $o['name'];
            for ($next=$o['parent'];$next!==null;$next=$objects[$next]['parent']) {
                Problem::check(strlen($path)<4096,'Слишком глубокая вложенность справочника.');
                $path = $objects[$next]['name'].' / '.$path;
            }
            $ids[$id] = $this->item($o['kind'],$o['name'],['path'=>$path,'debt'=>$o['debt'],'is_default'=>$o['is_default'],'description'=>$o['description']],(string)$id);
        }
        $this->openings = (int)$db->fetchOne("SELECT count(*) FROM pg_temp.entries WHERE kind='opening'");
        $op = null;
        $lines = [];
        $sql = <<<'SQL'
            SELECT op,wall,moment,zone,kind,account,ref,asset,minor::text,note,mentions,array_to_json(tags) AS tags,
                CASE WHEN id=min(id) OVER (PARTITION BY op) THEN urls END AS urls
            FROM pg_temp.entries LEFT JOIN pg_temp.operation_urls USING(op)
            WHERE kind<>'opening' ORDER BY min(id) OVER (PARTITION BY op),id
            SQL;
        foreach ($db->iterateAssociative($sql) as $r) {
            if ($op!==$r['op'] && $lines) {
                $this->row((string)($this->count+1),$lines);
                $lines = [];
            }
            $op = $r['op'];
            if ($r['urls']!==null) $r['externalLinks']=json_decode($r['urls'],true,8,JSON_THROW_ON_ERROR);
            unset($r['op'],$r['urls']);
            $r['floating'] = !$native && $r['zone']!=='archive';
            $r['zone'] = 'archive';
            $r['account'] = $ids[$r['account']];
            $r['ref'] = $r['ref']===null ? null : $ids[$r['ref']];
            $r['tags'] = json_decode($r['tags'],true,8,JSON_THROW_ON_ERROR);
            if ($r['mentions']!==null) $r['mentions']=json_decode($r['mentions'],true,8,JSON_THROW_ON_ERROR);
            TagNotes::translate($r,static fn($id)=>$ids[$id]);
            $r['scale'] = $scales[$r['asset']];
            $r['asset'] = $assets[$r['asset']];
            $lines[] = $r;
            Problem::check(count($lines)<=10000,'В одной операции слишком много позиций.');
        }
        if ($lines) $this->row((string)($this->count+1),$lines);
        // Restore normal name resolution before using Editor, Reports and the live account rules.
        foreach (array_keys(BookData::COLUMNS) as $table) $db->executeStatement("DROP TABLE pg_temp.$table");
        $db->executeStatement('DROP TABLE pg_temp.archive_users');
    }
}

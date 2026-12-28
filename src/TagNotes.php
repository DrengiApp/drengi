<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class TagNotes
{
    private const PATTERN='/\[([^\[\]\r\n]+)\]/u';
    private array $index=[];
    public array $mentioned=[];
    public ?string $warning=null;

    public static function mode(mixed $value): string
    {
        Problem::check(in_array($value,['link','wide','plain'],true),'Выбери обработку тегов в комментариях.');
        return $value;
    }

    public function imported(string $note, array $manual, string $mode, callable $create): array
    {
        if (!str_contains($note,'[')) return self::compose([$note],$manual,[]);
        $parts=self::parts($note,function($name) use($mode,$create) {
            $key=self::key($name);
            $this->mentioned[$key]??=$name;
            Problem::check(count($this->mentioned)<=20000,'Слишком много разных тегов в комментариях.');
            if ($mode!=='link') return null;
            if (!isset($this->index[$key]) && mb_strlen($name)>64) {
                $this->warning='Упоминания длиннее 64 знаков останутся текстом в широких скобках ［…］.';
                return null;
            }
            return $this->resolve($name,$create);
        },$mode==='plain');
        return self::compose($parts,$manual,$this->names);
    }

    public function __construct(public array $names)
    {
        foreach ($names as $id=>$name) $this->index[self::key($name)][]=(string)$id;
    }

    public static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u',' ',$name)));
    }

    public static function valid(string $name): bool
    {
        return self::key($name)!=='' && mb_strlen($name)<=64 && !preg_match('/[\[\]\r\n\x00]/u',$name);
    }

    public static function names(Connection $db): array
    {
        return $db->fetchAllKeyValue("SELECT id,name FROM objects WHERE kind='tag'");
    }

    // Even positions are literal text, odd positions are tag IDs. Never interpret user text as an ID.
    private static function parts(string $note, callable $resolve, bool $plain=false): array
    {
        $parts=[''];
        $start=0;
        preg_match_all(self::PATTERN,$note,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        foreach ($matches as [[$token,$offset],[$raw]]) {
            $name=trim($raw);
            if (self::key($name)==='') continue;
            $parts[array_key_last($parts)].=substr($note,$start,$offset-$start);
            $id=$resolve($name);
            if ($id===null) $parts[array_key_last($parts)].=$plain ? $raw : '［'.$raw.'］';
            else {
                $parts[]=$id;
                $parts[]='';
            }
            $start=$offset+strlen($token);
        }
        $parts[array_key_last($parts)].=substr($note,$start);
        return $parts;
    }

    private function resolve(string $name, callable $create): string
    {
        $key=self::key($name);
        $found=$this->index[$key]??[];
        Problem::check(count($found)<2,'У нескольких тегов имя «'.$name.'». Сначала переименуй один из них.');
        if ($found) return $found[0];
        Problem::check(self::valid($name),'В названии тега может быть до 64 знаков.');
        $id=$create($name);
        $this->names[$id]=$name;
        $this->index[$key]=[$id];
        return $id;
    }

    public function link(string $note, array $manual, callable $create): array
    {
        $parts=self::parts($note,fn($name)=>$this->resolve($name,$create));
        return self::compose($parts,$manual,$this->names);
    }

    public static function compose(array $parts, array $manual, array $names): array
    {
        $manual=array_values(array_unique($manual));
        $tags=$manual;
        $note='';
        foreach ($parts as $i=>$value) {
            if ($i%2===0) $note.=$value;
            else {
                $tags[]=$value;
                $note.='['.$names[$value].']';
            }
        }
        $tags=array_values(array_unique($tags));
        $mentions=count($parts)>1 ? compact('parts','manual') : null;
        return compact('note','tags','mentions');
    }

    public static function manual(array $row): array
    {
        return $row['mentions']['manual']??$row['tags'];
    }

    /** Collapsing a pair must keep annotations added to just one side. */
    public static function joined(array $from, array $to): array
    {
        $notes = array_filter([$from['note'],$to['note']],static fn($s)=>$s!=='');
        return ['note'=>implode("\n",array_unique($notes)),
            'tags'=>array_values(array_unique([...$from['tags'],...$to['tags']]))];
    }

    public static function translate(array &$row, callable $map): void
    {
        $row['tags']=array_map($map,$row['tags']);
        if (isset($row['mentions'])) {
            $row['mentions']['manual']=array_map($map,$row['mentions']['manual']);
            foreach ($row['mentions']['parts'] as $i=>$value) {
                if ($i%2) $row['mentions']['parts'][$i]=$map($value);
            }
        }
    }

    // Used for merging, dropping and translating IDs between books, including repeated mentions.
    public static function remap(array $row, callable $map, array $names, ?callable $removed=null): array
    {
        $manual=[];
        foreach (self::manual($row) as $id) {
            $to=$map($id);
            if ($to!==null) $manual[]=$to;
        }
        $parts=[''];
        foreach ($row['mentions']['parts']??[$row['note']] as $i=>$value) {
            if ($i%2===0) $parts[array_key_last($parts)].=$value;
            elseif (($to=$map($value))!==null) {
                $parts[]=$to;
                $parts[]='';
            } elseif ($removed) $parts[array_key_last($parts)].=$removed($value);
        }
        return self::compose($parts,$manual,$names);
    }

    public static function detach(array $row, array $ids, array $names, bool $bulk): array
    {
        $onlyTags=true;
        $mentioned=false;
        foreach ($row['mentions']['parts']??[] as $i=>$text) {
            if ($i%2===0 && preg_match('/\S/u',$text)) $onlyTags=false;
            if ($i%2 && in_array($text,$ids,true)) $mentioned=true;
        }
        $result=self::remap($row,static fn($id)=>in_array($id,$ids,true)?null:$id,$names,
            $bulk && !$onlyTags ? static fn($id)=>'［'.$names[$id].'］' : null);
        if ($onlyTags && $mentioned) {
            $parts=$result['mentions']['parts']??[''];
            foreach ($parts as $i=>$text) {
                if ($i%2===0) $parts[$i]=$i && $i<count($parts)-1 && $text!==''?' ':'';
            }
            $result=self::compose($parts,self::manual($result),$names);
        }
        return $result;
    }

    // Render current labels even in SQL searches. A rename never edits reconciled entries or history.
    public static function sql(string $schema='public'): string
    {
        return "CASE WHEN mentions IS NULL THEN note ELSE (
            SELECT string_agg(CASE WHEN n%2=0 THEN '['||t.name||']' ELSE fragment END,'' ORDER BY n)
            FROM jsonb_array_elements_text(mentions->'parts') WITH ORDINALITY p(fragment,n)
            LEFT JOIN $schema.objects t ON n%2=0 AND t.kind='tag' AND t.id=p.fragment
        ) END";
    }

    public static function snapshot(array $row, array $names): array
    {
        foreach ($row['tags'] as $id) $row['tagNames'][$id]=$names[$id];
        return $row;
    }
}

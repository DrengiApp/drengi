<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class CatalogTree
{
    // Archive previews use the staged objects table. Keep the names as they were at the time of the edit.
    public static function exceptionTags(Connection $db, mixed $ids): array
    {
        $tags=$ids ? TagNotes::names($db) : [];
        Problem::check(is_array($ids) && array_is_list($ids)
            && array_all($ids,static fn($id)=>is_string($id) && isset($tags[$id]))
            && count(array_unique($ids))===count($ids), 'Проверь теги исключительных операций.');
        return ['ids'=>$ids,'name'=>$ids ? implode(', ',array_map(static fn($id)=>$tags[$id],$ids)) : 'Не выбраны'];
    }

    public static function deleteItem(Connection $db, string $kind, string $id): void
    {
        $count = $kind==='asset' ? $db->executeStatement('DELETE FROM assets WHERE id=?',[$id])
            : $db->executeStatement('DELETE FROM objects WHERE id=? AND kind=? AND NOT is_default',[$id,$kind]);
        Problem::check($count===1,'Элемент не удалён. Обнови справочник.',409);
    }

    public static function removal(Connection $db, array $data): array
    {
        $id = $data['id']??null;
        $kind = $data['kind']??null;
        Problem::check(is_string($id) && $id!=='' && in_array($kind,['account','folder','category','source','tag','asset'],true));
        if ($kind==='asset') {
            $row = $db->fetchAssociative("SELECT name,code,main,(".Reports::HAS_RATES.") AS rated,
                EXISTS(SELECT FROM objects WHERE preferred=assets.id OR assets.id=ANY(allowed)) AS configured
                FROM assets WHERE id=?",[$id]);
            Problem::check((bool)$row,'Валюта не найдена.',404);
            $name = $row['name']===$row['code'] ? $row['name'] : $row['name'].' · '.$row['code'];
            $blocked = match (true) {
                $row['main'] => 'Это основная валюта бюджета.',
                $row['configured'] => 'Валюта выбрана в настройках счёта.',
                $row['rated'] => 'У валюты есть ручные курсы или привязки.',
                default => null,
            };
        } else {
            $row = $db->fetchAssociative('SELECT name,is_default FROM objects WHERE id=? AND kind=?',[$id,$kind]);
            Problem::check((bool)$row,'Элемент справочника не найден.',404);
            $name = $row['name'];
            $blocked = match (true) {
                $row['is_default'] => 'Служебную статью нельзя удалить.',
                (bool)$db->fetchOne('SELECT 1 FROM objects WHERE parent=?',[$id]) => 'Есть вложенные элементы.',
                (bool)$db->fetchOne('SELECT 1 FROM books WHERE fee_category=?',[$id]) => 'Это категория комиссии бюджета.',
                $kind==='tag' && $db->fetchOne('SELECT 1 FROM books WHERE ?=ANY(exception_tags)',[$id]) =>
                    'Сначала убери тег из исключительных операций в свойствах бюджета.',
                default => null,
            };
        }
        if (!$blocked && $kind!=='folder') {
            // Old lines must still resolve after a correction or cancellation. Catalog edits don't count.
            $field = match ($kind) {
                'category','source' => 'ref',
                'tag' => 'tags',
                default => $kind,
            };
            $where = $field==='tags' ? '?=ANY(tags)' : "$field=?";
            $line = json_encode([[$field=>$field==='tags'?[$id]:$id]],JSON_THROW_ON_ERROR);
            if ($db->fetchOne("SELECT 1 FROM entries WHERE $where",[$id])) {
                $blocked = 'Используется в операциях.';
            } elseif ($db->fetchOne("SELECT 1 FROM history WHERE action IN ('create','edit','void')
                AND (prior @> CAST(? AS jsonb) OR result @> CAST(? AS jsonb))",[$line,$line])) {
                $blocked = 'Есть в истории операций.';
            }
        }
        return compact('name','blocked');
    }

    public static function available(Connection $db, string $kind, string $name, ?string $parent,
        bool $debt, bool $excluded, ?string $id=null): void
    {
        if ($kind==='tag') {
            Problem::check(TagNotes::valid($name),'Название тега должно быть в одну строку без квадратных скобок.');
            $names=TagNotes::names($db);
            unset($names[$id]);
            Problem::check(!in_array(TagNotes::key($name),array_map(TagNotes::key(...),$names),true),
                'Тег с таким названием уже есть в бюджете. Проверь также скрытые теги.');
            return;
        }
        Problem::check(!$db->fetchOne('SELECT 1 FROM objects WHERE kind=? AND lower(name)=lower(?)
            AND parent IS NOT DISTINCT FROM CAST(? AS text) AND debt=? AND excluded=? AND id IS DISTINCT FROM CAST(? AS text)',
            [$kind,$name,$parent,(int)$debt,(int)$excluded,$id]), 'Такое название уже есть в этой группе.');
    }

    public static function description(mixed $value): string
    {
        Problem::check(is_string($value) && mb_strlen($value)<=10000 && !str_contains($value,"\0"),
            'Описание должно быть текстом до 10 000 символов.');
        return $value;
    }

    public static function name(mixed $value, ?string $current=null): string
    {
        if ($current!==null && $value===$current) return $current; // Imported names may exceed the limit for new names.
        Problem::check(is_string($value) && mb_strlen($value)<=64 && !str_contains($value,"\0"),'Проверь длину текста.');
        Problem::check(trim($value)!=='','Введи название.');
        return trim($value);
    }

    public static function edit(Connection $db, array $data): array
    {
        $id = $data['object'];
        Problem::check(is_string($id) && !isset($data['account']));
        $before = $db->fetchAssociative("SELECT id,kind,name,description,parent,icon,debt,excluded,hidden,is_default FROM objects
            WHERE id=? AND kind IN ('folder','category','source','tag')",[$id]);
        Problem::check((bool)$before, 'Элемент справочника не найден.');
        $name = self::name($data['name']??'',$before['name']);
        Problem::check(!array_key_exists('description',$data) || $before['kind']==='folder','Описание доступно только для счёта или папки.');
        $description = self::description(($data+$before)['description']);
        Problem::check(!isset($data['debt']) && !isset($data['excluded']), 'Раздел изменять нельзя.');
        ['parent'=>$parent,'icon'=>$icon,'hidden'=>$hidden] = $data+$before;
        Problem::check(is_bool($hidden));
        Problem::check(!$before['is_default'] || (!$hidden && $parent===null),'Служебную статью можно только переименовать.');
        if ($icon!==$before['icon']) {
            Problem::check($before['kind']==='folder','Иконку можно назначить счёту или папке.');
            Icons::check($db,$icon);
        }
        if ($parent!==$before['parent']) {
            self::move($db,$id,$parent,name:$name);
        } elseif ($name!==$before['name']) {
            self::available($db,$before['kind'],$name,$parent,$before['debt'],$before['excluded'],$id);
        }
        $after = array_replace($before,compact('name','description','parent','icon','hidden'));
        Problem::check($after!==$before, 'Нет изменений.');
        $db->executeStatement('UPDATE objects SET name=?,description=?,icon=?,hidden=? WHERE id=?',[$name,$description,$icon,(int)$hidden,$id]);
        return [$before['kind'].'-'.$id,$before,$after];
    }

    private static function place(array $siblings, string $id, ?string $anchor, bool $after): array
    {
        $new = array_values(array_diff($siblings,[$id]));
        $index = $anchor===null ? count($new) : array_search($anchor,$new,true);
        Problem::check($index!==false, 'Соседний элемент не найден.');
        if ($anchor!==null && $after) ++$index;
        array_splice($new,$index,0,[$id]);
        return [$new,$index];
    }

    public static function moveAsset(Connection $db, string $id, ?string $anchor, bool $after): array
    {
        $rows = $db->fetchAllAssociative('SELECT id,name,code,main FROM assets ORDER BY main DESC,position,id');
        $old = array_column($rows,'id');
        $from = array_search($id,$old,true);
        Problem::check($from!==false, 'Валюта не найдена.');
        $item = $rows[$from];
        [$new,$index] = self::place($old,$id,$anchor,$after);
        Problem::check(!$item['main'] && ($index>0 || !$rows[0]['main']), 'Основная валюта всегда первая.');
        Problem::check($old!==$new, 'Положение не изменилось.');
        $db->executeStatement('UPDATE assets a SET position=s.n
            FROM jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY s(id,n)
            WHERE a.id=s.id AND a.position<>s.n', [json_encode($new,JSON_THROW_ON_ERROR)]);
        $name = $item['name']===$item['code'] ? $item['code'] : $item['name'].' · '.$item['code'];
        return ['asset-'.$id,['name'=>$name,'position'=>$from+1],['name'=>$name,'position'=>$index+1]];
    }

    public static function move(Connection $db, string $id, ?string $parent, ?string $anchor=null,
        bool $after=false, ?string $name=null, ?bool $excluded=null): array
    {
        $rows = $db->fetchAllAssociative("SELECT id,name,kind,parent,debt,excluded,hidden,is_default FROM objects
            WHERE kind IN ('account','folder','category','source','tag') ORDER BY is_default DESC,position,id");
        $tree = array_column($rows,null,'id');
        $item = $tree[$id] ?? null;
        Problem::check((bool)$item, 'Элемент справочника не найден.');
        Problem::check(!$item['is_default'] && ($anchor===null || $after || !($tree[$anchor]['is_default']??false)),
            'Служебная статья всегда первая.');
        $excluded ??= $item['excluded'];
        Problem::check($excluded===$item['excluded'] || ($item['kind']==='account' && !$item['debt'] && (!$excluded || $parent===null)),
            'В скрытые суммы можно перенести только обычный счёт.');
        $branch = static fn($o) => $o['kind']==='account'?'folder':$o['kind'];
        $kind = $branch($item);
        $same = static fn($row,$section) => $branch($row)===$kind && $row['debt']===$item['debt'] && $row['excluded']===$section;
        $seen = [$id=>true];
        for ($p=$parent; $p!==null; $p=$tree[$p]['parent']) {
            $folder = $tree[$p] ?? null;
            Problem::check($folder && !$folder['is_default'] && $folder['kind']===$kind && $same($folder,$excluded), 'Выбери родителя в том же разделе.');
            Problem::check(!isset($seen[$p]), 'Нельзя переместить элемент внутрь собственной ветки.');
            Problem::check($item['hidden'] || !$folder['hidden'] || $item['parent']===$parent, 'Родитель в архиве.');
            $seen[$p] = true;
        }
        $renamingAccount = $item['kind']==='account' && $name!==null && $name!==$item['name'];
        if (!$renamingAccount && ($parent!==$item['parent'] || $excluded!==$item['excluded'])) {
            self::available($db,$item['kind'],$name??$item['name'],$parent,$item['debt'],$excluded,$id);
        }
        $siblings = static fn($folder,$section) => array_column(array_filter($rows,
            static fn($r) => $r['parent']===$folder && $same($r,$section)), 'id');
        $old = $siblings($item['parent'],$item['excluded']);
        [$new,$index] = self::place($siblings($parent,$excluded),$id,$anchor,$after);
        Problem::check($old!==$new || $parent!==$item['parent'] || $excluded!==$item['excluded'], 'Положение не изменилось.');
        // Only the moved row may switch sections, and only via account settings.
        if ($excluded!==$item['excluded']) $db->executeStatement('UPDATE objects SET excluded=? WHERE id=?',[(int)$excluded,$id]);
        $db->executeStatement('UPDATE objects o SET parent=?,position=s.n
            FROM jsonb_array_elements_text(CAST(? AS jsonb)) WITH ORDINALITY s(id,n)
            WHERE o.id=s.id AND NOT o.is_default AND (o.position<>s.n OR o.parent IS DISTINCT FROM CAST(? AS text))',
            [$parent,json_encode($new,JSON_THROW_ON_ERROR),$parent]);
        $snapshot = static fn($folder,$position,$section) => ['name'=>$item['name'],'parent'=>$folder,
            'position'=>$position+1,'excluded'=>$section,'debt'=>$item['debt']];
        return [$item['kind'].'-'.$id,$snapshot($item['parent'],array_search($id,$old,true),$item['excluded']),$snapshot($parent,$index,$excluded)];
    }
}

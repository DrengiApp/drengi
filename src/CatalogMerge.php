<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Non-posting references must move in the same transaction as the ledger. */
final readonly class CatalogMerge
{
    public function __construct(private Connection $db) {}

    public function item(string $kind, string $id): array
    {
        $row = $kind==='asset'
            ? $this->db->fetchAssociative('SELECT id,name,code,crypto,scale,main,hidden,instrument FROM assets WHERE id=?',[$id])
            : $this->db->fetchAssociative('SELECT id,name,debt,excluded,parent,hidden,icon,through,is_default FROM objects WHERE kind=? AND id=?',[$kind,$id]);
        Problem::check((bool)$row,'Элемент справочника не найден. Обнови страницу.',409);
        return $row+compact('kind');
    }

    public function links(array $from, array $to, bool $apply): array
    {
        $id=$from['id'];
        $target=$to['id'];
        Problem::check($id!==$target,'Выбери два разных элемента.');
        if ($from['kind']==='asset') return $this->currencies($from,$to,$apply);
        $db=$this->db;
        Problem::check(!$from['is_default'],'Нельзя заменить служебную статью.');
        if ($from['kind']==='tag') {
            Problem::check(!$db->fetchOne('SELECT 1 FROM books WHERE ?=ANY(exception_tags) OR ?=ANY(exception_tags)',[$id,$target]),
                'Перед объединением убери выбранные теги из исключительных операций в свойствах бюджета.');
        }
        Problem::check($from['debt']===$to['debt'] && ($from['kind']!=='folder'||$from['excluded']===$to['excluded']),
            'Выбери элемент того же раздела.');
        Problem::check(!$db->fetchOne('WITH RECURSIVE branch AS (
            SELECT id FROM objects WHERE parent=? UNION SELECT o.id FROM objects o JOIN branch b ON o.parent=b.id)
            SELECT 1 FROM branch WHERE id=?',[$id,$target]),'Нельзя объединить с вложенным элементом.');
        $children=$db->fetchAllAssociative('SELECT name,kind,debt,excluded FROM objects WHERE parent=?',[$id]);
        Problem::check(!$children || !$to['is_default'],'У служебной статьи не может быть вложенных элементов.');
        foreach ($children as $child) {
            CatalogTree::available($db,$child['kind'],$child['name'],$target,$child['debt'],$child['excluded'],$id);
        }
        $fee=(bool)$db->fetchOne('SELECT 1 FROM books WHERE fee_category=?',[$id]);
        if ($fee) {
            Problem::check($db->fetchOne('SELECT public.book_admin()'),'Настройки комиссии может менять только администратор бюджета.',403);
        }
        if ($apply) {
            // Neither party agreed to disclose the other account's history through the surviving link.
            if ($from['kind']==='account' && $from['debt']) {
                $db->executeStatement('DELETE FROM debt_links WHERE account IN (?,?)',[$id,$target]);
            }
            if ($fee) $db->executeStatement('UPDATE books SET fee_category=? WHERE fee_category=?',[$target,$id]);
            if ($children) $db->executeStatement('WITH moved AS (
                SELECT id,row_number() OVER(ORDER BY position,id) AS n FROM objects WHERE parent=?)
                UPDATE objects o SET parent=?,position=(SELECT coalesce(max(position),0) FROM objects WHERE parent=?)+m.n
                FROM moved m WHERE o.id=m.id',[$id,$target,$target]);
        }
        return ['children'=>count($children),'fee'=>(int)$fee];
    }

    private function currencies(array $from, array $to, bool $apply): array
    {
        $db=$this->db;
        $id=$from['id'];
        $target=$to['id'];
        Problem::check(!$from['main'],'Сначала выбери другую основную валюту бюджета.');
        Problem::check($from['crypto']===$to['crypto'] && (!$from['instrument'] || !$to['instrument'] ||
            $from['instrument']===$to['instrument']), 'У валют разные инструменты. Проверь, что это одна валюта.');
        Problem::check($to['instrument']!=='iso:EUR' || !$db->fetchOne('SELECT 1 FROM manual_rates WHERE asset=?
            UNION ALL SELECT 1 FROM rate_rules WHERE asset=?',[$id,$id]),
            'У основной единицы курсов EUR не должно быть ручных цен и правил оценки.');
        $conflict=$db->fetchOne("SELECT to_char(a.day,'DD.MM.YYYY') FROM manual_rates a JOIN manual_rates b USING(day)
            WHERE a.asset=? AND b.asset=? AND a.eur<>b.eur ORDER BY a.day LIMIT 1",[$id,$target]);
        Problem::check(!$conflict,"Разные ручные курсы на $conflict. Сначала согласуй их в настройках валют.");
        $rules=[];
        $affected=0;
        foreach ($db->iterateAssociative('SELECT asset,day,method,anchor,trim_scale(factor)::text factor FROM rate_rules ORDER BY day') as $r) {
            if ($r['asset']===$id || $r['anchor']===$id) ++$affected;
            if ($r['asset']===$id) {
                Problem::check($r['method']!=='bank' || $to['instrument'],
                    'У выбранной валюты нет курса центрального банка. Оставь валюту с этим курсом.');
                $r['asset']=$target;
            }
            if ($r['anchor']===$id) $r['anchor']=$target;
            $key=$r['asset'].'/'.$r['day'];
            Problem::check(!isset($rules[$key]) || $rules[$key]===$r,'Разные правила курса на '.$r['day'].'.');
            $rules[$key]=$r;
        }
        if ($affected) (new RateRules($db))->checkLinks($rules);
        $prices=$db->fetchOne('SELECT count(*) FROM manual_rates WHERE asset=?',[$id]);
        $accounts=$db->fetchOne('SELECT count(*) FROM objects WHERE preferred=? OR ?=ANY(allowed)',[$id,$id]);
        if ($apply) {
            foreach (['manual_rates','rate_rules'] as $table) {
                // Equal duplicates were checked above. Keep only the target's copy for those days.
                $db->executeStatement("DELETE FROM $table WHERE asset=? AND day IN (SELECT day FROM $table WHERE asset=?)",[$id,$target]);
                $db->executeStatement("UPDATE $table SET asset=? WHERE asset=?",[$target,$id]);
            }
            $db->executeStatement('UPDATE rate_rules SET anchor=? WHERE anchor=?',[$target,$id]);
            $db->executeStatement('UPDATE objects SET preferred=CASE WHEN preferred=:old THEN :new ELSE preferred END,
                allowed=ARRAY(SELECT v FROM unnest(array_replace(allowed,:old,:new)) WITH ORDINALITY t(v,n)
                    GROUP BY v ORDER BY min(n)) WHERE preferred=:old OR :old=ANY(allowed)',['old'=>$id,'new'=>$target]);
        }
        return ['prices'=>$prices,'rules'=>$affected,'accounts'=>$accounts];
    }
}

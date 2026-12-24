<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class DefaultArticles
{
    public const NAMES = ['category'=>'Без категории','source'=>'Без источника'];
    private const IDS = ['category'=>'uncategorized','source'=>'unsourced'];

    public static function id(Connection $db, string $kind): string
    {
        $id = $db->fetchOne('SELECT id FROM objects WHERE kind=? AND is_default',[$kind]);
        Problem::check(is_string($id),'В бюджете нет служебной статьи.',409);
        return $id;
    }

    // Only during creation or in the temporary import tables. Preview and apply must agree on IDs.
    public static function install(Connection $db, bool $archive=false): array
    {
        $defaults = $db->fetchAllKeyValue("SELECT kind,id FROM objects WHERE book=current_setting('drengi.book') AND is_default");
        if ($archive && !isset($defaults['category'])) {
            $candidates = $db->fetchFirstColumn(<<<'SQL'
                SELECT o.id FROM pg_temp.objects o
                JOIN pg_temp.book_sources s ON s.section='objects' AND s.key=o.id
                WHERE o.kind='category' AND btrim(o.name)=? AND o.parent IS NULL
                    AND NOT o.hidden AND NOT o.debt AND NOT o.excluded
                    AND NOT EXISTS (SELECT FROM pg_temp.objects child WHERE child.parent=o.id)
                LIMIT 2
                SQL,[self::NAMES['category']]);
            if (count($candidates)===1) {
                $defaults['category']=$candidates[0];
                $db->executeStatement('UPDATE pg_temp.objects SET is_default=true WHERE id=?',$candidates);
            }
        }
        $missing = array_diff_key(self::NAMES,$defaults);
        $taken = $archive && $missing ? array_flip($db->fetchFirstColumn('SELECT id FROM pg_temp.objects')) : [];
        foreach ($missing as $kind=>$label) {
            $id=self::IDS[$kind];
            $name=$label;
            if ($archive) {
                for ($i=1;isset($taken[$id]);++$i) $id=self::IDS[$kind].'_'.$i;
                $names=array_flip($db->fetchFirstColumn('SELECT lower(name) FROM objects WHERE kind=? AND parent IS NULL',[$kind]));
                for ($i=1;isset($names[mb_strtolower($name)]);++$i) $name=$label.($i===1?' (по умолчанию)':" ($i)");
            }
            $db->executeStatement("INSERT INTO objects(book,id,kind,name,is_default)
                VALUES(current_setting('drengi.book'),?,?,?,true)",[$id,$kind,$name]);
            $defaults[$kind]=$id;
        }
        return $defaults;
    }
}

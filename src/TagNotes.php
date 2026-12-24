<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class TagNotes
{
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
}

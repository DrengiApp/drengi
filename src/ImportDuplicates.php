<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Compare complete operations. Keep the edges of each five-minute bucket, not every possible pair. */
final class ImportDuplicates
{
    private const SECONDS = 300;
    private array $seen = [];
    private \DateTimeZone $zone;

    public function __construct(Connection $db, TransactionFile $file, string $zone)
    {
        $this->zone = Clock::zone($zone);
        if ($file->first>$file->last) return;
        $sql = <<<'SQL'
            SELECT extract(epoch FROM min(moment))::bigint AS at,
                json_agg(json_build_array(kind,account,asset,minor::text)) AS parts
            FROM entries WHERE op IN (
                SELECT op FROM entries WHERE moment BETWEEN to_timestamp(?) AND to_timestamp(?) AND kind<>'opening'
            ) GROUP BY op
            SQL;
        foreach ($db->iterateAssociative($sql,[$file->first-self::SECONDS,$file->last+self::SECONDS]) as $r) {
            $this->remember(self::key(json_decode($r['parts'],true,8,JSON_THROW_ON_ERROR)),(int)$r['at'],null);
        }
    }

    private static function key(array $parts): string
    {
        sort($parts);
        return hash('xxh128',serialize($parts),true);
    }

    private function remember(string $key, int $time, ?string $number): void
    {
        $bucket = $key.floor($time/self::SECONDS);
        $old = $this->seen[$bucket]??null;
        if (!$old) $this->seen[$bucket] = [$time,$number,$time,$number];
        elseif ($time<$old[0]) $this->seen[$bucket] = [$time,$number,$old[2],$old[3]];
        elseif ($time>$old[2]) $this->seen[$bucket] = [$old[0],$old[1],$time,$number];
    }

    public function check(array $lines, string $number): ?string
    {
        $key = self::key(array_map(static fn($r)=>[$r['kind'],$r['account'],$r['asset'],$r['minor']],$lines));
        $time = min(array_map(static fn($r)=>strtotime($r['moment']),$lines));
        $bucket = floor($time/self::SECONDS);
        foreach ([$bucket,$bucket-1,$bucket+1] as $slot) {
            $edge = $this->seen[$key.$slot]??null;
            if (!$edge) continue;
            $i = $slot<$bucket ? 2 : 0;
            if (abs($edge[$i]-$time)>self::SECONDS) continue;
            if ($edge[$i+1]!==null) return 'В файле · строка '.$edge[$i+1];
            return 'В бюджете · '.(new \DateTimeImmutable('@'.$edge[$i]))->setTimezone($this->zone)->format('d.m.Y H:i:s');
        }
        $this->remember($key,$time,$number);
        return null;
    }
}

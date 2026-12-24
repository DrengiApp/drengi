<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Compare complete operations against the budget and earlier rows of the file separately. */
final class ImportDuplicates
{
    private const SECONDS = 300;
    private array $budget = [];
    private array $seen = [];
    private \DateTimeZone $zone;
    private ?ImportZones $zones = null;

    public function __construct(Connection $db, private TransactionFile $file, string $zone, private string $sourceZone)
    {
        $this->zone = Clock::zone($zone);
        if ($file->first>$file->last) return;
        $sql = <<<'SQL'
            SELECT extract(epoch FROM min(moment))::bigint AS at,
                CASE WHEN count(*)>1 AND bool_and(kind='expense') AND count(DISTINCT (account,asset))=1
                    AND EXISTS(SELECT FROM receipts r WHERE r.op=entries.op)
                    THEN sum(minor)::text END AS receipt,
                json_agg(json_build_array(kind,account,asset,minor::text)) AS parts
            FROM entries WHERE op IN (
                SELECT op FROM entries WHERE moment BETWEEN to_timestamp(?) AND to_timestamp(?) AND kind<>'opening'
            ) GROUP BY op ORDER BY at
            SQL;
        $first = $file->walls ? min($file->first,min($file->walls)-86400) : $file->first;
        $last = $file->walls ? max($file->last,max($file->walls)+86400) : $file->last;
        foreach ($db->iterateAssociative($sql,[$first-self::SECONDS,$last+self::SECONDS]) as $r) {
            $parts = json_decode($r['parts'],true,8,JSON_THROW_ON_ERROR);
            $this->budget[self::key($parts)][] = (int)$r['at'];
            if ($r['receipt']!==null) {
                $parts[0][3] = $r['receipt'];
                $this->budget[self::key([$parts[0]])][] = (int)$r['at'];
            }
        }
    }

    private static function key(array $parts): string
    {
        sort($parts);
        return hash('xxh128',serialize($parts),true);
    }

    /** Index of the first timestamp at or after the given time, or count($times). */
    public static function lowerBound(array $times, int $time): int
    {
        $lo = 0;
        $hi = count($times);
        while ($lo<$hi) {
            $mid = ($lo+$hi)>>1;
            if ($times[$mid]<$time) $lo = $mid+1;
            else $hi = $mid;
        }
        return $lo;
    }

    private static function nearest(array $times, int $time): ?int
    {
        $i = self::lowerBound($times,$time);
        if ($i && (!isset($times[$i]) || $time-$times[$i-1]<=$times[$i]-$time)) --$i;
        return abs($times[$i]-$time)<=self::SECONDS ? $times[$i] : null;
    }

    public function check(array $lines, string $number, ?int $wall, ?string $account): ?string
    {
        $key = self::key(array_map(static fn($r)=>[$r['kind'],$r['account'],$r['asset'],$r['minor']],$lines));
        $time = min(array_map(static fn($r)=>strtotime($r['moment']),$lines));
        if ($times = $this->budget[$key]??null) {
            if ($wall!==null) {
                $this->zones ??= new ImportZones($this->sourceZone,$this->zone->getName(),$this->file->walls);
                foreach ($this->zones->offsets as $offset) {
                    $at = self::nearest($times,$wall-$offset);
                    if ($at!==null) $this->zones->match($key,$at,$wall,$offset,$account);
                }
            }
            $at = self::nearest($times,$time);
            if ($at!==null) return 'В бюджете · '.(new \DateTimeImmutable('@'.$at))->setTimezone($this->zone)->format('d.m.Y H:i:s');
        }

        // Only the first unmatched file row in a five-minute bucket can be a new reference.
        $bucket = (int)floor($time/self::SECONDS);
        foreach ([$bucket,$bucket-1,$bucket+1] as $slot) {
            $row = $this->seen[$key.$slot]??null;
            if ($row && abs($row[0]-$time)<=self::SECONDS) return 'В файле · строка '.$row[1];
        }
        $this->seen[$key.$bucket] = [$time,$number];
        return null;
    }

    public function zoneHint(): ?array
    {
        return $this->zones?->hint();
    }
}

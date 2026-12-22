<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class Rates
{
    public static function today(Connection $db,string $zone): string
    {
        $tz=$db->quote(Clock::zone($zone)->getName());
        return "timezone($tz,now())::date";
    }

    // Apply the policy for the valuation day, including to every link in a peg.
    private static function node(string $id): string
    {
        return <<<SQL
            SELECT a.id,a.scale,a.instrument,coalesce(r.method,CASE WHEN a.auto_rate THEN 'market' ELSE 'manual' END) method,
                   r.anchor,r.factor,u.eur,u.day AS manual_day
            FROM assets a
            LEFT JOIN LATERAL (
                SELECT * FROM rate_rules WHERE asset=a.id AND day<=k.day ORDER BY day DESC LIMIT 1
            ) r ON true
            LEFT JOIN LATERAL (
                SELECT eur,day FROM manual_rates WHERE asset=a.id AND day<=k.day
                  AND day>=CASE WHEN coalesce(r.method='manual',NOT a.auto_rate) THEN coalesce(r.day,date '1900-01-01') ELSE k.day END
                  ORDER BY day DESC LIMIT 1
            ) u ON r.method IS DISTINCT FROM 'none'
            WHERE a.id=$id
            SQL;
    }

    private static function price(string $today): string
    {
        return <<<SQL
            SELECT a.eur n,1::numeric d,a.manual_day asof,'manual'::text AS source,NULL::timestamptz observed
            WHERE a.eur IS NOT NULL
            UNION ALL
            SELECT m.n,m.d*i.divisor,CASE WHEN m.source='base' THEN k.day ELSE m.day END,
                   CASE WHEN a.method='bank' THEN i.bank WHEN i.divisor<>1 THEN 'gold'
                        WHEN i.series='EUR' AND i.id<>'iso:EUR' THEN 'peg' ELSE m.source END,
                   m.observed
            FROM instruments i CROSS JOIN LATERAL (
              SELECT CASE WHEN a.method='bank' THEN i.bank||':'||i.series ELSE i.series END AS series,
                  CASE WHEN i.series='EUR' THEN date '1900-01-01'
                       WHEN i.series='BGN' AND k.day>=date '2026-01-01' THEN date '2026-01-01' ELSE k.day END AS price_day
            ) feed CROSS JOIN LATERAL (
              (SELECT n,d,k.day,source,observed,0 AS priority FROM live_rates
                WHERE code=feed.series AND k.day=$today AND observed BETWEEN now()-interval '24 hours' AND now()
                  AND (observed AT TIME ZONE 'UTC')::date=(now() AT TIME ZONE 'UTC')::date)
              UNION ALL
              (SELECT n,d,day,source,NULL::timestamptz,1 FROM market_rates
                WHERE code=feed.series AND day BETWEEN feed.price_day-7 AND feed.price_day
                  AND (source<>'crypto' OR day>=k.day-1)
                ORDER BY day DESC LIMIT 1)
              ORDER BY priority LIMIT 1
            ) m
            WHERE i.id=a.instrument AND a.method IN ('market','bank') AND a.eur IS NULL AND (i.since IS NULL OR i.since<=k.day)
            SQL;
    }

    private static function quotes(Connection $db,string $zone): string
    {
        // Disable JIT for this transaction: planning dominates even a multi-year report.
        $db->executeStatement('SET LOCAL jit=off');
        $start=self::node('k.asset');
        $next=self::node('k.anchor');
        $counter=self::node('b.asset');
        $price=self::price(self::today($db,$zone));
        $stamp="timezone(".$db->quote($zone).",s.moment)";
        return <<<SQL
            WITH RECURSIVE path AS (
                SELECT k.day,k.asset,a.scale AS origin_scale,a.*,1::numeric AS multiplier,0 depth
                FROM keys k CROSS JOIN LATERAL ($start) a
                UNION ALL
                SELECT k.day,k.asset,k.origin_scale,a.*,k.multiplier*k.factor,k.depth+1
                FROM path k CROSS JOIN LATERAL ($next) a
                WHERE k.method='peg' AND k.eur IS NULL AND k.depth<16
            )
            SELECT k.day,k.asset,k.origin_scale AS scale,
                coalesce(p.n,x.euros)*k.multiplier AS n,coalesce(p.d,x.units) AS d,
                coalesce(p.asof,x.day) AS asof,p.observed,
                CASE WHEN x.euros IS NOT NULL THEN 'trade' WHEN k.depth>0 THEN 'peg' ELSE p.source END AS source
            FROM path k
            LEFT JOIN LATERAL (SELECT v.* FROM (SELECT k.*) a CROSS JOIN LATERAL ($price) v) p ON true
            LEFT JOIN LATERAL (
                SELECT k.day,sum(abs(b.minor::numeric))*power(10::numeric,k.scale)*c.n euros,
                    sum(abs(s.minor::numeric))*power(10::numeric,a.scale)*c.d units
                FROM entries s JOIN entries b ON b.op=s.op AND b.kind=s.kind AND b.asset<>s.asset
                CROSS JOIN LATERAL ($counter) a
                CROSS JOIN LATERAL ($price) c
                WHERE k.method='market' AND p.n IS NULL AND s.asset=k.id
                  AND s.kind IN ('exchange','transfer') AND $stamp>=k.day AND $stamp<k.day+1
                GROUP BY a.id,a.instrument,a.scale,c.n,c.d
                ORDER BY (a.instrument='iso:EUR') DESC,count(*) DESC,a.id LIMIT 1
            ) x ON true
            WHERE k.method<>'peg' OR k.eur IS NOT NULL
            SQL;
    }

    public static function at(Connection $db,string $day,string $zone='UTC'): array
    {
        Clock::day($day);
        // Peg multipliers can require more than the original 24 places. Keep integer ratios on the wire.
        return $db->fetchAllAssociativeIndexed("WITH keys AS (SELECT id asset, ?::date AS day FROM assets),
            q AS (".self::quotes($db,$zone).")
            SELECT asset,asof,source,to_json(observed)#>>'{}' AS observed,
                trim_scale(n*f)::text n,trim_scale(d*f)::text d
            FROM q CROSS JOIN LATERAL (SELECT power(10::numeric,greatest(24,scale(n),scale(d))) f) scale
            WHERE n IS NOT NULL",[$day]);
    }

    public static function history(Connection $db,string $zone,array $q): array
    {
        $start=Clock::day($q['from']??'');
        $end=Clock::day($q['to']??'');
        Problem::check($end>=$start && $start->diff($end)->days<=3660,'Выбери период до десяти лет.');
        $asset=$q['asset']??'';
        $target=$q['target']??$asset;
        foreach ([$asset,$target] as $id) self::target($db,$id);
        $sql=<<<'SQL'
            WITH days AS (SELECT CAST(:start AS date)+i AS day FROM generate_series(0,:span) i),
            keys AS (SELECT day,id asset FROM days CROSS JOIN assets WHERE id IN (:asset,:target)),
            q AS (
            SQL.self::quotes($db,$zone).<<<'SQL'
            ), pairs AS (
                SELECT s.day,s.asof,s.source,s.observed,t.asof AS target_day,t.source AS target_source,
                  CASE WHEN s.asset=t.asset THEN 1 ELSE s.n*t.d END n,
                  CASE WHEN s.asset=t.asset THEN 1 ELSE s.d*t.n END d
                FROM q s JOIN q t ON t.day=s.day WHERE s.asset=:asset AND t.asset=:target
            )
            SELECT day,asof,source,observed,target_day,target_source,
                trim_scale(n*f)::text n,trim_scale(d*f)::text d
            FROM pairs CROSS JOIN LATERAL (SELECT power(10::numeric,greatest(scale(n),scale(d))) f) scale ORDER BY day
            SQL;
        return $db->fetchAllAssociative($sql,['asset'=>$asset,'target'=>$target,'start'=>$q['from'],'span'=>$start->diff($end)->days]);
    }

    public static function target(Connection $db,string $target): void
    {
        Problem::check((bool)$db->fetchOne('SELECT 1 FROM assets WHERE id=?',[$target]),'Выбери валюту итога.');
    }

    // All consumers supply a set of rows (day, asset, minor, ...). Only quote_day changes with the mode.
    public static function valued(Connection $db,string $zone,string $mode,string $rows): string
    {
        Problem::check(in_array($mode,['historical','current'],true),'Выбери способ пересчёта.');
        $date=$mode==='current'?self::today($db,$zone):'day';
        return <<<SQL
            WITH rows AS MATERIALIZED (SELECT original.*,$date AS quote_day FROM ($rows) original),
            keys AS (SELECT quote_day AS day,asset FROM rows UNION SELECT quote_day,CAST(:target AS text) FROM rows),
            q AS MATERIALIZED (
            SQL.self::quotes($db,$zone).<<<'SQL'
            ), amounts AS (
              SELECT r.*,s.source,t.source AS target_source,
                     r.minor*s.n*t.d*power(10::numeric,t.scale) AS num,
                     s.d*t.n*power(10::numeric,s.scale) AS den,
                     CASE WHEN s.n IS NULL THEN r.asset ELSE t.asset END AS missing_asset
              FROM rows r JOIN q s ON s.asset=r.asset AND s.day=r.quote_day
                          JOIN q t ON t.day=r.quote_day AND t.asset=:target
            ), valued AS MATERIALIZED (
              SELECT *, CASE WHEN asset=:target OR minor=0 THEN minor
                      ELSE sign(num)*div(2*abs(num)+den,2*den) END AS converted
              FROM amounts
            )
            SQL;
    }

    public static function report(Connection $db,string $where,array $params,string $zone,int $step,string $target,string $mode): array
    {
        self::target($db,$target);
        $local="timezone(".$db->quote($zone).",moment)";
        $params['target']=$target;
        $rows="SELECT op,kind,account,ref,asset,minor,($local)::date AS day FROM entries WHERE $where";
        $sql=self::valued($db,$zone,$mode,$rows).<<<'SQL'
            , neutral AS (
              -- Both sides of an internal transfer cancel even without a price. A single filtered side does not.
              SELECT op,day,asset,kind FROM valued WHERE kind='transfer' AND converted IS NULL
              GROUP BY op,day,asset,kind HAVING sum(minor)=0
            )
            SELECT kind,left(day::text,:step) AS period,ref,account,
                trim_scale(sum(converted))::text AS minor,count(*) AS n,
                CASE WHEN converted IS NULL THEN missing_asset END AS missing,
                bool_or(asset<>:target AND (source='trade' OR target_source='trade')) AS trade,
                min(quote_day) AS first,max(quote_day) AS last
            FROM valued LEFT JOIN neutral z USING(op,day,asset,kind) WHERE z.op IS NULL
            GROUP BY 1,2,3,4,7 ORDER BY 2
            SQL;
        $groups=$missing=[];
        $trade=false;
        foreach ($db->iterateAssociative($sql,$params+['step'=>$step]) as $row) {
            if ($row['missing']!==null) {
                $id=$row['missing'];
                $m=$missing[$id]??$row;
                $missing[$id]=['asset'=>$id,'n'=>($missing[$id]['n']??0)+$row['n'],
                    'first'=>min($m['first'],$row['first']),'last'=>max($m['last'],$row['last'])];
                continue;
            }
            $trade=$trade||$row['trade'];
            unset($row['trade'],$row['missing'],$row['first'],$row['last']);
            $groups[]=$row;
        }
        return ['groups'=>$groups,'missing'=>array_values($missing),'trade'=>$trade,'target'=>$target,'mode'=>$mode];
    }
}

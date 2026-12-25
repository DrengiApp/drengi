<?php
declare(strict_types=1);

namespace Drengi;

use DateTimeImmutable as Date;
use DateTimeZone as Zone;

/** Journal periods and the clock recorded on each posting are independent of the viewer. */
final class TimeFilter
{
    public const FIELDS = ['timeBasis','fromAt','beforeAt','recordedZone','recordedOffset'];
    public const NAME = "CASE WHEN zone='archive' OR left(zone,1) IN ('+','-') THEN 'unnamed' ELSE zone END";
    public const OFFSET = "extract(epoch FROM wall - (moment AT TIME ZONE 'UTC'))::bigint";

    public static function stamp(string $text, bool $instant): string
    {
        $pattern = $instant ? '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))$/D'
            : '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/D';
        Problem::check(preg_match($pattern,$text)===1,$instant
            ? 'Укажи момент с секундами и смещением или Z.' : 'Укажи дату и время с секундами без смещения.');
        $wall = str_replace('T',' ',substr($text,0,19));
        $d = Date::createFromFormat('!'.Clock::FORMAT,$wall,new Zone('UTC'));
        Problem::check($d && $d->format(Clock::FORMAT)===$wall && $wall>='1899-12-31' && $wall<'2101-01-02',
            'Проверь дату и время.');
        return $instant ? Clock::utc($text) : $wall;
    }

    /** Both bounds are required. Adjacent ranges share one boundary and no payments. */
    public static function period(array $q,string $zone): array
    {
        if (!isset($q['timeBasis']) && !isset($q['fromAt']) && !isset($q['beforeAt'])) {
            return ['moment',...Clock::range($q['from']??'',$q['to']??'',$zone)];
        }
        $basis=$q['timeBasis']??null;
        Problem::check(in_array($basis,['instant','wall'],true) && !isset($q['after'])
            && is_string($q['fromAt']??null) && is_string($q['beforeAt']??null),
            'Укажи способ отбора и обе точные границы периода.');
        $first=self::stamp($q['fromAt'],$basis==='instant');
        $stop=self::stamp($q['beforeAt'],$basis==='instant');
        Problem::check($stop>$first,'Конец периода должен быть позже начала.');
        return [$basis==='instant'?'moment':'wall',$first,$stop];
    }

    public static function offset(int $seconds): string
    {
        $n=abs($seconds);
        return ($seconds<0?'-':'+').sprintf('%02d:%02d',intdiv($n,3600),intdiv($n%3600,60))
            .($n%60?sprintf(':%02d',$n%60):'');
    }

    public static function seconds(string $value): int
    {
        Problem::check(preg_match('/^([+-])(\d\d):([0-5]\d)(?::([0-5]\d))?$/D',$value,$m)===1,
            'Смещение от UTC укажи со знаком, например +02:00.');
        $n=(int)$m[2]*3600+(int)$m[3]*60+(int)($m[4]??0);
        Problem::check($n<=14*3600,'Смещение от UTC за пределами 14 часов.');
        return $m[1]==='-'?-$n:$n;
    }

    public static function details(array $row): array
    {
        $zone=$row['zone'];
        $seconds=strtotime($row['wall'].' UTC')-strtotime($row['moment']);
        return ['wall'=>str_replace(' ','T',$row['wall']),
            'recordedZone'=>$zone==='archive'||str_starts_with($zone,'+')||str_starts_with($zone,'-')?null:$zone,
            'recordedOffset'=>abs($seconds)<=50400?self::offset($seconds):null,'calculatedOffset'=>$zone==='archive'];
    }

    public static function conditions(array $q,array &$parts,array &$params): void
    {
        foreach (['recordedZone'=>self::NAME,'recordedOffset'=>self::OFFSET] as $field=>$expr) {
            if (!isset($q[$field])) continue;
            Problem::check(is_string($q[$field]) && strlen($q[$field])<=4096,'Проверь фильтр времени.');
            $values=explode(',',$q[$field]);
            Problem::check(count($values)<=100,'Выбери до 100 значений одного фильтра.');
            $keys=[];
            $archive=false;
            foreach ($values as $i=>$value) {
                if ($field==='recordedOffset') $value=self::seconds($value);
                elseif ($value==='archive') { $archive=true; continue; }
                elseif ($value!=='unnamed') Clock::zone($value);
                $keys[]=':'.$field.$i;
                $params[$field.$i]=$value;
            }
            $any=$archive?["zone='archive'"]:[];
            if ($keys) $any[]=$expr.' IN ('.implode(',',$keys).')';
            $parts[]='('.implode(' OR ',$any).')';
        }
    }
}

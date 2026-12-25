<?php
declare(strict_types=1);

namespace Drengi;

use DateTimeImmutable as Date;
use DateTimeZone as Zone;

final class Clock
{
    public const FORMAT = 'Y-m-d H:i:s';

    public static function zone(string $name): Zone
    {
        static $names;
        $names ??= array_fill_keys(Zone::listIdentifiers(),true);
        Problem::check(isset($names[$name]), 'Неверный часовой пояс.');
        return new Zone($name);
    }

    public static function preference(mixed $name, bool $device=false): ?string
    {
        if ($name===null || ($device && $name==='device')) return $name;
        Problem::check(is_string($name),'Неверный часовой пояс.');
        return self::zone($name)->getName();
    }

    private const UTC = 'Y-m-d\TH:i:s\Z';

    public static function utc(string $instant): string
    {
        return gmdate(self::UTC, (new Date($instant))->getTimestamp());
    }

    public static function cutoff(string $text): Date
    {
        $d = Date::createFromFormat('!'.self::UTC, $text, new Zone('UTC'));
        Problem::check($d && $d->format(self::UTC)===$text && $text>='1899-12-31' && $text<'2101-01-02',
            'Нужна точная дата сверки со временем в UTC.');
        return $d;
    }

    public static function day(string $date): Date
    {
        $d = Date::createFromFormat('!Y-m-d', $date, new Zone('UTC'));
        Problem::check($d && $d->format('Y-m-d') === $date && $date >= '1900-01-01' && $date <= '2100-12-31',
            'Нужна дата между 1900 и 2100 годами.');
        return $d;
    }

    public static function range(string $start, string $end, string $zone): array
    {
        $first = self::day($start);
        $after = self::day($end)->modify('+1 day');
        Problem::check($after > $first, 'Проверь порядок дат.');
        $tz = self::zone($zone);
        $edge = fn(Date $d) => (new Date($d->format('Y-m-d'), $tz))->format('c');
        return [$edge($first), $edge($after)];
    }

    // An explicit instant always wins. Keep the source clock for checking legacy control totals.
    public static function imported(string $text, string $zone, ?int $stamp=null, bool $opening=false): array
    {
        if (strlen($text)===10 && ($opening || $stamp!==null)) $text .= ' 00:00:00';
        Problem::check(preg_match('/^(\d{4}-\d\d-\d\d)[T ](\d\d:\d\d:\d\d)(Z|[+-](?:0\d|1[0-4]):?[0-5]\d)?$/D',$text,$m)===1,
            'Укажи дату и время проводки с точностью до секунды.');
        $wall = $m[1].' '.$m[2];
        if ($stamp===null && !isset($m[3])) {
            [, $moment] = self::at($wall,$zone);
        } else {
            $date = Date::createFromFormat('!'.self::FORMAT, $wall, new Zone('UTC'));
            Problem::check($date && $date->format(self::FORMAT)===$wall, 'Неверное время проводки.');
            $moment = $stamp!==null ? gmdate('c',$stamp) : (new Date($wall.$m[3]))->format('c');
        }
        return [$wall,$moment];
    }

    // Preserve the recorded instant, including the correct occurrence of a repeated hour.
    public static function at(string $text, string $zone, ?array $old=null, ?int $fold=null, ?string $offset=null): array
    {
        if ($old && $text === $old['when'] && $fold === null && $offset===null) {
            return [$old['wall'], $old['moment'], $old['zone']];
        }
        self::day(substr($text,0,10));
        $tz = self::zone($zone);
        $naive = Date::createFromFormat('!'.self::FORMAT, $text, new Zone('UTC'));
        Problem::check($naive && $naive->format(self::FORMAT) === $text, 'Неверная дата или время.');
        $ts = $naive->getTimestamp();
        $options = [];
        foreach ($tz->getTransitions($ts-86400, $ts+86400) as $change) {
            $d = $naive->setTimestamp($ts - $change['offset'])->setTimezone($tz);
            if ($d->format(self::FORMAT) === $text) {
                $options[$d->format('P')] = $d;
            }
        }
        Problem::check((bool)$options, 'При переводе часов такого времени нет. Выбери другое время.');
        if ($offset!==null) {
            Problem::check(isset($options[$offset]),'Смещение не подходит к поясу на эту дату. Проверь перевод часов.');
            return [$text,$options[$offset]->format('c'),$zone];
        }
        if (count($options)>1 && !in_array($fold, [0,1], true)) {
            $offsets = array_keys($options);
            throw new Problem('Часы перевели назад. Уточни смещение для '.$zone.' ('.implode(' или ',$offsets).').',409,compact('offsets'));
        }
        $d = array_values($options)[count($options)>1 ? $fold : 0];
        return [$text, $d->format('c'), $zone];
    }
}

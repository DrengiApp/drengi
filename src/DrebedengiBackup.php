<?php
declare(strict_types=1);

namespace Drengi;

/** Extended backup from the Drebedengi web interface, without an SDK connection. */
final class DrebedengiBackup
{
    private const WIDTH = ['[currency]'=>9, '[objects]'=>11, '[records]'=>8];
    private const KINDS = ['2'=>'source', '3'=>'category', '4'=>'account', '9'=>'folder'];

    /** @param resource $stream */
    public static function read($stream, BookData $data, string $timezone, bool $operations=false): array
    {
        $section = null;
        $line = 0;
        $seen = $assets = $objects = $authors = $labels = $pending = $pairs = $inferred = [];
        $base = false;
        $dst = 0;
        $memory = ini_parse_quantity(ini_get('memory_limit'));
        try {
            while (($raw = fgets($stream, 131074)) !== false) {
                ++$line;
                Problem::check($memory < 0 || memory_get_usage(true) < $memory - intdiv($memory, 4),
                    'Слишком много данных для разбора архива в памяти.');
                if ($line === 1 && str_starts_with($raw, "\xEF\xBB\xBF")) $raw = substr($raw, 3);
                // fgetcsv's length limit does not bound an unterminated quoted field.
                $quotes = substr_count($raw, '"');
                while ($quotes % 2) {
                    $more = fgets($stream, 131074);
                    Problem::check($more !== false && strlen($raw) + strlen($more) <= 131072,
                        'Незакрытые кавычки или слишком длинная строка.');
                    $raw .= $more;
                    $quotes += substr_count($more, '"');
                }
                Problem::check(strlen($raw) <= 131072, 'Слишком длинная строка.');
                $row = str_getcsv($raw, ';', '"', '');
                if (count($row) === 1 && isset(self::WIDTH[$row[0]])) {
                    $section = $row[0];
                    Problem::check(!isset($seen[$section]), 'Повтор раздела.');
                    if ($section === '[records]') {
                        Problem::check($base && $objects, 'Перед операциями нужны основная валюта и справочники.');
                    }
                    $seen[$section] = true;
                    continue;
                }
                Problem::check($section && count($row) === self::WIDTH[$section], 'Проверь раздел и число полей.');
                Problem::check(mb_check_encoding($row, 'UTF-8') && !str_contains(implode('', $row), "\0"),
                    'Нужен текст в UTF-8 без нулевых байтов.');
                if ($section === '[currency]') {
                    [$id,$name,$rate,$code,$auto,$hidden,$main,$investing,$ratio] = $row;
                    Problem::check(self::id($id) && !isset($assets[$id]) && trim($name) !== '', 'Проверь валюту.');
                    Problem::check(preg_match('/^10{0,16}$/D', $ratio) === 1, 'Некорректная точность валюты.');
                    $assets[$id] = true;
                    $main = self::flag($main);
                    Problem::check(!$main || !$base, 'В архиве две основные валюты.');
                    $base = $base || $main;
                    $auto = self::flag($auto);
                    $data->add('assets', compact('id','name','main') + [
                        'code'=>$code === '' ? $name : $code, 'scale'=>1 + strlen($ratio),
                        'hidden'=>self::flag($hidden), 'auto_rate'=>$code==='EUR' || $auto,
                        'crypto'=>false, 'position'=>count($assets),
                    ]);
                    $data->source('currencies',$id,['id'=>$id,'code'=>strip_tags($code),'rate'=>strip_tags($rate),
                        'ratio'=>(int)$ratio,'auto_update'=>(int)$auto,'investing'=>(int)self::flag($investing)]);
                    continue;
                }
                if ($section === '[objects]') {
                    [$id,$parent,$type,$name,$owner,$credit,$hidden,$debt,$order,$icon,$autoHide] = $row;
                    $kind = self::KINDS[$type] ?? null;
                    Problem::check($kind && self::id($id) && !isset($objects[$id]) && trim($name) !== '',
                        'Проверь элемент справочника.');
                    Problem::check(($parent === '' || preg_match('/^-?\d{1,32}$/D', $parent)) && $parent !== $id
                        && preg_match('/^-?\d{1,10}$/D', $order) && $order >= -2147483648 && $order <= 2147483647,
                        'Проверь родителя и порядок элементов.');
                    $objects[$id] = $kind;
                    $hidden = self::flag($hidden);
                    $data->add('objects', compact('id','kind','name') + [
                        'parent'=>self::id($parent) ? $parent : null, 'excluded'=>$parent === '-3',
                        'debt'=>self::flag($debt), 'hidden'=>$hidden, 'position'=>(int)$order,
                    ]);
                    // The backup refers to source icon IDs, but does not contain their images.
                    $data->source('objects',$id,['id'=>$id,'system_parent'=>str_starts_with($parent,'-') ? $parent : null,
                        'owner_id'=>$owner==='' ? null : strip_tags($owner),'icon_id'=>$icon==='' ? null : strip_tags($icon),
                        'credit_card'=>(int)self::flag($credit),'auto_hide'=>(int)self::flag($autoHide),
                        'hidden'=>(int)$hidden,'sort'=>(int)$order]);
                    continue;
                }

                [$minor,$asset,$target,$account,$wall,$note,$user,$group] = $row;
                Problem::check(isset($assets[$asset]) && ($objects[$account] ?? null) === 'account',
                    'Не найден счёт или валюта.');
                Problem::check(preg_match('/^(0|-?[1-9]\d{0,18})$/D', $minor) === 1
                    && bccomp(ltrim($minor, '-'), (string)PHP_INT_MAX, 0) <= 0, 'Некорректная сумма.');
                $debit = $minor[0] === '-';
                $type = $objects[$target] ?? null;
                $kind = match (true) {
                    $target==='-1' => 'opening',
                    $target==='' => $debit ? 'expense' : 'income',
                    $type==='category' => 'expense',
                    $type==='source' => 'income',
                    $type==='account' => $account === $target ? 'exchange' : 'transfer',
                    default => throw new Problem('Не найден второй счёт, категория или источник.'),
                };
                Problem::check($kind === 'opening' || ($minor !== '0' && ($debit ? $kind !== 'income' : $kind !== 'expense')),
                    'Знак суммы не соответствует операции.');
                Problem::check(preg_match('/^[a-zA-Z0-9_-]{0,64}$/D', $group) === 1
                    && preg_match('/^[a-zA-Z0-9_-]{0,64}$/D', $user) === 1, 'Проверь автора и группу.');
                $floating = $operations && strlen($wall)===19;
                try {
                    [$wall,$moment] = Clock::imported($wall,$timezone,null,$kind==='opening');
                } catch (Problem) {
                    $floating = false;
                    // Old ZIP files can contain local times in a gap or fold. Validate the calendar first.
                    [$wall] = Clock::imported($wall,'UTC',null,$kind==='opening');
                    $moment = (new \DateTimeImmutable($wall,Clock::zone($timezone)))->format('c');
                    ++$dst;
                }
                $author = $user === '' ? null : 'drebu'.$user;
                if ($author !== null && !isset($authors[$author])) {
                    $authors[$author] = true;
                    $data->add('objects', ['id'=>$author, 'kind'=>'author', 'name'=>'Из импорта '.count($authors)]);
                    $data->source('authors',$author,['id'=>$user]);
                }
                Problem::check(strlen($note) <= 65536, 'Слишком длинный комментарий.');
                $note = str_replace('\\n', "\n", $note);
                $tags = self::tags($note, $labels, $data);
                $ref = in_array($kind, ['expense','income'], true) ? $target : null;
                $entry = compact('wall','moment','kind','account','ref','asset','minor','note','tags','author')
                    + ['zone'=>$floating ? $timezone : 'archive'];
                if ($ref !== null || $kind === 'opening') {
                    $op = $kind === 'opening' ? 'o'.$line : ($group === '' ? 'p'.$line : 'g'.$group);
                    $data->add('entries', compact('op') + $entry);
                    continue;
                }
                // No posting or peer IDs in this format. Opposite legs may be far apart.
                [$from,$to] = $debit ? [$account,$target] : [$target,$account];
                $key = "$moment|$from|$to|$user|$group";
                if ($kind === 'transfer') $key .= '|'.$asset.'|'.ltrim($minor, '-');
                if (!isset($pending[$key])) {
                    $pending[$key] = ['line'=>$line, 'row'=>$entry, 'count'=>1];
                } elseif (($pending[$key]['row']['minor'][0] === '-') === $debit) {
                    Problem::check($pending[$key]['row']===$entry, 'Несколько вариантов связи перевода или обмена.');
                    ++$pending[$key]['count'];
                } else {
                    $peer = $pending[$key]['row'];
                    Problem::check($kind !== 'exchange' || $asset !== $peer['asset'], 'Для обмена нужны разные валюты.');
                    [$out,$in] = $debit ? [$entry,$peer] : [$peer,$entry];
                    // The backup writes repeated operations as adjacent credit/debit blocks.
                    // Only use that order if every block for this key agrees, including its comment.
                    $adjacent = $debit && $pending[$key]['line']===$line-1 && $peer['note']===$note;
                    $signature = hash('sha256',serialize([$out,$in]),true);
                    $pairs[$key] ??= ['first'=>$signature,'ordered'=>true];
                    if (!$adjacent) $pairs[$key]['ordered'] = false;
                    if ($pairs[$key]['first']!==$signature) $inferred[$key] = true;
                    if (isset($inferred[$key]) && !$pairs[$key]['ordered']) {
                        $line = $pending[$key]['line'];
                        throw new Problem('Несколько вариантов связи перевода или обмена.');
                    }
                    $data->add('entries', ['op'=>'p'.$line] + $out);
                    $data->add('entries', ['op'=>'p'.$line] + $in);
                    if (--$pending[$key]['count'] === 0) unset($pending[$key]);
                }
            }
        } catch (Problem $e) {
            throw new Problem("Строка $line. ".$e->getMessage());
        }
        Problem::check(feof($stream) && isset($seen['[records]']), 'Не удалось прочитать все разделы бэкапа.');
        if ($pending) {
            $line = reset($pending)['line'];
            throw new Problem("Строка $line. Не найдена встречная проводка перевода или обмена.");
        }
        $warnings = [
            "Время без смещения прочитано в поясе $timezone. В ZIP нет контрольных остатков для сверки.",
            'Теги взяты из [скобок]. В ZIP нет истории правок, изображений значков и признака криптовалюты.',
        ];
        if ($inferred) $warnings[] = 'Для операций с одинаковым временем пары определены по соседним строкам и совпадающим реквизитам. Таких групп — '.count($inferred).'.';
        if ($dst) $warnings[] = "Проводки, попавшие на перевод часов ($dst), требуют проверки. Смещение определено по правилам $timezone.";
        return $warnings;
    }

    private static function id(string $id): bool
    {
        return preg_match('/^\d{1,32}$/D', $id) === 1;
    }

    private static function flag(string $value): bool
    {
        return match ($value) {
            't','1','true' => true,
            'f','0','false','' => false,
            default => throw new Problem('Неизвестное значение флага.'),
        };
    }

    private static function tags(string $note, array &$labels, BookData $data): array
    {
        preg_match_all('/\[([^\[\]]+)\]/u', $note, $matches);
        $tags = [];
        foreach ($matches[1] as $text) {
            $name = trim($text);
            if ($name === '') continue;
            $key = mb_convert_case($name, MB_CASE_FOLD, 'UTF-8');
            if (!isset($labels[$key])) {
                $id = $labels[$key] = 't'.(count($labels) + 1);
                $data->add('objects', compact('id','name') + ['kind'=>'tag']);
            }
            $tags[$labels[$key]] = true;
        }
        return array_keys($tags);
    }
}

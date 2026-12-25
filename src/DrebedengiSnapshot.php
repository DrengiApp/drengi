<?php
declare(strict_types=1);

namespace Drengi;

use ZipArchive;

final class DrebedengiSnapshot
{
    // Source records are descriptive. Never copy browser controls, login material or grants.
    public const SOURCE_FIELDS = [
        'objects'=>['id','description','system_parent','sort','hidden','hidden_in_tree','credit_card','auto_hide',
            'owner_id','icon_id','web_section','web_order','family_id'],
        'tags'=>['id','sort','hidden','hidden_in_tree','family_visible','owner_id','family_id','web_order','web_count'],
        'currencies'=>['id','code','ticker','ratio','rate','auto_update','investing','web_order'],
        'authors'=>['id','postings','member_name','email','access_label'],
        'members'=>['position','name','email','role','postings','last_display'],
        'changes'=>['revision','action','object_type','object_id','date'],
        'web_history'=>['position','observed_utc','posting_id','event_text'],
        'reference_cards'=>['object_id','section','hints','personal'],
    ];

    private array $hashes = [];
    private array $counts = [];

    public static function read(ZipArchive $zip, string $prefix, BookData $data, string $timezone, bool $operations=false): array
    {
        $snapshot = new self($zip, $prefix);
        return $snapshot->load($data, $timezone, $operations);
    }

    private function __construct(private ZipArchive $zip, private string $prefix)
    {
        $sums = $zip->getFromName($prefix.'SHA256SUMS', 4194305);
        Problem::check(is_string($sums) && strlen($sums)<=4194304, 'Нет корректного файла SHA256SUMS.');
        foreach (explode("\n", rtrim($sums,"\r\n")) as $line) {
            Problem::check(preg_match('/^([0-9a-f]{64})  (.+)$/D', rtrim($line,"\r"), $m)===1
                && !isset($this->hashes[$m[2]]), 'Повреждён список контрольных сумм снимка.');
            $this->hashes[$m[2]] = $m[1];
        }
        $meta = self::json($this->file('manifest.json'));
        Problem::check(($meta['format']??null)==='drebedengi-snapshot/1'
            && is_array($meta['jsonl']??null) && array_is_list($meta['jsonl']), 'Неизвестный формат снимка.');
        foreach ($meta['jsonl'] as $item) {
            $table = $item['table']??null;
            Problem::check(is_string($table) && !isset($this->counts[$table])
                && ($item['path']??null)==="data/jsonl/$table.jsonl" && is_int($item['rows']??null) && $item['rows']>=0,
                'Повреждено описание таблиц в manifest.json.');
            $this->counts[$table] = $item['rows'];
        }
    }

    private function file(string $path): string
    {
        $bytes = $this->zip->getFromName($this->prefix.$path, 524289);
        Problem::check(is_string($bytes) && strlen($bytes)<=524288 && hash('sha256',$bytes)===($this->hashes[$path]??null),
            'Файл снимка отсутствует, слишком велик или не совпадает с SHA256SUMS.');
        return $bytes;
    }

    private static function json(string $text): array
    {
        $row = json_decode($text, true, 32);
        Problem::check(is_array($row) && !array_is_list($row), 'Повреждён JSON в снимке.');
        return $row;
    }

    // Read the journal line by line. A complete snapshot also contains the original ZIP and SQLite copy.
    private function rows(string $table): \Generator
    {
        $file = "data/jsonl/$table.jsonl";
        Problem::check(isset($this->counts[$table],$this->hashes[$file]), "В снимке нет описания $table.");
        $stream = $this->zip->getStream($this->prefix.$file);
        Problem::check($stream!==false, "Не удалось прочитать $table.");
        $hash = hash_init('sha256');
        $count = 0;
        try {
            while (($line = fgets($stream,1048578))!==false) {
                Problem::check(strlen($line)<=1048576 && ++$count<=$this->counts[$table], "Лишние или слишком длинные строки в $table.");
                hash_update($hash,$line);
                yield self::json($line);
            }
            Problem::check(feof($stream) && $count===$this->counts[$table] && hash_final($hash)===$this->hashes[$file],
                "Не совпала контрольная сумма или число строк в $table.");
        } finally {
            fclose($stream);
        }
    }

    private static function id(mixed $id): string
    {
        Problem::check(is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,128}$/D', $id)===1, 'Ошибка идентификатора в снимке.');
        return $id;
    }

    private static function flag(mixed $flag): bool
    {
        Problem::check($flag===0 || $flag===1, 'Некорректный флаг справочника в снимке.');
        return $flag===1;
    }

    private static function minor(array $row): string
    {
        Problem::check(is_int($row['amount_minor']??null), 'Сумма в снимке должна быть целым числом минимальных единиц.');
        return (string)$row['amount_minor'];
    }

    private static function fields(string $section, array $row): array
    {
        $fields = array_intersect_key($row, array_flip(self::SOURCE_FIELDS[$section]));
        foreach ($fields as $key=>$value) {
            if (in_array($key,['role','access_label'],true)
                && !(is_string($value) && preg_match('~^[\pL\pM\pN /.,():_–-]{1,128}$~uD',$value))) {
                unset($fields[$key]);
            } elseif ($value!==null && !is_int($value)) {
                Problem::check(is_string($value) && !str_contains($value,"\0"), "Неверное поле таблицы $section.");
                $fields[$key] = strip_tags($value);
            }
        }
        return $fields;
    }

    private static function identity(array $fields): string
    {
        $name = $fields['member_name']??$fields['name']??'';
        $email = $fields['email']??'';
        Problem::check(is_string($name) && is_string($email), 'Неверное имя или почта участника в снимке.');
        return trim($name)."\0".mb_strtolower(trim($email));
    }

    private function extras(BookData $data, array $objects): array
    {
        $people = [];
        $number = 0;
        foreach ($this->rows('authors') as $r) {
            $id = 'srcu'.self::id($r['id']??null);
            $fields = self::fields('authors',$r);
            $identity = self::identity($fields);
            if ($identity!=="\0") $people[$identity][] = $id;
            $data->add('objects', ['id'=>$id,'kind'=>'author','name'=>'Из импорта '.(++$number)]);
            $data->source('authors',$id,$fields);
        }

        $missing = [];
        $history = false;
        // Compact copies may retain the original manifest and checksums, but omit entire tables.
        foreach (['members'=>'списка участников','reference_cards'=>'карточек справочников',
            'changes'=>'журнала изменений','web_history'=>'истории из веб-интерфейса'] as $section=>$label) {
            if ($this->zip->locateName($this->prefix."data/jsonl/$section.jsonl")===false) {
                $missing[] = $label;
                continue;
            }
            foreach ($this->rows($section) as $r) {
                $fields = self::fields($section,$r);
                if (in_array($section,['members','web_history'],true)) {
                    Problem::check(is_int($fields['position']??null) && $fields['position']>=0, "Неверная позиция в $section.");
                }
                if ($section==='changes') {
                    $id = self::id($fields['revision']??null);
                    $history = true;
                } elseif ($section==='web_history') {
                    // Deleted transactions are allowed here. An observation is not an edit timestamp.
                    Problem::check(is_string($fields['event_text']??null), 'В истории нет текста события.');
                    $id = (string)$fields['position'];
                    $history = true;
                } elseif ($section==='reference_cards') {
                    $id = self::id($fields['object_id']??null);
                    Problem::check(isset($objects[$id]), 'Карточка ссылается на отсутствующий элемент справочника.');
                } else {
                    $identity = self::identity($fields);
                    if (count($people[$identity]??[])===1) {
                        $id = $people[$identity][0];
                        unset($people[$identity]);
                    } else {
                        $id = 'srcm'.$fields['position'];
                        $data->add('objects', ['id'=>$id,'kind'=>'author','name'=>'Из импорта '.(++$number)]);
                    }
                }
                $data->source($section,$id,$fields);
            }
        }
        $warnings = [
            'Чеки и планы не переносятся.',
            $history ? 'Сохранятся все события из снимка. В нём может не быть полных версий операций.'
                : 'В снимке нет истории изменений.',
        ];
        if ($missing) $warnings[] = 'В ZIP нет '.implode(', ',$missing).'. Эти данные не перенесутся.';
        return $warnings;
    }

    private function load(BookData $data, string $timezone, bool $operations): array
    {
        foreach ($this->rows('icons') as $r) {
            $id = self::id($r['id']??null);
            $path = "icons/$id.png";
            $bytes = $this->file($path);
            $size = @getimagesizefromstring($bytes);
            Problem::check(($r['path']??null)===$path && ($r['sha256']??null)===$this->hashes[$path]
                && $size && $size[2]===IMAGETYPE_PNG && $size[0]===($r['width']??null) && $size[1]===($r['height']??null),
                'Повреждён значок в снимке.');
            $data->add('icons', ['id'=>$id,'png'=>base64_encode($bytes)]);
        }
        $assets = $objects = [];
        foreach ($this->rows('currencies') as $r) {
            Problem::check(is_string($r['name']??null) && is_int($r['scale']??null), 'Повреждена валюта в снимке.');
            $code = ($r['ticker']??'')!=='' ? $r['ticker'] : ($r['code']??'');
            if ($code==='') $code = $r['name'];
            Problem::check(is_string($code), 'Некорректный код валюты в снимке.');
            $id = self::id($r['id']??null);
            $assets[$id] = true;
            $data->add('assets', ['id'=>$id,'name'=>$r['name'],'code'=>$code,'scale'=>$r['scale'],
                'crypto'=>self::flag($r['crypto']??null),'hidden'=>self::flag($r['hidden']??null),
                'auto_rate'=>$code==='EUR' || self::flag($r['auto_update']??1),
                'main'=>self::flag($r['is_default']??null),'position'=>$r['web_order']??100000]);
            $data->source('currencies',$id,self::fields('currencies',$r));
        }
        $counts = $tagNames = [];
        foreach (['objects','tags'] as $table) {
            $prefix = $table==='tags' ? 't' : '';
            foreach ($this->rows($table) as $r) {
                $id = $prefix.self::id($r['id']??null);
                Problem::check(is_string($r['name']??null), 'Нет названия в справочнике снимка.');
                if ($table==='tags') {
                    Problem::check(is_int($r['web_count']??null) && $r['web_count']>=0, 'Не указан счётчик тега в снимке.');
                    $counts[$id] = $r['web_count'];
                    $tagNames[$id]=$r['name'];
                } else {
                    Problem::check($id!=='me' && in_array($r['kind']??null,['source','category','account','folder'],true),
                        'Неизвестный объект в снимке.');
                    $objects[$id] = true;
                }
                $kind = $table==='tags'?'tag':$r['kind'];
                $data->add('objects', ['id'=>$id,'kind'=>$kind,'name'=>$r['name'],
                    'description'=>in_array($kind,['account','folder'],true) ? ($r['description']??'') : '',
                    'parent'=>isset($r['parent_id']) ? $prefix.self::id($r['parent_id']) : null,
                    'position'=>$r['web_order']??$r['sort']??100000,
                    'hidden'=>self::flag($r['hidden']??$r['hidden_in_tree']??null),'debt'=>self::flag($r['for_debt']??0),
                    'excluded'=>($r['system_parent']??null)==='-3','icon'=>isset($r['icon_id']) ? self::id($r['icon_id']) : null]);
                $data->source($table,$id,self::fields($table,$r));
            }
        }
        $data->notes=new TagNotes($tagNames);
        $warnings = $this->extras($data,$objects);
        if ($operations) $warnings = [];
        $tags = [];
        foreach ($this->rows('posting_tags') as $r) {
            $posting = self::id($r['posting_id']??null);
            $tag = 't'.self::id($r['tag_id']??null);
            Problem::check(isset($counts[$tag]) && !isset($tags[$posting][$tag]), 'Неизвестный или повторный тег проводки.');
            $tags[$posting][$tag] = true;
            --$counts[$tag];
        }
        Problem::check(!array_filter($counts), 'Не совпало число проводок с тегом.');

        $legs = [];
        $seen = [];
        $missingTime = 0;
        foreach (['opening_balances','postings'] as $table) {
            $opening = $table==='opening_balances';
            foreach ($this->rows($table) as $r) {
                $wall = $r['operation_date']??null;
                Problem::check(is_string($wall) && !str_contains($wall,"\0"), 'Неверная дата проводки в снимке.');
                $stamp = $r['oper_timestamp']??null;
                Problem::check($stamp===null || is_int($stamp), 'Неверное время проводки в снимке.');
                if ($stamp===null && strlen($wall)<=19) ++$missingTime;
                $floating = $operations && $stamp===null && strlen($wall)===19;
                [$wall,$moment] = Clock::imported($wall,$timezone,$stamp,$opening);
                $minor = self::minor($r);
                $account = self::id($r['place_id']??null);
                $asset = self::id($r['currency_id']??null);
                $id = $ref = null;
                $labels = [];
                if ($opening) {
                    Problem::check(is_int($r['backup_line']??null) && $r['backup_line']>0, 'Нет исходной строки начального остатка.');
                    $op = 'o'.$r['backup_line'];
                    $kind = 'opening';
                } else {
                    $id = self::id($r['id']??null);
                    $kind = $r['kind']??null;
                    $peer = isset($r['peer_id']) ? self::id($r['peer_id']) : null;
                    $op = isset($r['group_id']) ? 'g'.self::id($r['group_id']) : 'p'.($peer!==null && $minor>0 ? $peer : $id);
                    if (in_array($kind,['transfer','exchange'],true)) {
                        $object = self::id($r['object_id']??null);
                        $legs[$id] = compact('kind','peer','op','wall','account','object','asset','minor');
                    } else {
                        Problem::check(in_array($kind,['expense','income'],true) && $peer===null, 'Неверный тип или связь проводки.');
                        $ref = ($r['object_id']??'')==='' ? null : self::id($r['object_id']);
                    }
                    $labels = array_keys($tags[$id]??[]);
                    sort($labels,SORT_STRING);
                    unset($tags[$id]);
                }
                $key = $opening ? $op : 'p'.$id;
                Problem::check(!isset($seen[$key]), 'Повторный идентификатор строки снимка.');
                $seen[$key] = true;
                $data->externalEntry(compact('op','wall','kind','account','asset','minor','ref') + [
                    'original'=>$id,'zone'=>$floating ? $timezone : 'archive','moment'=>$moment,'tags'=>$labels,'note'=>$r['comment']??'',
                    'author'=>isset($r['author_id']) ? 'srcu'.self::id($r['author_id']) : null,
                ]);
            }
        }
        Problem::check(!$tags, 'Тег ссылается на отсутствующую проводку.');
        foreach ($this->rows('pairs') as $r) {
            $debit = self::id($r['debit_id']??null);
            $credit = self::id($r['credit_id']??null);
            $a = $legs[$debit]??null;
            $b = $legs[$credit]??null;
            Problem::check($a && $b && $a['peer']===$credit && $b['peer']===$debit
                && $a['object']===$b['account'] && $b['object']===$a['account']
                && $a['kind']===$b['kind'] && $a['kind']===($r['kind']??null) && $a['op']===$b['op']
                && $a['wall']===$b['wall'] && $a['minor']<0 && $b['minor']>0
                && ($a['kind']==='exchange' ? $a['account']===$b['account'] && $a['asset']!==$b['asset']
                    : $a['account']!==$b['account'] && $a['asset']===$b['asset'] && $a['minor']==='-'.$b['minor']),
                'Повреждена пара проводок перевода или обмена.');
            unset($legs[$debit],$legs[$credit]);
        }
        Problem::check(!$legs, 'В снимке остались проводки без пары.');

        $controls = [];
        foreach ($this->rows('balances') as $r) {
            $day = $r['as_of']??null;
            Problem::check(is_string($day) && !str_contains($day,"\0"), 'Неверная дата контрольного остатка.');
            if ($day!=='current') Clock::day($day);
            $account = self::id($r['place_id']??null);
            $asset = self::id($r['currency_id']??null);
            Problem::check(isset($objects[$account],$assets[$asset]), 'Неизвестная ссылка контрольного остатка.');
            Problem::check(!isset($controls[$day][$account][$asset]), 'Повторный контрольный остаток.');
            $controls[$day][$account][$asset] = true;
            $data->control($day,$account,$asset,self::minor($r));
        }
        Problem::check(isset($controls['current']), 'Нет текущих контрольных остатков.');
        if ($missingTime) $warnings[] = "Время без смещения прочитано в поясе $timezone. Проводок — $missingTime.";
        return $warnings;
    }
}

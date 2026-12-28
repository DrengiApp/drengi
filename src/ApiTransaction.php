<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Adapt public line fields to Editor. Never forward client-supplied authors, overrides or book settings. */
final class ApiTransaction
{
    public const TIME = '^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(Z|[+-](?:(?:0\d|1[0-3]):[0-5]\d|14:00))?$';

    private array $scales;

    public function __construct(private Connection $db, private string $zone, private ?string $recordingZone=null) {}

    public function __invoke(array $items, array $before): array
    {
        $rows = array_column($before,null,'id');
        $seen = $added = [];
        foreach ($items as $item) {
            if (!$before || ($item['add']??null)===true) {
                if ($before) unset($item['add']);
                $added[] = $item;
                continue;
            }
            $id = $item['id']??null;
            Problem::check(is_string($id) && isset($rows[$id]) && !isset($seen[$id]),
                'Укажи id каждой изменяемой позиции один раз. Для новой позиции передай add=true.');
            $seen[$id] = $item;
            unset($item['id']);
            if ($item===['remove'=>true]) {
                unset($rows[$id]);
            } else {
                $rows[$id] = $this->line($item,$rows[$id]);
            }
        }
        $lines = array_values($rows);
        $first = $lines[0]??null;
        $wasPair = $before && in_array($before[0]['kind'],['transfer','exchange'],true);
        if ($wasPair && $first && in_array($first['kind'],['expense','income'],true)) {
            $patch = $seen[$first['id']]??[];
            $both = TagNotes::joined($before[0],$before[1]);
            if (!array_key_exists('note',$patch)) $lines[0]['note'] = $both['note'];
            if (!isset($patch['tagIds'])) $lines[0]['tags'] = $both['tags'];
        }
        foreach ($added as $item) {
            $defaults = [];
            // The missing side of a conversion inherits the retained side, regardless of patch order.
            if (!$wasPair && $first && in_array($first['kind'],['transfer','exchange'],true)
                && ($item['type']??null)===$first['kind']) {
                $defaults = array_intersect_key($first,array_flip(['kind','account','asset','when','wall','moment','zone','note','tags']));
                $defaults['minor'] = $first['minor']<0 ? substr($first['minor'],1) : '-'.$first['minor'];
            }
            $lines[] = $this->line($item,$defaults,$before[0]??null);
        }
        return $before ? PostingRules::ordered($lines) : $lines;
    }

    private function line(array $item, array $row, ?array $first=null): array
    {
        $kind = array_key_exists('type',$item) ? $item['type'] : ($row['kind']??null);
        Problem::check(in_array($kind,['expense','income','transfer','exchange'],true),'Проверь тип позиции.');
        if ($row && $row['kind']!==$kind) {
            $row['ref'] = null;
            if ($kind==='income') $row['minor'] = ltrim($row['minor'],'-');
            if ($kind==='expense') $row['minor'] = '-'.ltrim($row['minor'],'-');
        }
        $fields = ['accountId'=>'account','assetId'=>'asset','note'=>'note','minor'=>'minor'];
        if ($kind==='expense') $fields['categoryId'] = 'ref';
        if ($kind==='income') $fields['sourceId'] = 'ref';
        $allowed = [...array_keys($fields),'type','occurredAt','tagIds','amount'];
        Problem::check($item && !array_diff(array_keys($item),$allowed),'Неизвестное или недоступное поле позиции.');
        Problem::check(!array_key_exists('amount',$item) || !array_key_exists('minor',$item),'Выбери amount или minor.');
        if (!$row || (isset($item['assetId']) && $item['assetId']!==$row['asset'])) {
            Problem::check(isset($item['minor']) || isset($item['amount']),'Укажи сумму в выбранном активе.');
        }
        $row['kind'] = $kind;
        foreach ($fields as $field=>$key) {
            if (!array_key_exists($field,$item)) continue;
            Problem::check(is_string($item[$field]),'Поле '.$field.' должно быть строкой.');
            if ($key==='ref') Problem::check(preg_match('/^[A-Za-z0-9_-]{1,160}$/D',$item[$field])===1,'Проверь '.$field.'.');
            $row[$key] = $item[$field];
        }
        if (array_key_exists('tagIds',$item)) {
            Problem::check(is_array($item['tagIds']) && array_all($item['tagIds'],static fn($tag)=>is_string($tag)),
                'Передай список тегов.');
            $row['tags'] = $item['tagIds'];
        }
        if (array_key_exists('amount',$item)) {
            $this->scales ??= $this->db->fetchAllKeyValue('SELECT id,scale FROM assets');
            $scale = $this->scales[$row['asset']??'']??null;
            Problem::check($scale!==null && is_string($item['amount'])
                && preg_match('/^-?(?:0|[1-9][0-9]{0,18})(?:\.([0-9]{1,18}))?$/D',$item['amount'],$m)
                && strlen($m[1]??'')<=$scale,'Проверь валюту и точность суммы.');
            $row['minor'] = bcmul($item['amount'],'1'.str_repeat('0',$scale),0);
        }
        if (array_key_exists('occurredAt',$item)) {
            $text = $item['occurredAt'];
            Problem::check(is_string($text) && preg_match('/'.self::TIME.'/D',$text,$match),
                'Укажи occurredAt с датой и временем до секунды.');
            $offset = $match[1]??null;
            $wall = str_replace('T',' ',substr($text,0,19));
            $fixed = $this->recordingZone===null && $offset!==null && $offset!=='Z';
            if ($fixed) {
                Clock::day(substr($wall,0,10));
                $zone = $offset;
                $moment = TimeFilter::stamp($text,true);
            } else {
                $zone = $this->recordingZone??($offset==='Z'?'UTC':$this->zone);
                [,$moment] = Clock::at($wall,$zone,offset:$offset==='Z'?'+00:00':$offset);
            }
            // An explicit numeric offset replaces the recorded clock even at the same instant.
            $previous = isset($row['moment']) ? $row : $first;
            if ($previous && !$fixed && $this->recordingZone===null && strtotime($previous['moment'])===strtotime($moment)) {
                $row += array_intersect_key($previous,array_flip(['when','wall','moment','zone']));
            } else {
                $row['when'] = $row['wall'] = $wall;
                $row['moment'] = $moment;
                $row['zone'] = $zone;
            }
        }
        Problem::check(isset($row['when'],$row['asset'],$row['account']),'Нужны occurredAt, assetId и accountId.');
        return $row;
    }
}

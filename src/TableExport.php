<?php
declare(strict_types=1);

namespace Drengi;

use BcMath\Number;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class TableExport
{
    private const KINDS = ['expense'=>'Расход','income'=>'Доход','exchange'=>'Обмен валют','transfer'=>'Перевод'];
    private Reports $reports;
    private array $objects;
    private array $assets;
    private bool $statement;
    private string $target;
    private string $mode;

    public function __construct(Connection $db,private string $zone,private array $query)
    {
        Problem::check(in_array($query['view']??'',['journal','statement'],true)
            && in_array($query['layout']??'',['summary','visual','detail','analysis'],true),'Проверь вид таблицы.');
        Clock::range($query['from']??'',$query['to']??'',$zone);
        $this->reports = new Reports($db,$zone);
        $this->statement = $query['view']==='statement';
        $this->target = $query['target']??'';
        $this->mode = ($query['mode']??'')==='current' ? 'По текущему курсу' : 'На дату операции';
        Problem::check(($query['revision']??null)===$this->reports->version()
            && ($this->target==='' || ($query['snapshot']??null)===$this->reports->priceSnapshot()),
            'Операции или курсы изменились. Обнови данные и повтори экспорт.',409);
        $this->objects = $db->fetchAllAssociativeIndexed('SELECT id,name,parent,assigned_to FROM objects');
        $this->assets = $db->fetchAllAssociativeIndexed("SELECT id,code,scale,
            CASE WHEN count(*) OVER (PARTITION BY code)>1 THEN code||' · '||name ELSE code END AS label FROM assets");
    }

    public function download(): StreamedResponse
    {
        $q = $this->query;
        unset($q['offset']);
        $layout = $q['layout'];
        $rows = $layout==='summary' ? $this->summary($q) : $this->movements($q,$layout);
        return TableFile::download($q['format']??'',"Drengi-{$q['view']}-$layout-{$q['from']}-{$q['to']}",
            $this->statement ? 'Выписка' : 'Журнал операций',$rows);
    }

    private function amount(string $asset,?string $minor): Number|string
    {
        if ($minor===null) return 'Нет курса';
        $scale = $this->assets[$asset]['scale'];
        return new Number(bcdiv($minor,'1'.str_repeat('0',$scale),$scale));
    }

    private function path(?string $id): string
    {
        $parts = [];
        while ($id!==null && isset($this->objects[$id]) && count($parts)<32) {
            $parts[] = $this->objects[$id]['name'];
            $id = $this->objects[$id]['parent'];
        }
        return implode(' / ',array_reverse($parts));
    }

    private function summary(array $q): \Generator
    {
        $start = isset($q['after']) ? Clock::cutoff($q['after'])->modify('+1 second')
            ->setTimezone(Clock::zone($this->zone))->format(Clock::FORMAT) : $q['from'];
        $period = ['С'=>$start,'По'=>$q['to'],'Часовой пояс'=>$this->zone];
        if ($this->statement) {
            $report = $this->reports->statement($q,1);
            if (!$report['totals']) return;
            $rows = $report['totals'];
            if (isset($report['valuation'])) $rows[] = $report['valuation'];
            foreach ($rows as $t) {
                $asset = $t['asset'];
                yield ['Счёт'=>$this->path($q['account'])]+$period+[
                    'Пересчёт'=>isset($t['mode']) ? $this->mode : 'Без пересчёта',
                    'Валюта'=>$this->assets[$asset]['label'],
                    'На начало'=>$this->amount($asset,$t['initial']),'Приход'=>$this->amount($asset,$t['incoming']),
                    'Расход'=>$this->amount($asset,$t['outgoing']),'На конец'=>$this->amount($asset,$t['closing']),
                    'Переоценка и округление'=>isset($t['mode']) ? $this->amount($asset,$t['difference']) : null,
                ];
            }
            return;
        }
        $totals = $this->reports->journal($q)['totals'];
        if (!$totals) return;
        $filters = [];
        foreach (['account'=>'Счёт','ref'=>'Статья','tag'=>'Тег','author'=>'Автор'] as $key=>$label) {
            if (($q[$key]??'')!=='') $filters[$label] = $this->path($q[$key]);
        }
        if (!empty($q['exactRef']) && isset($filters['Статья'])) $filters['Статья'] .= ' (без вложенных)';
        if (!empty($q['kind'])) $filters['Вид операции'] = self::KINDS[$q['kind']];
        if (($q['asset']??'')!=='') $filters['Валюта платежа'] = $this->assets[$q['asset']]['label'];
        if (trim($q['text']??'')!=='') $filters['Поиск'] = trim($q['text']);
        foreach (['min'=>'Сумма от','max'=>'Сумма до'] as $key=>$label) {
            if (($q[$key]??'')!=='') $filters[$label] = $this->display([[$q['asset']=>$q[$key]]]);
        }
        $currencies = [];
        $converted = ['expense'=>'0','income'=>'0'];
        foreach ($totals as $t) {
            $kind = $t['kind'];
            $currencies[$t['asset']][$kind] = $t;
            if ($this->target!=='' && isset($converted[$kind])) {
                $converted[$kind] = $t['converted']===null ? null : bcadd($converted[$kind],$t['converted'],0);
            }
        }
        ksort($currencies,SORT_STRING);
        foreach ($currencies as $asset=>$types) {
            $asset = (string)$asset;
            $income = $types['income']['incoming']??'0';
            $expense = $types['expense']['outgoing']??'0';
            yield $period+['Пересчёт'=>'Без пересчёта','Валюта'=>$this->assets[$asset]['label'],
                'Доходы'=>$this->amount($asset,$income),'Расходы'=>$this->amount($asset,$expense),
                'Доходы минус расходы'=>$this->amount($asset,bcsub($income,$expense,0)),
                'Переведено'=>$this->amount($asset,$types['transfer']['outgoing']??'0'),
                'Получено переводом'=>$this->amount($asset,$types['transfer']['incoming']??'0'),
                'Продано'=>$this->amount($asset,$types['exchange']['outgoing']??'0'),
                'Куплено'=>$this->amount($asset,$types['exchange']['incoming']??'0')]+$filters;
        }
        if ($this->target!=='' && array_intersect(['income','expense'],array_column($totals,'kind'))) {
            $income = $converted['income'];
            $expense = $converted['expense']===null ? null : bcsub('0',$converted['expense'],0);
            yield $period+['Пересчёт'=>$this->mode,'Валюта'=>$this->assets[$this->target]['label'],
                'Доходы'=>$this->amount($this->target,$income),'Расходы'=>$this->amount($this->target,$expense),
                'Доходы минус расходы'=>$this->amount($this->target,$income===null || $expense===null ? null : bcsub($income,$expense,0)),
                'Переведено'=>null,'Получено переводом'=>null,'Продано'=>null,'Куплено'=>null]+$filters;
        }
    }

    private function movements(array $q,string $layout): \Generator
    {
        foreach ($this->reports->exportRows($q,$this->statement) as $group) {
            $hits = [];
            $legs = [];
            foreach ($group as $line) {
                if ($line['matched']??true) $hits[] = $line;
                if (in_array($line['kind'],['transfer','exchange'],true)) $legs[$line['id']] = $line;
            }
            if ($layout==='visual' && !$this->statement) {
                yield $this->visual($hits,$legs);
                continue;
            }
            foreach ($hits as $r) {
                $asset = $r['asset'];
                $peer = $r['peer']??null;
                if (isset($legs[$r['id']])) $peer = array_first(array_diff_key($legs,[$r['id']=>true]))['account']??$peer;
                $title = $this->path($r['ref']);
                $kind = ($r['fee']??($legs && $r['kind']==='expense')) ? 'Комиссия' : self::KINDS[$r['kind']];
                $author = $r['author']??'';
                $effective = $this->objects[$author]['assigned_to']??$author;
                // Spreadsheet dates store a wall clock. The actual UTC instant is a separate analysis column.
                $row = ['Дата и время'=>new DateTimeImmutable($r['when'].' UTC')];
                if ($layout==='visual') {
                    $row['Статья'] = ($title ?: $kind).($peer===null ? '' : ($r['minor']<0 ? ' → ' : ' ← ').$this->path($peer));
                } else {
                    $row += ['Вид операции'=>$kind,'Счёт'=>$this->path($r['account']),'Статья'=>$title];
                }
                $unit = $layout==='analysis' ? 'code' : 'label';
                $row += ['Сумма'=>$this->amount($asset,$r['minor']),'Валюта'=>$this->assets[$asset][$unit]];
                if ($this->statement) $row['Остаток'] = $this->amount($asset,$r['running']);
                if ($this->target!=='') $row += ['Оценка'=>$this->amount($this->target,$r['converted']),
                    'Валюта оценки'=>$this->assets[$this->target][$unit],'Пересчёт'=>$this->mode];
                if ($layout==='visual') $row['Счёт']=$this->path($r['account']);
                else $row += ['Встречный счёт'=>$this->path($peer),'Автор'=>$this->path($effective)];
                $row += ['Комментарий'=>$r['note'],'Теги'=>implode(', ',array_map($this->path(...),$r['tags']))];
                if ($layout==='analysis') {
                    $row += ['Год'=>(int)substr($r['when'],0,4),'Месяц'=>substr($r['when'],0,7),'День'=>substr($r['when'],0,10),
                        'Часовой пояс'=>$this->zone,'Момент UTC'=>Clock::utc($r['moment']),
                        'Папка счёта'=>$this->path($this->objects[$r['account']]['parent']),
                        'Зачислено'=>$this->amount($asset,$r['minor']>0 ? $r['minor'] : '0'),
                        'Списано'=>$this->amount($asset,$r['minor']<0 ? substr($r['minor'],1) : '0'),
                        'Сумма в минимальных единицах'=>new Number($r['minor']),'Знаков'=>$this->assets[$asset]['scale'],
                        'Исходный автор'=>$this->path($author),'ID операции'=>$r['op'],'ID проводки'=>$r['id'],
                        'ID счёта'=>$r['account'],'ID валюты'=>$asset,'ID статьи'=>$r['ref'],
                        'ID автора'=>$effective];
                    if ($this->target!=='') $row['ID валюты оценки']=$this->target;
                }
                yield $row;
            }
        }
    }

    /** A split purchase is one row. Never cancel the two directions of a transfer. */
    private function visual(array $hits,array $legs): array
    {
        $sums = $values = $accounts = $refs = $tags = $notes = [];
        $fee = null;
        $kind = $hits[0]['kind'];
        foreach ($legs as $leg) $accounts[$leg['minor']<0 ? 0 : 1] = $this->path($leg['account']);
        foreach ($hits as $r) {
            $asset = $r['asset'];
            $side = $r['minor']<0 ? 0 : 1;
            if ($legs && $r['kind']==='expense') $fee = $r;
            else {
                $kind = $r['kind'];
                $sums[$side][$asset] = bcadd($sums[$side][$asset]??'0',$r['minor'],0);
                if (!$legs) $accounts[$r['account']] = $this->path($r['account']);
                if ($this->target!=='') {
                    $values[$side] ??= [$this->target=>'0'];
                    $value = $values[$side][$this->target];
                    $values[$side][$this->target] = $r['converted']===null || $value===null
                        ? null : bcadd($value,$r['converted'],0);
                }
            }
            if ($r['ref']!==null) $refs[$r['ref']] = $this->path($r['ref']);
            if ($r['note']!=='') $notes[$r['note']] = $r['note'];
            foreach ($r['tags'] as $tag) $tags[$tag] = $this->path($tag);
        }
        if ($legs) ksort($accounts);
        $row = ['Дата и время'=>new DateTimeImmutable(max(array_column($hits,'when')).' UTC'),
            'Вид операции'=>$sums ? self::KINDS[$kind] : 'Комиссия',
            'Счёт'=>implode($legs ? ' → ' : ', ',array_unique($accounts)),
            'Движение'=>$this->display($sums),'Статья'=>implode(', ',$refs),
            'Комиссия'=>$fee ? $this->display([[$fee['asset']=>$fee['minor']]]).' · '.$this->path($fee['account']) : '',
            'Комментарий'=>implode(' · ',$notes),'Теги'=>implode(', ',$tags)];
        if ($this->target!=='') $row += ['Оценка'=>$this->display($values),
            'Оценка комиссии'=>$fee ? $this->display([[$this->target=>$fee['converted']]]) : '','Пересчёт'=>$this->mode];
        return $row;
    }

    private function display(array $sides): string
    {
        ksort($sides);
        $parts = [];
        foreach ($sides as $sums) {
            $amounts = [];
            foreach ($sums as $asset=>$minor) {
                $amount = $this->amount((string)$asset,$minor);
                $amounts[] = strtr((string)$amount,['.'=>',','-'=>'−']).' '.$this->assets[$asset]['label'];
            }
            $parts[] = implode(', ',$amounts);
        }
        return implode(' → ',$parts);
    }
}

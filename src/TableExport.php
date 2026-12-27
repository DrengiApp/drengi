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
    private const SHEETS = ['journal'=>'Журнал операций','statement'=>'Выписка','report'=>'Отчёт','balances'=>'Остатки'];
    private Reports $reports;
    private array $objects;
    private array $assets;
    private bool $statement;
    private string $target;
    private string $mode;

    public function __construct(Connection $db,private string $zone,private array $query)
    {
        Problem::check(in_array($query['view']??'',array_keys(self::SHEETS),true)
            && in_array($query['layout']??'',['summary','visual','detail','analysis'],true),'Проверь вид таблицы.');
        Clock::range($query['from']??'',$query['to']??'',$zone);
        $this->reports = new Reports($db,$zone);
        $this->statement = $query['view']==='statement';
        $this->target = $query['target']??'';
        $this->mode = ($query['mode']??'')==='current' ? 'По текущему курсу' : 'На дату операции';
        $priced = $this->target!=='' || ($query['view']==='balances' && $query['layout']==='visual');
        Problem::check(($query['revision']??null)===$this->reports->version()
            && (!$priced || ($query['snapshot']??null)===$this->reports->priceSnapshot()),
            'Операции или курсы изменились. Обнови данные и повтори экспорт.',409);
        $this->objects = $db->fetchAllAssociativeIndexed('SELECT id,name,kind,parent,assigned_to,debt,excluded,hidden,
            timezone(?,through) AS through FROM objects',[$zone]);
        $this->assets = $db->fetchAllAssociativeIndexed('SELECT id,name AS label,scale,hidden,main
            FROM assets ORDER BY main DESC,position,id');
    }

    public function download(string $bookId): StreamedResponse
    {
        $q = $this->query;
        unset($q['offset']);
        $layout = $q['layout'];
        $rows = match ($q['view']) {
            'balances'=>$this->balances($q,$layout),
            'report'=>$this->report($q,$layout),
            default=>$layout==='summary' ? $this->summary($q) : $this->movements($q,$layout),
        };
        $dates = $q['view']==='balances' ? $q['from'] : $q['from'].'-'.$q['to'];
        return TableFile::download($q['format']??'',"Drengi-$bookId-{$q['view']}-$layout-$dates",
            self::SHEETS[$q['view']],$rows);
    }

    private function amount(string $asset,?string $minor): ?Number
    {
        if ($minor===null) return null;
        $scale = $this->assets[$asset]['scale'];
        return new Number(bcdiv($minor,'1'.str_repeat('0',$scale),$scale));
    }

    private function ancestors(?string $id,string $root=''): array
    {
        $parts = [];
        while ($id!==null && isset($this->objects[$id])) {
            Problem::check(!isset($parts[$id]),'Проверь вложенность справочника.');
            $parts[$id] = $this->objects[$id]['name'];
            if ($id===$root) break;
            $id = $this->objects[$id]['parent'];
        }
        return array_reverse($parts,true);
    }

    private function path(?string $id): string
    {
        return implode(' / ',$this->ancestors($id));
    }

    private function balances(array $q,string $layout): \Generator
    {
        $accounts = $q['accounts']??[];
        $zeros = $q['zeros']??false;
        $archive = $q['archive']??false;
        Problem::check($q['from']===$q['to'] && is_bool($zeros) && is_bool($archive) && is_array($accounts) && array_is_list($accounts)
            && $accounts!==[],'Выбери дату и счета для остатков.');
        $byAccount = [];
        foreach ($accounts as $id) {
            Problem::check(is_string($id) && ($this->objects[$id]['kind']??null)==='account' && !isset($byAccount[$id]),
                'Проверь список счетов.');
            $byAccount[$id] = [];
        }
        $target = $this->target;
        $valuation = $target;
        if ($layout==='visual' && $target==='') {
            $valuation = (string)array_find_key($this->assets,static fn($asset)=>$asset['main']);
        }
        $totals = $missing = $net = [];
        foreach ($this->reports->balanceRows($q['from'],$accounts,$valuation) as $r) {
            $id = $r['account'];
            if ($r['minor']==='0' && (!$zeros || (!$archive && $this->assets[$r['asset']]['hidden']))) continue;
            $byAccount[$id][$r['asset']] = $r;
            if ($valuation==='') continue;
            if ($r['missing']!==null) $missing[$id][$this->assets[$r['missing']]['label']] = true;
            else $net[$id] = bcadd($net[$id]??'0',$r['converted'],0);
        }

        $date = ['На дату'=>$q['from']];
        $grand = null;
        foreach ($accounts as $id) {
            $account = $this->objects[$id];
            $parts = $byAccount[$id];
            $gap = implode(', ',array_keys($missing[$id]??[]));
            // One missing quote excludes the whole account from the converted total.
            $value = $gap!=='' ? null : ($net[$id]??'0');
            if ($target==='' && $account['debt']) {
                $parts = array_filter($parts,static fn($p)=>$p['minor']!=='0') ?: $parts;
                $byAccount[$id] = $parts;
            }
            if ($layout==='detail' || $layout==='analysis') {
                $extra = [];
                if ($archive || $layout==='analysis') {
                    $archived = false;
                    foreach ($this->ancestors($id) as $parent=>$_) $archived = $archived || $this->objects[$parent]['hidden'];
                    $extra['Архив'] = $archived?'Да':'Нет';
                }
                // Like movement times, the local clock is already calculated by PostgreSQL.
                $extra['Сверено по'] = $account['through'] ? new DateTimeImmutable($account['through'].' UTC') : null;
                foreach ($parts ?: [['asset'=>'','minor'=>'0','converted'=>'0']] as $part) {
                    $asset = $part['asset'];
                    $row = ['Счёт'=>$this->path($id),'Остаток'=>$asset===''?'—':$this->amount($asset,$part['minor']),
                        'Валюта'=>$this->assets[$asset]['label']??''];
                    if ($target!=='') $row += ['В итог'=>$value===null?null:$this->amount($target,$part['converted']),
                        'Валюта итога'=>$this->assets[$target]['label'],'Без курса'=>$gap];
                    $row += ['Раздел'=>self::section($account,$target===''?$part['minor']:$value)]+$date+$extra;
                    if ($layout==='analysis') $row += ['Папка счёта'=>$this->path($account['parent']),
                        'Долг'=>$account['debt']?'Да':'Нет','Скрытые суммы'=>$account['excluded']?'Да':'Нет',
                        'ID счёта'=>$id,'ID валюты'=>$asset,'ID валюты итога'=>$target,
                        'Остаток в минимальных единицах'=>$asset===''?'':new Number($part['minor'])];
                    yield $row;
                }
                continue;
            }
            if ($target==='') foreach ($parts as $asset=>$part) {
                $totals[$asset] = bcadd($totals[$asset]??'0',$part['minor'],0);
            }
            if ($valuation!=='') {
                $net[$id] = $value;
                if ($value!==null) $grand = bcadd($grand??'0',$value,0);
            }
        }
        if ($layout==='detail' || $layout==='analysis') return;
        if ($layout==='summary') {
            if ($target!=='') $totals[$target] = $grand;
            foreach (array_intersect_key($this->assets,$totals) ?: [''=>[]] as $asset=>$unit) {
                yield ['Остаток'=>$asset===''?'—':$this->amount((string)$asset,$totals[$asset]),
                    'Валюта'=>$unit['label']??'','Счетов в выборке'=>count($accounts)]+$date;
            }
            return;
        }

        // Imported currencies can share both the code and the name. Never overwrite another column.
        $heading = 'Итого в '.$this->assets[$valuation]['label'];
        $columns = [];
        foreach (array_intersect_key($this->assets,$totals) as $asset=>$unit) {
            $name = $unit['label'];
            for ($n=2;isset($columns[$name]) || in_array($name,['Счёт','Уровень',$heading],true);++$n) {
                $name = $unit['label'].' ('.$n.')';
            }
            $columns[$name] = (string)$asset;
        }
        foreach ($accounts as $id) {
            $row = ['Счёт'=>$this->path($id)];
            foreach ($columns as $name=>$asset) {
                $part = $byAccount[$id][$asset]??null;
                $row[$name] = $part ? $this->amount($asset,$part['minor']) : '';
            }
            $row[$heading] = $this->amount($valuation,$net[$id]);
            yield $row;
        }
        $row = ['Счёт'=>$missing && $grand!==null ? 'Итого · пересчёт частичный' : 'Итого'];
        foreach ($columns as $name=>$asset) $row[$name] = $this->amount($asset,$totals[$asset]);
        $row[$heading] = $this->amount($valuation,$grand);
        yield 'total'=>$row;
    }

    private static function section(array $account,?string $minor): string
    {
        if (!$account['debt']) return $account['excluded'] ? 'Скрытые суммы' : 'Счета';
        if ($minor===null) return 'Долги без курса';
        return match (bccomp($minor,'0',0)) {
            1=>'Мне должны',-1=>'Я должен',0=>'Долги с нулевым остатком',
        };
    }

    private function report(array $q,string $layout): \Generator
    {
        Problem::check($this->target!=='' && in_array($q['step']??'',['day','month','year'],true),
            'Проверь валюту и шаг отчёта.');
        $groups = $this->reports->reportRows($q);
        $unit = $this->assets[$this->target]['label'];
        $accounts = ($q['byAccount']??false)===true;
        if ($layout==='detail' || $layout==='analysis') {
            $depth = 0;
            if ($layout==='analysis') foreach ($this->objects as $id=>$item) {
                if (in_array($item['kind'],['category','source'],true)) $depth=max($depth,count($this->ancestors((string)$id)));
            }
            foreach ($groups as $r) {
                $row = ['Период'=>$r['period'],'Вид операции'=>self::KINDS[$r['kind']],
                    'Статья'=>$this->path($r['ref']),'Счёт'=>$this->path($r['account']),
                    'Сумма'=>$this->amount($this->target,$r['minor']),'Валюта'=>$unit,'Движений'=>$r['n'],
                    'Без курса'=>$r['missing']===null ? '' : $this->assets[$r['missing']]['label'],'Пересчёт'=>$this->mode];
                if ($layout==='analysis') {
                    $names = array_values($this->ancestors($r['ref']));
                    for ($i=0;$i<$depth;$i++) $row['Статья · уровень '.($i+1)] = $names[$i]??'';
                    $row += ['Папка счёта'=>$this->path($this->objects[$r['account']]['parent']),
                        'ID статьи'=>$r['ref'],'ID счёта'=>$r['account'],'ID валюты'=>$this->target,
                        'С'=>$q['from'],'По'=>$q['to']];
                }
                yield $row;
            }
            return;
        }

        $titles = ['expense'=>'Расходы','income'=>'Доходы','difference'=>'Разница',
            'transfer'=>'Переводы','exchange'=>'Обмены','net'=>'Изменение с переводами и обменами'];
        $sums = $gaps = $children = [];
        $first = null;
        foreach ($groups as $r) {
            $period = $r['period'];
            $first ??= $period;
            $kind = $r['kind'];
            $keys = [$kind,'net'];
            if ($kind==='income' || $kind==='expense') {
                $keys[] = 'difference';
                if ($layout==='visual') {
                    $parent = $kind;
                    $path = $accounts ? $this->ancestors($r['account']) : $this->ancestors($r['ref'],$q['ref']??'');
                    foreach ($path as $id=>$label) {
                        $key = $kind.':'.$id;
                        $children[$parent][$key] = $label;
                        $keys[] = $parent = $key;
                    }
                    // The direct amount becomes a separate leaf only if the parent has children.
                    $keys[] = 'direct:'.$parent;
                }
            }
            // Each original group contributes once to each subtotal, never through another subtotal.
            foreach ($keys as $key) {
                if ($r['minor']===null) {
                    $gaps[$key][$period][$this->assets[$r['missing']]['label']] = true;
                    continue;
                }
                $n = $kind==='expense' && $key!=='difference' && $key!=='net' ? bcsub('0',$r['minor'],0) : $r['minor'];
                foreach ([$period,'total'] as $column) $sums[$key][$column] = bcadd($sums[$key][$column]??'0',$n,0);
            }
        }
        if ($first===null) return;
        $periods = self::periods($q,$first);
        $amount = function (string $key,string $period) use ($sums,$gaps) {
            $missing = $period==='total' ? isset($gaps[$key]) : isset($gaps[$key][$period]);
            return $this->amount($this->target,$sums[$key][$period]??($missing ? null : '0'));
        };
        if ($layout==='summary') {
            foreach ($periods+['total'=>[$q['from'],$q['to']]] as $period=>[$from,$to]) {
                $row = ['Период'=>$period==='total' ? 'Итого' : (string)$period,'С'=>$from,'По'=>$to,'Валюта'=>$unit];
                foreach ($titles as $key=>$title) $row[$title] = $amount($key,(string)$period);
                $missing = $period==='total' ? ($gaps['net']??[]) : array_intersect_key($gaps['net']??[],[$period=>true]);
                yield $row+['Без курса'=>self::missingPeriods($missing),'Пересчёт'=>$this->mode];
            }
            return;
        }
        $line = function (string $key,string $label,int $level,string $type) use ($accounts,$amount,$periods,$unit,$gaps,$q) {
            $indent = $level ? str_repeat('  ',$level-1).'↳ ' : '';
            $row = [($accounts?'Счёт':'Статья')=>$indent.$label,'Итого'=>$amount($key,'total'),'Валюта'=>$unit];
            foreach ($periods as $period=>$_) $row[$period] = $amount($key,(string)$period);
            return $row+['Уровень'=>$level,'Вид строки'=>$type,'Без курса'=>self::missingPeriods($gaps[$key]??[]),
                'Пересчёт'=>$this->mode,'С'=>$q['from'],'По'=>$q['to']];
        };
        $walk = function (string $key,string $label,int $level) use (&$walk,$children,$sums,$gaps,$line,$accounts): \Generator {
            $below = $children[$key]??[];
            yield $line($key,$label,$level,!$level?'Итог':($below?'Группа':($accounts?'Счёт':'Статья')));
            if (!$below) return;
            $direct = 'direct:'.$key;
            if (isset($sums[$direct]) || isset($gaps[$direct])) $below[$direct]=$label.' · напрямую';
            uksort($below,static fn($a,$b)=>bccomp($sums[$b]['total']??'0',$sums[$a]['total']??'0',0));
            foreach ($below as $child=>$name) yield from $walk($child,$name,$level+1);
        };
        if (!isset($sums['transfer']) && !isset($sums['exchange']) && !isset($gaps['transfer']) && !isset($gaps['exchange'])) {
            unset($titles['transfer'],$titles['exchange'],$titles['net']);
        }
        foreach ($titles as $key=>$title) yield from $walk($key,$title,0);
    }

    private static function missingPeriods(array $gaps): string
    {
        $labels = [];
        foreach ($gaps as $period=>$currencies) $labels[] = $period.' · '.implode(', ',array_keys($currencies));
        return implode(' / ',$labels);
    }

    /** Match the chart, including empty periods and clipped first/last buckets. */
    private static function periods(array $q,string $first): array
    {
        $from = $q['step']==='year' && $q['from']==='1900-01-01' ? $first.'-01-01' : $q['from'];
        $periods = [];
        while ($from<=$q['to']) {
            $day = Clock::day($from);
            [$key,$end] = match ($q['step']) {
                'year'=>[$day->format('Y'),$day->format('Y-12-31')],
                'month'=>[$day->format('Y-m'),$day->format('Y-m-t')],
                'day'=>[$from,$from],
            };
            $periods[$key] = [$from,min($end,$q['to'])];
            Problem::check(count($periods)<=201,'Выбери более крупный шаг отчёта.');
            $from = Clock::day($end)->modify('+1 day')->format('Y-m-d');
        }
        return $periods;
    }

    private function summary(array $q): \Generator
    {
        $start = isset($q['after']) || isset($q['since']) ? Clock::cutoff($q['after']??$q['since'])->modify('+1 second')
            ->setTimezone(Clock::zone($this->zone))->format(Clock::FORMAT) : $q['from'];
        $period = isset($q['timeBasis']) ? ['С'=>$q['fromAt'],'До, не включая'=>$q['beforeAt'],
            'Отбор'=>$q['timeBasis']==='wall'?'По часам записи':'По моменту'] : ['С'=>$start,'По'=>$q['to']];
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
        if (isset($q['recordedZone'])) $filters['Пояс записи']=$q['recordedZone'];
        if (isset($q['recordedOffset'])) $filters['Смещение от UTC']=$q['recordedOffset'];
        foreach (['account'=>'Счёт','ref'=>'Статья','tag'=>'Тег','author'=>'Автор'] as $key=>$label) {
            if (($q[$key]??'')!=='') $filters[$label] = $this->path($q[$key]);
        }
        if (!empty($q['exactRef']) && isset($filters['Статья'])) $filters['Статья'] .= ' (без вложенных)';
        if (isset($q['exceptions'])) $filters['Исключительные операции']=$q['exceptions']==='only'?'Только они':'Исключены';
        if (!empty($q['type'])) $filters['Тип всей операции'] = self::KINDS[$q['type']];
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
                // Preserve local wall time in timezone-free spreadsheet cells.
                $row = ['Дата и время'=>new DateTimeImmutable($r['when'].' UTC')];
                if ($layout==='visual') {
                    $row['Статья'] = ($title ?: $kind).($peer===null ? '' : ($r['minor']<0 ? ' → ' : ' ← ').$this->path($peer));
                } else {
                    $row += ['Вид операции'=>$kind,'Счёт'=>$this->path($r['account']),'Статья'=>$title];
                }
                $row += ['Сумма'=>$this->amount($asset,$r['minor']),'Валюта'=>$this->assets[$asset]['label']];
                if ($this->statement) $row['Остаток'] = $this->amount($asset,$r['running']);
                if ($this->target!=='') $row += ['Оценка'=>$this->amount($this->target,$r['converted']),
                    'Валюта оценки'=>$this->assets[$this->target]['label'],'Пересчёт'=>$this->mode];
                if ($layout==='visual') $row['Счёт']=$this->path($r['account']);
                else $row += ['Встречный счёт'=>$this->path($peer),'Автор'=>$this->path($effective)];
                $row += ['Комментарий'=>$r['note'],'Теги'=>implode(', ',array_map($this->path(...),$r['tags']))];
                if ($layout==='analysis') {
                    $row += ['Год'=>(int)substr($r['when'],0,4),'Месяц'=>substr($r['when'],0,7),'День'=>substr($r['when'],0,10),
                        'Папка счёта'=>$this->path($this->objects[$r['account']]['parent']),
                        'Зачислено'=>$this->amount($asset,$r['minor']>0 ? $r['minor'] : '0'),
                        'Списано'=>$this->amount($asset,$r['minor']<0 ? substr($r['minor'],1) : '0'),
                        'Сумма в минимальных единицах'=>new Number($r['minor']),'Знаков'=>$this->assets[$asset]['scale'],
                        'ID операции'=>$r['op'],'ID проводки'=>$r['id'],
                        'ID счёта'=>$r['account'],'ID валюты'=>$asset,'ID статьи'=>$r['ref']];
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
                if ($amount===null) return '';
                $amounts[] = strtr((string)$amount,['.'=>',','-'=>'−']).' '.$this->assets[$asset]['label'];
            }
            $parts[] = implode(', ',$amounts);
        }
        return implode(' → ',$parts);
    }
}

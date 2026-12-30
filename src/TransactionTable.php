<?php
declare(strict_types=1);

namespace Drengi;

/** Drebedengi simple import, analytical tables and delimited bank statements. */
final class TransactionTable
{
    private const SIMPLE = ['amount','asset','ref','account','date','note','user','group'];
    private const PAIRS = ['перевод'=>'transfer','перемещение'=>'transfer','transfer'=>'transfer',
        'обмен'=>'exchange','обмен валют'=>'exchange','exchange'=>'exchange'];
    private const HEADERS = [
        'date'=>['дата','дата и время','дата время','дата операции','дата и время операции','дата проведения','дата транзакции','date','datetime','timestamp','operation date','transaction date','date time'],
        'time'=>['время','время операции','time'],
        'zone'=>['часовой пояс','пояс','timezone','time zone','zone','offset','смещение'],
        'amount'=>['сумма','сумма операции','сумма платежа','сумма (-)','сумма списания','количество','sum','amount','value'],
        'asset'=>['валюта','код валюты','валюта операции','валюта платежа','код валюты (-)','валюта списания','currency','asset','currency code'],
        'account'=>['счет','наименование счета','счет откуда','счет списания','откуда','счет отправителя','место хранения','кошелек','account','from','from account','place'],
        'ref'=>['категория','статья','категория расходов','статья расходов','категория расхода','категория доходов','источник','источник доходов','источник дохода','категория или источник','категория / источник','категория/источник','category','object','source','ref'],
        'source'=>['источник','источник дохода','источник доходов','категория доходов','source'],
        'note'=>['описание','комментарий','комментарии','примечание','назначение платежа','операция','описание операции','comment','note','memo','description'],
        'type'=>['тип','тип операции','вид операции','type','kind'],
        'debit'=>['расход','расходы','дебет','списание','сумма-расход','debit','expense','withdrawal'],
        'credit'=>['доход','приход','доходы','кредит','поступление','зачисление','сумма-доход','credit','income','deposit'],
        'to'=>['счет куда','счет зачисления','куда','счет получателя','to','to account','destination'],
        'amountIn'=>['сумма (+)','сумма зачисления','сумма получения','amount in','to amount'],
        'assetIn'=>['код валюты (+)','валюта зачисления','валюта получения','currency in','to currency'],
        'tags'=>['теги','метки','tags','тег'],
        'group'=>['группа','группа операций','id группы','group','group id'],
        'user'=>['пользователь','логин','автор','user','author'],
        'accountId'=>['id счета','id счета откуда','account id','place id'],
        'toId'=>['id счета куда','to account id'],
        'assetId'=>['id валюты','currency id'],
        'refId'=>['id категории','id источника','category id','object id'],
    ];
    private array $catalog = [];
    private bool $dateOnly = false;
    private bool $multi = false;
    private array $simpleAccounts = [];
    private TransactionSpreadsheet|TransactionOds|null $sheet = null;

    public function __construct(private TransactionFile $file, private string $zone, private ?array $columns=null) {}

    public function zip(\ZipArchive $zip, array $names): void
    {
        Problem::check(count($names)<=64,'Слишком много таблиц в одном архиве.');
        $tables = [];
        foreach ($names as $name) {
            if (preg_match('/\.(?:txt|csv|tsv)$/iD',$name)) $tables[] = $name;
            else $this->file->warnings[] = 'Пропущен файл '.basename($name).'.';
        }
        Problem::check((bool)$tables,'В ZIP нет таблиц CSV, TSV или TXT.');
        $this->multi = count($tables)>1;
        // The analytical export can place account and currency references after the transactions.
        foreach ([true,false] as $dictionary) {
            foreach ($tables as $name) {
                $kind = self::fileKind($name);
                if ($dictionary!==in_array($kind,['account_category','currency','expense_category','income_category'],true)) continue;
                Problem::check($zip->statName($name)['size']<=BookArchive::MAX_ZIP,'Таблица в ZIP больше 64 МиБ.');
                $contents = $zip->getFromName($name);
                Problem::check(is_string($contents),'Не удалось прочитать таблицу.');
                if (trim($contents)!=='') $this->table(basename($name),$contents);
                unset($contents);
            }
        }
    }

    private static function fileKind(string $name): string
    {
        $base = TransactionFile::key(pathinfo($name,PATHINFO_FILENAME));
        return match (true) {
            (bool)preg_match('/account_category|справочник счетов|^счета$/u',$base)=>'account_category',
            (bool)preg_match('/expense_category|категории расходов/u',$base)=>'expense_category',
            (bool)preg_match('/income_category|категории доходов|источники доходов/u',$base)=>'income_category',
            (bool)preg_match('/^currenc(y|ies)|^валюты/u',$base)=>'currency',
            (bool)preg_match('/^(expense|расход)/u',$base)=>'expense',
            (bool)preg_match('/^(income|доход)/u',$base)=>'income',
            (bool)preg_match('/^(exchange|обмен)/u',$base)=>'exchange',
            (bool)preg_match('/^(transfer|перевод|перемещ)/u',$base)=>'transfer',
            default=>'',
        };
    }

    private static function records(string $text): \Generator
    {
        $stream = fopen('php://temp','w+b');
        try {
            Problem::check(fwrite($stream,$text)===strlen($text),'Не удалось прочитать таблицу.');
            rewind($stream);
            $n = 0;
            $delimiter = null;
            while (($raw=fgets($stream,131074))!==false) {
                $start = ++$n;
                if (trim($raw)==='') continue;
                if (!$delimiter && preg_match('/^sep=([;,\t])\s*$/iD',$raw,$m)) { $delimiter=$m[1]; continue; }
                if (!$delimiter && strpbrk($raw,";,\t")===false && $start<=20) continue;
                $quotes = substr_count($raw,'"');
                while ($quotes%2) {
                    $part = fgets($stream,131074);
                    Problem::check($part!==false && strlen($raw)+strlen($part)<=131072,"Строка $start. Проверь кавычки.");
                    $raw .= $part;
                    $quotes += substr_count($part,'"');
                    ++$n;
                }
                Problem::check(strlen($raw)<=131072,"Строка $start слишком длинная.");
                if (!$delimiter) {
                    $max = 1;
                    foreach ([';',"\t",','] as $separator) {
                        $width = count(str_getcsv($raw,$separator,'"',''));
                        if ($width>$max) { $max=$width; $delimiter=$separator; }
                        if ($separator!==',' && $width>=5) break;
                    }
                    Problem::check((bool)$delimiter,'Ожидается таблица с разделителем «;», запятой или табуляцией.');
                }
                $values = str_getcsv($raw,$delimiter,'"','');
                Problem::check(count($values)<=128,"Строка $start. Слишком много столбцов.");
                yield $start=>array_map(static fn($v)=>trim($v??''),$values);
            }
        } finally { fclose($stream); }
    }

    private function fields(array $first, string $basis): array
    {
        $labels = array_map(static fn($v)=>str_replace('_',' ',TransactionFile::key($v)),$first);
        $roles = [];
        $split = array_intersect($labels,array_diff(self::HEADERS['ref'],self::HEADERS['source']));
        foreach ($labels as $label) {
            if ($split && in_array($label,self::HEADERS['source'],true)) {
                $roles[] = in_array('source',$roles,true)?'':'source';
                continue;
            }
            $role = '';
            foreach (self::HEADERS as $key=>$options) {
                if (in_array($label,$options,true) && !in_array($key,$roles,true)) { $role=$key; break; }
            }
            $roles[] = $role;
        }
        $numeric = is_numeric(str_replace([',',' '],['.',''],$first[0]));
        $header = !$numeric && (in_array('date',$roles,true) || count(array_filter($roles))>=2);
        if (!$header) {
            $roles = match ($basis) {
                'expense','income'=>['ref','user','date','note','assetId','refId','amount','accountId'],
                'transfer'=>['to','account','amount','user','date','note','assetId','accountId','toId'],
                'exchange'=>['account','amount','amountIn','asset','assetIn','accountId','user','date'],
                'account_category'=>['account','accountId'],
                'currency'=>['asset','','assetId'],
                'expense_category','income_category'=>['ref','refId'],
                default=>self::SIMPLE,
            };
            if ($numeric) $roles = self::SIMPLE;
            $roles = array_slice(array_pad($roles,count($first),''),0,count($first));
        }
        if (!$this->multi && $this->columns!==null) {
            $roles = $this->columns['roles']??null;
            $header = $this->columns['header']??null;
            Problem::check(is_bool($header) && is_array($roles) && array_is_list($roles)
                && count($roles)===count($first) && array_all($roles,static fn($r)=>is_string($r) && ($r===''||isset(self::HEADERS[$r])))
                && count(array_unique(array_filter($roles)))===count(array_filter($roles)), 'Проверь назначение столбцов.');
        }
        if (!$this->multi) {
            $sample = array_map(static fn($v)=>mb_substr($v,0,100),$first);
            $this->file->columns = compact('sample','header','roles');
        }
        return [$header,$roles,$labels];
    }

    public function table(string $name, string $text): void
    {
        if (str_starts_with($text,"\xFF\xFE") || str_starts_with($text,"\xFE\xFF")) {
            $text = mb_convert_encoding(substr($text,2),'UTF-8',str_starts_with($text,"\xFF")?'UTF-16LE':'UTF-16BE');
        } elseif (!mb_check_encoding($text,'UTF-8')) {
            $text = mb_convert_encoding($text,'UTF-8','Windows-1251');
            $this->file->warnings[] = 'Таблица прочитана в Windows-1251. Проверь названия.';
        }
        if (str_starts_with($text,"\xEF\xBB\xBF")) $text = substr($text,3);
        Problem::check(!str_contains($text,"\0"),'Нужен текстовый файл CSV, TSV или TXT.');
        $text = str_replace(["\r\n","\r"],"\n",$text);
        $this->parse($name,static fn()=>self::records($text));
    }

    public function spreadsheet(TransactionSpreadsheet|TransactionOds $sheet): void
    {
        $this->sheet = $sheet;
        $this->file->format = $sheet instanceof TransactionOds ? 'ODS' : 'Excel';
        $this->parse('', $sheet->rows(...));
        $this->file->sheets = $sheet->sheets;
        if (!$this->file->count && count($sheet->sheets)>1) $this->file->row('—',[],'В этом листе нет операций. Выбери другой лист.');
        if ($sheet instanceof TransactionSpreadsheet && $sheet->corrected) $this->file->warnings[] = 'Убрана погрешность Excel в суммах · '.$sheet->corrected;
        if ($sheet->formulas) $this->file->warnings[] = 'Формулы не вычисляются. Проверь сохранённые в файле значения.';
    }

    private function parse(string $name, callable $read): void
    {
        $basis = self::fileKind($name);
        $records = $read();
        while ($records->valid() && count($records->current())===1) $records->next();
        if (!$records->valid()) return;
        $start = $records->key();
        [$header,$roles,$labels] = $this->fields($records->current(),$basis);
        if (!$this->multi && in_array('date',$roles,true) && in_array($basis,['account_category','currency','income_category','expense_category'],true)) $basis='';
        $dictionary = match($basis) {
            'account_category'=>'account','currency'=>'asset','income_category'=>'source','expense_category'=>'category',
            default=>'',
        };
        if (!$dictionary && $header && !in_array('date',$roles,true) && $this->multi) {
            $this->file->warnings[] = 'Пропущена таблица без даты · '.$name;
            return;
        }
        $simple = array_slice($roles,0,5)===array_slice(self::SIMPLE,0,5)
            && !array_intersect($roles,['type','to','toId','amountIn','assetIn','debit','credit','source'])
            && (!$header || !array_intersect(['категория расходов','категория доходов','источник доходов'],$labels));
        $standard = $simple && !$header && !$this->columns && !$this->sheet;
        $this->simpleAccounts = [];
        if ($simple) {
            $basis = '';
            if (!$this->multi) $this->file->format = 'Простой формат Дребеденег';
            // The lookahead must not replace the first row's cell types or currencies.
            $accounts = $this->sheet ? (clone $this->sheet)->rows() : $read();
            foreach ($accounts as $line=>$values) {
                if ($line<$start || ($line===$start && $header)) continue;
                if (($values[3]??'')!=='') $this->simpleAccounts[TransactionFile::key($values[3])] = true;
            }
        } elseif ($header && !$dictionary) {
            if (!$this->multi && !array_intersect(['accountId','assetId','refId','toId'],$roles)) $basis='';
            if (!in_array('source',$roles,true)) {
                $ref = array_search('ref',$roles,true);
                $column = $ref===false ? '' : $labels[$ref];
                if ($column==='категория расходов') $basis = 'expense';
                if (in_array($column,['категория доходов','источник доходов'],true)) $basis = 'income';
                if (in_array('код валюты (+)',$labels,true) && in_array('assetIn',$roles,true)) $basis = 'exchange';
            }
        }
        // Detailed statements list the two signed postings separately, without a destination column.
        $detailed = $header && !array_diff(['type','account','date','amount','asset'],$roles)
            && !array_intersect(['to','toId','amountIn','assetIn','debit','credit','source','group'],$roles);
        $amountColumn = $detailed && $this->sheet instanceof TransactionSpreadsheet ? array_search('amount',$roles,true) : false;
        $totals = false;
        $pending = null;
        while ($records->valid()) {
            $n = $records->key();
            $values = $records->current();
            $currencies = $this->sheet instanceof TransactionOds ? $this->sheet->currencies : [];
            if ($amountColumn!==false && isset($values[$amountColumn])) {
                $values[$amountColumn] = $this->sheet->amount($amountColumn,$values[$amountColumn]);
            }
            $records->next();
            if ($header) { $header=false; continue; }
            $line = ($this->multi ? $name.' · ' : '').$n;
            $r = [];
            foreach ($roles as $i=>$role) if ($role!=='') $r[$role]=$values[$i]??'';
            foreach ($currencies as $i=>$currency) {
                $field = match ($roles[$i]??'') {
                    'amount','credit','debit'=>'asset', 'amountIn'=>'assetIn', default=>null,
                };
                if ($field!==null && ($r[$field]??'')==='') $r[$field]=$currency;
            }
            if ($dictionary) {
                $field = in_array($dictionary,['category','source'],true)?'ref':$dictionary;
                $id = $r[$field.'Id']??'';
                if ($id!=='' && ($r[$field]??'')!=='') {
                    Problem::check(!isset($this->catalog[$dictionary][$id]) || $this->catalog[$dictionary][$id]===$r[$field],
                        "Строка $line. Повтор идентификатора справочника.");
                    $this->catalog[$dictionary][$id]=$r[$field];
                }
                continue;
            }
            $invalid = count($values)>count($roles) && array_filter(array_slice($values,count($roles)),static fn($s)=>$s!=='');
            if ($standard && count($values)<=8) {
                foreach (self::SIMPLE as $i=>$role) $r[$role]=$values[$i]??'';
                $invalid = false;
            }
            if ($pending && count($pending['rows'])===1 && $simple && $r['ref']!=='' && $pending['r']['ref']!==''
                && TransactionFile::key($r['account'])===TransactionFile::key($pending['r']['ref'])
                && TransactionFile::key($r['ref'])===TransactionFile::key($pending['r']['account'])) {
                $this->emit($pending['number'].' + '.$n,[$pending['r'],$r],$basis,true,$invalid||$pending['invalid']);
                $pending = null;
                continue;
            }
            $group = $r['group']??'';
            $leg = null;
            if ($detailed) {
                $type = TransactionFile::key($r['type']);
                $totals = ($type==='итого' || ($totals && $type==='')) && $r['amount']!=='' && $r['asset']!==''
                    && count(array_filter($values,'strlen'))===($type===''?2:3);
                if (isset(self::PAIRS[$type]) && ($r['ref']??'')==='') {
                    $kind = self::PAIRS[$type];
                    $leg = [$kind,$r['date'],$r['time']??'',$r['zone']??'',$r['user']??'',
                        TransactionFile::key($kind==='transfer'?$r['asset']:$r['account'])];
                }
            }
            if ($pending && (($leg!==null && $pending['leg']===$leg)
                || ($group!=='' && $group!=='0' && ($pending['r']['group']??null)===$group))) {
                Problem::check(count($pending['rows'])<10000,'Слишком много позиций в группе.');
                $pending['rows'][] = $r;
                $pending['end'] = '–'.$n;
                $pending['invalid'] = $invalid || $pending['invalid'];
                continue;
            }
            if ($pending) $this->emit($pending['number'].$pending['end'],$pending['rows'],$basis,$pending['leg']!==null,$pending['invalid']);
            $pending = $totals ? null : ['r'=>$r,'rows'=>[$r],'number'=>$line,'end'=>'','invalid'=>$invalid,'leg'=>$leg];
        }
        if ($pending) $this->emit($pending['number'].$pending['end'],$pending['rows'],$basis,$pending['leg']!==null,$pending['invalid']);
        if ($this->dateOnly) {
            $this->file->warnings[] = 'Для дат без времени выбрано начало дня.';
            $this->dateOnly = false;
        }
    }

    private function date(array $row): array
    {
        $date = $row['date']??'';
        $time = $row['time']??'';
        $text = $this->sheet?->date($date,$time)??trim($date.' '.$time);
        $text = preg_replace('/^(\d{2})[.\/](\d{2})[.\/](\d{4}),?/D','$3-$2-$1',$text);
        $text = preg_replace('/(?<=:\d\d)\.0+(?=$|Z|[+-])/D','',$text);
        $text = preg_replace('/\s+(?=Z$|[+-]\d\d:?\d\d$)/D','',$text);
        if (preg_match('/^\d{10}$/D',$text)) $text = gmdate('Y-m-d\TH:i:s\Z',(int)$text);
        $dayOnly = preg_match('/^\d{4}-\d\d-\d\d$/D',$text);
        if ($dayOnly) {
            $this->dateOnly = true;
            $text .= ' 00:00:00';
        }
        $text = preg_replace('/([ T]\d\d:\d\d)(?=$|Z|[+-])/D','$1:00',$text);
        $zone = $this->zone;
        if (!preg_match('/(?:Z|[+-]\d\d:?\d\d)$/D',$text) && ($row['zone']??'')!=='') {
            $given = $row['zone'];
            if (preg_match('/^(Z|[+-]\d\d:?\d\d)$/D',$given)) $text .= $given;
            else $zone = Clock::zone($given)->getName();
        }
        [$wall,$moment] = Clock::imported($text,$zone);
        if (preg_match('/(?:Z|[+-]\d\d:?\d\d)$/D',$text)) $zone='archive';
        Clock::day(substr($wall,0,10));
        $floating = !$dayOnly && $zone!=='archive' && ($row['zone']??'')==='';
        return compact('wall','moment','zone','floating');
    }

    private function money(string $amount, string $currency, ?string $currencyId=null): array
    {
        $amount = str_replace('−','-',preg_replace('/[\s\x{00a0}\x{202f}]+/u','',$amount));
        if (preg_match('/^([-+]?[0-9.,]+)([\p{L}€$₽₿]+)$/uD',$amount,$m)) {
            $amount = $m[1];
            $currency = $currency?:$m[2];
        }
        if (str_contains($amount,',') && str_contains($amount,'.')) {
            if (preg_match('/^[+-]?\d{1,3}(,\d{3})+\.\d+$/D',$amount)) $amount=str_replace(',','',$amount);
            elseif (preg_match('/^[+-]?\d{1,3}(\.\d{3})+,\d+$/D',$amount)) $amount=str_replace('.','',$amount);
        }
        Problem::check(preg_match('/^([+-]?)(\d{1,20})(?:[.,](\d{1,18}))?$/D',$amount,$m)===1,
            'Проверь сумму и десятичный разделитель.');
        $fraction = rtrim($m[3]??'','0');
        $scale = strlen($fraction);
        $minor = ltrim($m[2].$fraction,'0');
        Problem::check($minor!=='','Нулевая сумма.');
        if ($m[1]==='-') $minor='-'.$minor;
        $currency = $currency ?: ($this->catalog['asset'][$currencyId??'']??'');
        $code = match (TransactionFile::key($currency)) {
            'руб','руб.','рубль','рубли','рублей','р.','₽','rur'=>'RUB',
            'лв','лв.'=>'BGN',
            'евро','€'=>'EUR','доллар','доллары','долл.','$','us$'=>'USD','₿'=>'BTC',
            default=>strtoupper($currency),
        };
        $name = $currency ?: ($currencyId ? "Валюта №$currencyId" : 'Валюта не указана');
        $asset = $this->file->item('asset',$name,['code'=>$code,'scale'=>max(2,$scale),
            'missing'=>$currency===''],$currencyId!==''?$currencyId:null);
        return compact('asset','minor','scale');
    }

    private function account(string $name, ?string $id): string
    {
        $name = $name ?: ($this->catalog['account'][$id??'']??'');
        return $this->file->item('account',$name ?: ($id ? "Счёт №$id" : 'Счёт не указан'),
            ['missing'=>$name===''],$id!==''?$id:null);
    }

    private function line(array $r, string $basis, bool $pair): array
    {
        $when = $this->date($r);
        $type = TransactionFile::key($r['type']??'');
        $kind = match ($type) {
            'расход','расходы','списание','expense','debit'=>'expense',
            'доход','доходы','зачисление','приход','income','credit'=>'income',
            ''=>$basis,
            default=>self::PAIRS[$type]??throw new Problem('Неизвестный вид операции. Проверь столбец типа.'),
        };
        $amount = $r['amount']??'';
        $debit = !preg_match('/^(?:[+-]?0+(?:[.,]0+)?)?$/D',$r['debit']??'');
        $credit = !preg_match('/^(?:[+-]?0+(?:[.,]0+)?)?$/D',$r['credit']??'');
        if ($debit || $credit) {
            Problem::check(!($debit && $credit) && $amount==='','Укажи одну сумму списания или зачисления.');
            $kind = $debit?'expense':'income';
            $amount = $debit?$r['debit']:$r['credit'];
        }
        $money = $this->money($amount,$r['asset']??'',$r['assetId']??null);
        $account = $this->account($r['account']??'',$r['accountId']??null);
        $note = $r['note']??'';
        $tags = [];
        foreach (preg_split('/[,;|]/u',$r['tags']??'') as $tag) {
            $tag = trim($tag,"[] \t");
            if ($tag!=='') $tags[]=$this->file->item('tag',$tag,['tagColumn'=>true]);
        }
        $line = $when+$money+compact('account')+$this->file->notes->imported($note,$tags,$this->file->tagMode,
            fn($name)=>$this->file->item('tag',$name));
        $to = $r['to']??'';
        $ref = $r['ref']??'';
        if (isset($r['source'])) {
            Problem::check($r['source']==='' || $ref==='','Одновременно заполнены категория и источник дохода.');
            if ($r['source']!=='') {
                Problem::check($kind!=='expense' && $money['minor'][0]!=='-','Источник дохода указан для расхода.');
                $kind='income';
                $ref=$r['source'];
            } elseif ($ref!=='' && !$kind) $kind='expense';
        }
        if ($pair) {
            if (!$kind) $kind = TransactionFile::key($ref)===TransactionFile::key($r['account'])?'exchange':'transfer';
            return [$line+['kind'=>$kind,'ref'=>null]];
        }
        if ($to!=='' || ($r['toId']??'')!=='') $kind = 'transfer';
        if ($kind==='exchange' || $kind==='transfer') {
            if ($kind==='transfer') {
                $to = $to ?: $ref;
                Problem::check($to!=='' || ($r['toId']??'')!=='','Нет встречного счёта перевода.');
                $destination = $this->account($to,$r['toId']??null);
            } else $destination = $account;
            $other = $r['amountIn']??'';
            $unit = $r['assetIn']??'';
            Problem::check($unit==='' || $unit===($r['asset']??'') || $other!=='','Укажи сумму зачисления в другой валюте.');
            $in = $other===''?$money:$this->money($other,$unit?:($r['asset']??''),$unit===''?($r['assetId']??null):null);
            $line['minor'] = '-'.ltrim($money['minor'],'-');
            $in['minor'] = ltrim($in['minor'],'-');
            $line += ['kind'=>$kind,'ref'=>null];
            return [$line,$in+['account'=>$destination]+$line];
        }
        Problem::check($ref==='' || !isset($this->simpleAccounts[TransactionFile::key($ref)]),
            'Вместо статьи указан счёт. Проверь вторую строку перевода.');
        if (!$kind) $kind = $money['minor'][0]==='-'?'expense':'income';
        $refKind = $kind==='expense'?'category':'source';
        $id = $r['refId']??'';
        if ($ref==='') $ref = $this->catalog[$refKind][$id]??'';
        $defaultName = DefaultArticles::NAMES[$refKind];
        if ($ref==='' && $id==='') {
            $ref = $this->file->item($refKind,$defaultName,[
                'is_default'=>true,'path'=>$kind==='expense'?'Категория не указана':'Источник не указан',
            ]);
        } else {
            $ref = $this->file->item($refKind,$ref!==''?$ref:"Статья №$id",[
                'missing'=>$ref==='',
                'fallback'=>$id==='' && TransactionFile::key($ref)===TransactionFile::key($defaultName),
            ],$id!==''?$id:null);
        }
        $line['minor'] = ($kind==='expense'?'-':'').ltrim($money['minor'],'-');
        return [$line+compact('ref','kind')];
    }

    private function emit(string $number, array $rows, string $basis, bool $pair, bool $invalid): void
    {
        $lines = [];
        $error = null;
        $sample = '';
        try {
            Problem::check(!$invalid,'Лишние поля. Проверь столбцы и кавычки.');
            if ($pair) Problem::check(count($rows)===2,count($rows)===1
                ? 'Нет второй строки перевода или обмена.' : 'Несколько вариантов связи перевода или обмена.');
            foreach ($rows as $r) array_push($lines,...$this->line($r,$basis,$pair));
            if ($pair && $lines[0]['minor'][0]!=='-') $lines = array_reverse($lines);
        } catch (Problem $problem) {
            $error = $problem->getMessage();
            $values = $r??$rows[0];
            unset($values['user']);
            $sample = mb_substr(implode(' · ',array_filter($values,static fn($v)=>$v!=='')),0,220);
        }
        $this->file->row($number,$lines,$error,$sample);
    }
}

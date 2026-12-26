<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Keys such as i2 identify source values. Only the server resolves them into book IDs. */
final class TransactionMap
{
    public array $items = [];
    public array $proposed = [];
    private PostingRules $rules;
    private array $tagNames=[];

    public function __construct(Connection $db, string $zone, array $source, array $choices)
    {
        Problem::check(!array_diff_key($choices,$source),'Набор столбцов или справочников изменился. Проверь файл заново.',409);
        $objects = $db->fetchAllAssociativeIndexed("SELECT id,kind,name,parent,debt,hidden,excluded FROM objects WHERE kind<>'author'");
        $assets = $db->fetchAllAssociativeIndexed('SELECT id,name,code,hidden,crypto,instrument FROM assets');
        $instruments = null;
        $paths = $names = $codes = $taken = [];
        foreach ($objects as $id=>$o) {
            $path = $o['name'];
            $hidden = $o['hidden'];
            for ($next=$o['parent'];$next!==null;$next=$objects[$next]['parent']) {
                $path = $objects[$next]['name'].' / '.$path;
                $hidden = $hidden || $objects[$next]['hidden'];
            }
            $name = $o['kind']==='tag' ? TagNotes::key($o['name']) : TransactionFile::key($o['name']);
            $key = $o['kind'].(int)$o['debt'];
            if ($o['kind']==='tag' || ($o['parent']===null && !$o['excluded'])) $taken[$key][$name] = true;
            if ($hidden && $o['kind']!=='tag') continue;
            $names[$key][$name][] = (string)$id;
            $paths[$key][$o['kind']==='tag' ? TagNotes::key($path) : TransactionFile::key($path)][] = (string)$id;
        }
        foreach ($assets as $id=>$a) {
            $code = strtoupper($a['code']);
            $name = TransactionFile::key($a['name']);
            $taken['asset'.$code][$name] = true;
            if ($a['hidden']) continue;
            $codes[$code][] = (string)$id;
            $names['asset'][$name][] = (string)$id;
        }
        $sources = [];
        foreach ($source as $item) {
            if ($item['is_default']??false) continue;
            $key = $item['kind'].(int)($item['debt']??false);
            $sources[$key][TransactionFile::key($item['name'])][] = $item['path'];
        }
        $new = [];
        foreach ($source as $id=>$item) {
            $kind = $item['kind'];
            $name = $kind==='tag' ? TagNotes::key($item['name']) : TransactionFile::key($item['name']);
            $isAsset = $kind==='asset';
            $code = strtoupper($item['code']??'');
            $key = $isAsset?'asset':$kind.(int)($item['debt']??false);
            $ambiguous = false;
            if ($item['is_default']??false) {
                $matches = [DefaultArticles::id($db,$kind)];
            } elseif ($kind==='tag') {
                // Table exports include the complete path in the separate tags column.
                $matches = $names[$key][$name]??(!empty($item['tagColumn']) ? ($paths[$key][$name]??[]) : []);
            } elseif ($isAsset) {
                $byCode = $codes[$code]??[];
                $byName = $names['asset'][$name]??[];
                if (isset($item['crypto']) && $byCode) {
                    $byCode = array_values(array_filter($byCode,fn($id)=>$assets[$id]['crypto']===$item['crypto']
                        && (!isset($item['instrument']) || $assets[$id]['instrument']===$item['instrument'])));
                    if (!$byCode) $ambiguous = true;
                }
                $matches = array_values(array_intersect($byCode,$byName)) ?: $byCode;
                if (!$matches && $byName) $ambiguous = true;
            } else {
                $path = TransactionFile::key($item['path']);
                $same = $sources[$key][$name];
                $matches = $paths[$key][$path]??$names[$key][$name]??[];
                // Two separate branches called "Cash" must not silently become one account.
                $ambiguous = count($same)>1 && (!isset($paths[$key][$path]) || $item['path']===$item['name']);
            }
            $default = match (true) {
                ($item['missing']??false), $ambiguous, count($matches)>1=>'@choose',
                count($matches)===1=>$matches[0],
                $item['fallback']??false=>DefaultArticles::id($db,$kind),
                default=>'@new',
            };
            $choice = $choices[$id]??[];
            Problem::check(is_array($choice) && is_string($choice['target']??$default),'Проверь сопоставление.');
            $target = $choice['target']??$default;
            $name = trim($choice['name']??(($item['missing']??false)?'':$item['name']));
            $draft = compact('kind','name');
            if ($isAsset) {
                Problem::check(is_string($choice['code']??$code),'Проверь код валюты.');
                $draft += ['code'=>strtoupper(trim($choice['code']??$code)), 'scale'=>$choice['scale']??$item['scale']];
                if (isset($choice['crypto']) || isset($item['crypto'])) $draft['crypto']=$choice['crypto']??$item['crypto'];
                if (array_key_exists('instrument',$item) && $draft['code']===$code && $draft['crypto']===$item['crypto']) {
                    // The archive has already been resolved, including any explicit network.
                    $draft['instrument']=$item['instrument'];
                    $draft['auto_rate']=$item['auto_rate'];
                } else {
                    $instruments??=new ImportInstruments($db);
                    $draft=$instruments->resolve($draft);
                }
            } elseif ($kind==='account') {
                $draft['debt'] = $item['debt']??false;
                if (($item['description']??'')!=='') $draft['description']=$item['description'];
            }
            $error = null;
            if ($target==='@new') {
                $unique = $key.($draft['code']??'');
                $normalized = $kind==='tag' ? TagNotes::key($name) : TransactionFile::key($name);
                if ($name==='' || mb_strlen($name)>64 || str_contains($name,"\0")) {
                    $error = 'Введи название до 64 знаков.';
                } elseif ($kind==='tag' && !TagNotes::valid($name)) {
                    $error = 'Введи название тега без квадратных скобок и переносов строк.';
                } elseif ($isAsset && (!preg_match('/^[A-Z0-9._-]{1,18}$/D',$draft['code'])
                    || !is_int($draft['scale']) || $draft['scale']<0 || $draft['scale']>18 || !is_bool($draft['crypto']))) {
                    $error = 'Проверь код валюты и точность от 0 до 18.';
                } elseif (isset($taken[$unique][$normalized])) {
                    $error = 'Уже есть в справочнике. Выбери запись или задай другое имя.';
                } elseif (isset($new[$unique][$normalized]) && $this->proposed[$new[$unique][$normalized]]!==$draft) {
                    $error = 'Уточни название. В файле уже создаётся такая запись с другими параметрами.';
                } else {
                    $into = $new[$unique][$normalized] ??= '@'.$id;
                    $this->proposed[$into] = $draft;
                }
            } elseif ($target==='@choose') {
                $error = $ambiguous || count($matches)>1 ? 'Неоднозначное совпадение. Выбери соответствие.' : 'Выбери соответствие.';
            } elseif ($target!=='@skip') {
                Problem::check($isAsset?isset($assets[$target]):($objects[$target]['kind']??null)===$kind,
                    'Элемент справочника не найден в этом бюджете. Проверь сопоставление.');
            }
            $this->items[$id] = compact('id','target','draft','error','default')+$item+[
                'into'=>$target==='@new' && !$error?$into:$target,
            ];
            if ($kind==='tag' && !$error && $target!=='@skip') {
                $this->tagNames[$this->items[$id]['into']]=$target==='@new' ? $name : $objects[$target]['name'];
            }
        }
        $this->rules = new PostingRules($db,$zone,$this->proposed);
    }

    private function mapped(string $key): string
    {
        $item = $this->items[$key];
        if ($item['error']) throw new Problem('«'.$item['path'].'». '.$item['error']);
        return $item['into'];
    }

    public function note(array $line): array
    {
        return TagNotes::remap($line,function($tag) {
            $id=$this->mapped($tag);
            return $id==='@skip' ? null : $id;
        },$this->tagNames,fn($tag)=>'［'.$this->items[$tag]['name'].'］');
    }

    public function operation(array $lines): array
    {
        Problem::check($lines && count($lines)<=150,'В операции должно быть от 1 до 150 позиций.');
        foreach ($lines as $line) {
            foreach (['account','ref','asset'] as $field) {
                if ($line[$field]===null) continue;
                $source = $this->items[$line[$field]];
                if ($source && $source['target']==='@skip') {
                    throw new Problem('Пропущено вместе с «'.$source['path'].'».',422,['ignored'=>true]);
                }
            }
        }
        $rows = [];
        foreach ($lines as $line) {
            $line['account'] = $this->mapped($line['account']);
            if ($line['ref']!==null) $line['ref'] = $this->mapped($line['ref']);
            $line['asset'] = $this->mapped($line['asset']);
            $asset = $this->rules->assets[$line['asset']];
            $power = $asset['scale']-$line['scale'];
            $minor = $line['minor'];
            if ($power<0) {
                $factor = '1'.str_repeat('0',-$power);
                Problem::check(bcmod($minor,$factor,0)==='0','Сумма точнее, чем допускает '.$asset['code'].'.');
                $minor = bcdiv($minor,$factor,0);
            } elseif ($power>0) $minor .= str_repeat('0',$power);
            Problem::check(bccomp(ltrim($minor,'-'),(string)PHP_INT_MAX,0)<=0 && $minor!=='0','Проверь размер суммы.');
            $line['minor'] = $minor;
            unset($line['scale']);
            $line = $this->note($line)+$line;
            Problem::check(count($line['tags'])<=50 && mb_strlen($line['note'])<=1500,
                'До 50 тегов и 1 500 знаков в комментарии.');
            $rows[] = $line;
        }
        if (count($rows)>1) {
            // Some archives place the credit or fee first. The journal expects the debit first.
            $order = static fn($r)=>in_array($r['kind'],['transfer','exchange'],true)?($r['minor'][0]==='-'?0:1):2;
            usort($rows,static fn($a,$b)=>$order($a)<=>$order($b));
            Problem::check(count(array_unique(array_map(static fn($r)=>substr($r['wall'],0,10),$rows)))===1,
                'В группе есть разные даты.');
        }
        PostingRules::operation($rows);
        $this->rules->check([],$rows);
        return $rows;
    }
}

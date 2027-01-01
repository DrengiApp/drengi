<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Maps a private chat draft to the same posting commands as the site. Always used inside the selected book. */
final class TelegramForm
{
    public const KINDS = ['expense'=>'Расход','income'=>'Доход','transfer'=>'Перевод','exchange'=>'Обмен'];
    private array $choices = ['account'=>[],'category'=>[],'source'=>[],'tag'=>[],'asset'=>[]];
    private array $defaultRefs = [];
    private array $accounts = [];
    private array $assets;
    private Editor $editor;
    private Reports $read;
    public readonly string $now;

    public function __construct(private Connection $db, public readonly array $budget)
    {
        $zone = $budget['zone'];
        $this->now = (new \DateTimeImmutable('now',Clock::zone($zone)))->format(Clock::FORMAT);
        $this->editor = new Editor($db,$zone,$budget['member'],$budget['profile'].' · Telegram');
        $this->read = new Reports($db,$zone);
        $items = $db->fetchAllAssociativeIndexed("SELECT id,name,kind,parent,hidden,is_default,debt,preferred,array_to_json(allowed) AS rules
            FROM objects WHERE kind<>'author' ORDER BY is_default DESC,position,id");
        foreach ($items as $id=>$item) {
            if ($item['hidden'] || $item['kind']==='folder') continue;
            $name = $item['name'];
            $parent = $item['parent'];
            $seen = [$id=>true];
            while ($parent!==null && isset($items[$parent])) {
                if ($items[$parent]['hidden'] || isset($seen[$parent])) continue 2;
                $seen[$parent] = true;
                $name = $items[$parent]['name'].' / '.$name;
                $parent = $items[$parent]['parent'];
            }
            $this->choices[$item['kind']][$id] = $name;
            if ($item['is_default']) $this->defaultRefs[$item['kind']] = (string)$id;
            if ($item['kind']==='account') $this->accounts[$id] = $item+['allowed'=>json_decode($item['rules'],true)];
        }
        $this->assets = $db->fetchAllAssociativeIndexed('SELECT id,name,code,scale,crypto FROM assets WHERE NOT hidden ORDER BY main DESC,position,id');
        $names = array_count_values(array_column($this->assets,'name'));
        foreach ($this->assets as $id=>$asset) {
            $this->choices['asset'][$id] = $asset['name'].($asset['name']===$asset['code'] ? '' : ' · '.$asset['code']);
            if ($names[$asset['name']]>1) $this->assets[$id]['name'] .= ' ('.$asset['code'].')';
        }
    }

    public function defaults(bool $recent=false): array
    {
        $account = $this->budget['default_account']??$this->budget['web_account']??'';
        if (!isset($this->accounts[$account])) {
            $cash = array_find_key($this->accounts,static fn($a)=>!$a['debt'] && preg_match('/^нал(ичн| |$)/iu',$a['name']));
            $account = (string)($cash??array_key_first($this->accounts));
        }
        $asset = $this->currency($account,$recent);
        return compact('account','asset');
    }

    private function currency(string $account, bool $recent): string
    {
        $options = $this->allowed($account);
        foreach ([$recent ? ($this->budget['recent']??null) : null,$this->budget['default_asset']??null,
            $this->accounts[$account]['preferred']??null] as $id) {
            if ($id!==null && isset($options[$id])) return $id;
        }
        return (string)array_key_first($options);
    }

    public function allowed(string $account): array
    {
        $rules = $this->accounts[$account]['allowed']??[];
        return array_filter($this->choices['asset'],fn($id)=>!$rules || in_array((string)$id,$rules,true)
            || in_array($this->assets[$id]['crypto']?'crypto':'fiat',$rules,true),ARRAY_FILTER_USE_KEY);
    }

    public function choices(): array
    {
        return $this->choices;
    }

    public function activeTags(array $tags): array
    {
        return array_values(array_filter($tags,fn($id)=>isset($this->choices['tag'][$id])));
    }

    /** The keyboard and search must see exactly the same selectable entries. */
    public function options(string $field, ?array $d): array
    {
        $d ??= $this->defaults();
        return match ($field) {
            'defaultAccount','account','feeAccount'=>$this->choices['account'],
            'toAccount'=>array_diff_key($this->choices['account'],[$d['account']=>true]),
            'defaultAsset','asset'=>$this->allowed($d['account']),
            'toAsset'=>$d['kind']==='exchange'
                ? array_diff_key($this->allowed($d['account']),[$d['asset']=>true]) : $this->allowed($d['toAccount']),
            'feeAsset'=>$this->allowed($d['feeAccount']??$d['account']),
            'ref'=>$this->choices[$d['kind']==='income'?'source':'category'],
            'feeRef'=>$this->choices['category'],
            'tags'=>$this->choices['tag'],
        };
    }

    public function assetName(string $id): string
    {
        return $this->assets[$id]['name']??'—';
    }

    public function fresh(string $kind, bool $recent=false): array
    {
        Problem::check(isset(self::KINDS[$kind]));
        $ref = match ($kind) {
            'expense'=>$this->defaultRefs['category'],'income'=>$this->defaultRefs['source'],default=>'',
        };
        $fee = $this->budget['fee_category']??'';
        return $this->defaults($recent)+['kind'=>$kind,'when'=>null,'zone'=>$this->budget['zone'],
            'amount'=>'','ref'=>$ref,'note'=>'','tags'=>[],
            'toAccount'=>'','toAsset'=>$kind==='transfer' ? null : '','received'=>'',
            'fee'=>'','feeRef'=>isset($this->choices['category'][$fee]) ? $fee : $this->defaultRefs['category'],
            'feeAccount'=>null,'feeAsset'=>null,'feeNote'=>'','feeTags'=>[]];
    }

    public static function paired(array $d): bool
    {
        return in_array($d['kind'],['transfer','exchange'],true);
    }

    private function changeKind(array $draft, string $kind): array
    {
        // Always map the original sides. An intermediate, incomplete choice must not replace them.
        $old = $draft['original']??$draft;
        $keep = array_intersect_key($draft,array_flip(['when','zone','fold','linked','addedLinks','unlinked','incomingCount','externalLinks','attachedUrls']));
        if (!isset($draft['fold'])) unset($old['fold']);
        if ($kind===$old['kind']) return array_replace($old,$keep);
        $d = $keep+['original'=>$old]+array_intersect_key($old,array_flip([
            'op','version','web','ids','account','asset','amount','note','tags',
        ]))+$this->fresh($kind);
        if (self::paired($old)) {
            if (self::paired($d)) {
                $d = ['kind'=>$kind,'toAccount'=>$kind==='transfer'?'':$old['account'],
                    'toAsset'=>$old['toAsset']??'','received'=>$old['toAsset']===null?'':$old['received']]+$keep+$old+['original'=>$old];
            } else {
                Problem::check($draft['fee']==='','В чате нельзя перенести комиссию в отдельную позицию. Открой операцию на сайте или явно убери комиссию.');
                $credit = [];
                foreach (['note','tags'] as $field) $credit[$field]=$old['different'][$field][1]??$old[$field];
                $d = TagNotes::joined($old,$credit)+$d;
                $d['ids'] = [$old['ids'][(int)($kind==='income')]];
                if ($kind==='income') {
                    $d['account'] = $old['kind']==='transfer' ? $old['toAccount'] : $old['account'];
                    $d['asset'] = $old['toAsset']??$old['asset'];
                    $d['amount'] = $old['toAsset']===null ? $old['amount'] : $old['received'];
                }
            }
        } elseif ($old['kind']==='income' && self::paired($d)) {
            $d['ids'] = [null,$old['ids'][0]];
            if ($kind==='transfer') {
                $d['toAccount'] = $old['account'];
                $d['account'] = '';
            } else {
                $d['toAsset'] = $old['asset'];
                $d['received'] = $old['amount'];
                $d['asset'] = $d['amount'] = '';
            }
        }
        return $d;
    }

    public function revise(?array $draft, array $patch): array
    {
        $kind = $patch['kind']??$draft['kind']??'';
        if (isset($draft['op']) && $draft['kind']!==$kind) {
            $draft = $this->changeKind($draft,$kind);
        } elseif (!$draft || $draft['kind']!==$kind) {
            $keep = $draft ? array_intersect_key($draft,array_flip(['when','account','asset','amount','note','tags','linked','addedLinks','externalLinks'])) : [];
            $draft = $keep+$this->fresh($kind,true);
            if (!$keep && isset($patch['account']) && !isset($patch['asset'])) {
                $draft['asset'] = $this->currency($patch['account'],true);
            }
            $draft['recent'] = !$keep && ($this->budget['recent']??null)===$draft['asset'];
        }
        if ($kind==='transfer' && ($draft['original']['kind']??null)==='income' && $draft['toAsset']===null
            && isset($patch['asset']) && $patch['asset']!==$draft['asset'] && !isset($patch['toAsset'])) {
            $draft['toAsset']=$draft['asset'];
            $draft['received']=$draft['amount'];
            $draft['amount']='';
        }
        if (isset($patch['asset'])) $draft['recent'] = false;
        if (array_key_exists('when',$patch) && $patch['when']!==$draft['when']) unset($draft['fold']);
        $d = $patch+$draft;
        if (isset($patch['note']) && str_contains($patch['note'],'://')) {
            $preview=(new OperationLinks($this->db,$d['zone']))->preview($patch['note'],$d['op']??'');
            $d['note']=$preview['note'];
            $d['externalLinks']=ExternalLinks::merge($d['externalLinks']??[],
                array_map(static fn($r)=>['url'=>$r['url']],$preview['externalLinks']));
            foreach ($preview['related'] as $r) {
                $url=$r['links']['web'];
                if (isset($d['unlinked'][$url])) unset($d['unlinked'][$url]);
                elseif (!isset($d['linked'][$url])) $d['addedLinks'][$url]=true;
                $d['linked'][$url]=self::linkLabel($r);
            }
        }
        if ($kind==='transfer') {
            // An explicit second amount must reach PostingRules, even for the same currency.
            if (isset($patch['received'])) $d['toAsset'] ??= $d['asset'];
            if ($d['toAsset']===$d['asset'] && $d['asset']!==''
                && ($d['amount']===$d['received'] || (isset($patch['toAsset']) && !isset($patch['received'])))) {
                $d['toAsset'] = null;
            }
        }
        Problem::check(self::paired($d) || !array_intersect_key($patch,array_flip(['toAccount','toAsset','received','fee','feeRef'])),
            'Для второй суммы или отдельной комиссии выбери перевод или обмен.');
        Problem::check($kind!=='exchange' || !isset($patch['toAccount']) || $patch['toAccount']===$d['account'],
            'Для обмена между разными счетами выбери перевод.');
        return $d;
    }

    public function acceptsCents(string $asset): bool
    {
        $a = $this->assets[$asset];
        return !$a['crypto'] && $a['scale']===2 && in_array($a['code'],['EUR','USD'],true);
    }

    /** Only human-readable fields of this one operation can enter a model request. */
    public function describe(array $d): array
    {
        $fields = array_intersect_key($d,array_flip(['kind','when','amount','note']));
        $fields['account'] = $this->choices['account'][$d['account']]??'';
        $fields['asset'] = $this->choices['asset'][$d['asset']]??'';
        if (!self::paired($d)) {
            $fields['ref'] = $this->choices[$d['kind']==='income'?'source':'category'][$d['ref']]??'';
        } else {
            if ($d['kind']==='transfer') $fields['toAccount'] = $this->choices['account'][$d['toAccount']]??'';
            $fields['toAsset'] = $this->choices['asset'][$d['toAsset']??$d['asset']]??'';
            $fields['received'] = $d['toAsset']===null ? $d['amount'] : $d['received'];
            if ($d['fee']!=='') {
                $fields['fee'] = $d['fee'];
                $fields['feeRef'] = $this->choices['category'][$d['feeRef']]??'';
                $fields['feeAccount'] = $this->choices['account'][$d['feeAccount']??$d['account']]??'';
                $fields['feeAsset'] = $this->choices['asset'][$d['feeAsset']??$d['asset']]??'';
            }
        }
        return $fields;
    }

    private static function linkLabel(array $r): string
    {
        $time=(new \DateTimeImmutable($r['when']))->format('d.m.Y H:i');
        return $time.' · '.($r['article'] ?: self::KINDS[$r['kind']]).' · '.($r['account']??'Несколько счетов');
    }

    public static function unlink(array $d,string $url): array
    {
        Problem::check(isset($d['linked'][$url]),'Связь уже снята.');
        if (!isset($d['addedLinks'][$url])) $d['unlinked'][$url]=true;
        unset($d['linked'][$url],$d['addedLinks'][$url]);
        return $d;
    }

    public function open(string $op): array
    {
        $operation = $this->read->operation($op,false);
        $lines = PostingRules::ordered($operation['lines']);
        $first = $lines[0];
        $paired = self::paired($first);
        Problem::check(isset(self::KINDS[$first['kind']]) && ($paired ? in_array(count($lines),[2,3],true) : count($lines)===1),
            'У этой операции несколько позиций или особый вид. Открой её на сайте.');
        foreach ($lines as $line) {
            $refs = $this->choices[$line['kind']==='income'?'source':'category'];
            Problem::check(isset($this->assets[$line['asset']],$this->accounts[$line['account']])
                && ($line['ref']===null || isset($refs[$line['ref']])) && $line['tags']===$this->activeTags($line['tags']),
                'В операции есть данные из архива. Открой её на сайте.');
        }
        $amount = fn($line)=>TelegramAmount::display($line['minor'],$this->assets[$line['asset']]['scale']);
        $d = ['op'=>$op,'version'=>$operation['version'],'web'=>$operation['links']['web'],
            'ids'=>array_column($lines,'id'),'amount'=>$amount($first)]
            +array_intersect_key($first,array_flip(['account','asset','when','ref','note','tags']))+$this->fresh($first['kind']);
        foreach ($operation['related'] as $r) {
            if ($r['incoming']) $d['incomingCount']=($d['incomingCount']??0)+1;
            else $d['linked'][$r['links']['web']]=self::linkLabel($r);
        }
        $d['externalLinks']=$operation['externalLinks'];
        $d['attachedUrls']=array_column($d['externalLinks'],'url');
        if ($paired) {
            $in = $lines[1];
            $d['toAccount'] = $in['account'];
            $d['toAsset'] = $first['asset']===$in['asset'] ? null : $in['asset'];
            $d['received'] = $amount($in);
            foreach (['note','tags'] as $field) {
                if ($in[$field]!==$first[$field]) $d['different'][$field] = [$first[$field],$in[$field]];
            }
            if (isset($lines[2])) {
                $fee = $lines[2];
                $d['fee'] = $amount($fee);
                foreach (['ref','account','asset','note','tags'] as $field) $d['fee'.ucfirst($field)] = $fee[$field];
            }
        }
        return $d;
    }

    public function minor(string $amount, string $asset): string
    {
        Problem::check(isset($this->assets[$asset]),'Выбери валюту.');
        Problem::check($amount!=='','Укажи сумму.');
        return TelegramAmount::parse($amount,$this->assets[$asset]['scale']);
    }

    public function amount(string $amount, string $asset): string
    {
        return TelegramAmount::display($this->minor($amount,$asset),$this->assets[$asset]['scale']);
    }

    private function command(array $d): array
    {
        Problem::check($d['zone']===$this->budget['zone'],'Часовой пояс изменился. Открой форму заново.',409);
        $kind = $d['kind'];
        $line = function ($n,$kind,$account,$asset,$amount,$ref,$note,$tags) use ($d) {
            Problem::check(isset($this->accounts[$account]),'Выбери счёт.');
            if ($kind==='expense' || $kind==='income') {
                $income = $kind==='income';
                Problem::check(isset($this->choices[$income?'source':'category'][$ref]),
                    $income ? 'Выбери источник дохода.' : ($n===2 ? 'Выбери категорию комиссии.' : 'Выбери категорию.'));
            }
            $minor = ($n===1 || $kind==='income' ? '' : '-').$this->minor($amount,$asset);
            return compact('kind','account','asset','minor','ref','note','tags')+
                ['id'=>$d['ids'][$n]??null,'when'=>$d['when']??$this->now,'fold'=>$d['fold']??null];
        };
        $paired = self::paired($d);
        $lines = [$line(0,$kind,$d['account'],$d['asset'],$d['amount'],$paired ? null : $d['ref'],$d['note'],$d['tags'])];
        if ($paired) {
            $in = $line(1,$kind,$kind==='exchange' ? $d['account'] : $d['toAccount'],$d['toAsset']??$d['asset'],
                $d['toAsset']===null ? $d['amount'] : $d['received'],null,$d['note'],$d['tags']);
            foreach ($d['different']??[] as $field=>[$old,$value]) {
                if ($in[$field]===$old) $in[$field] = $value;
            }
            $lines[] = $in;
            if ($d['fee']!=='') {
                $lines[] = $line(2,'expense',$d['feeAccount']??$d['account'],$d['feeAsset']??$d['asset'],
                    $d['fee'],$d['feeRef'],$d['feeNote'],$d['feeTags']);
            }
        }
        foreach ($lines as $item) {
            Problem::check($item['tags']===$this->activeTags($item['tags']),'Теги изменились. Проверь операцию на сайте.');
        }
        return compact('lines')+array_intersect_key($d,['op'=>true,'version'=>true])+[
            'externalLinks'=>$d['externalLinks']??[],
            'removeExternalLinks'=>array_values(array_diff($d['attachedUrls']??[],array_column($d['externalLinks']??[],'url'))),
            'related'=>array_keys($d['addedLinks']??[]),'removeRelated'=>array_keys($d['unlinked']??[])];
    }

    public function validate(array $d): void
    {
        $this->editor->preview($this->command($d));
    }

    public function save(array $d): array
    {
        return $this->editor->run('save',$this->command($d)+['request'=>$this->db->fetchOne('SELECT gen_random_uuid()')]);
    }

    public function delete(string $op, int $version, string $reason): array
    {
        return $this->editor->run('void',compact('op','version','reason')+['request'=>$this->db->fetchOne('SELECT gen_random_uuid()')]);
    }
}

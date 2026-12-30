<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** All calls that change a purchase run inside the same book lock as the receipt. */
final class ReceiptLedger
{
    public const MULTIPLE_PAYMENTS = 'Несколько способов оплаты. Разнеси оплату вручную.';

    private Reports $read;
    private array $assets;
    private array $visible;

    public function __construct(private Connection $db, private string $zone, private string $member, private string $actor)
    {
        $this->read = new Reports($db,$zone);
        $this->assets = $db->fetchAllAssociativeIndexed('SELECT id,code,scale,hidden FROM assets');
        $this->visible = $db->fetchAllKeyValue("WITH RECURSIVE visible AS (
            SELECT id,kind FROM objects WHERE parent IS NULL AND NOT hidden
            UNION SELECT o.id,o.kind FROM objects o JOIN visible v ON v.id=o.parent WHERE NOT o.hidden
        ) SELECT id,kind FROM visible WHERE kind IN ('category','account')");
    }

    public function original(string $op): array
    {
        $original = $this->read->operation($op,false);
        Problem::check(count($original['lines'])===1 && $original['lines'][0]['kind']==='expense',
            'Для разбора нужен одиночный расход.');
        $row = $original['lines'][0];
        $asset = $this->assets[$row['asset']];
        return $row+['version'=>$original['version'],'currency'=>$asset['code'],
            'debit'=>ReceiptAmounts::decimal(TelegramAmount::display($row['minor'],$asset['scale']))];
    }

    private static function shop(array $data): string
    {
        return mb_strtolower(trim(($data['issuer']??'') ?: ($data['seller']??'')));
    }

    public function suggest(array &$data): void
    {
        $shop = self::shop($data);
        if (!$data['items']) return;
        foreach ($data['items'] as &$item) {
            if (empty($data['fiscalItems']) && !isset($item['origin'])) continue;
            $item['sourceUnit'] ??= $item['unit']??'';
            $item['unit'] = ReceiptDocument::unit($item['sourceUnit']);
        }
        unset($item);
        if ($shop==='') return;
        $keys = array_map(fn($item)=>ReceiptDocument::key($shop,$item),$data['items']);
        // Rules saved before unit translation used the literal spelling from the receipt.
        $legacy = array_map(fn($item)=>ReceiptDocument::key($shop,$item,true),$data['items']);
        $rules = $this->db->fetchAllAssociativeIndexed('SELECT id,ref,template,unit FROM receipt_rules
            WHERE shop=? AND id IN (SELECT jsonb_array_elements_text(?::jsonb))',[$shop,json_encode([...$keys,...$legacy],JSON_THROW_ON_ERROR)]);
        foreach ($data['items'] as $i=>&$item) {
            $rule = $rules[$keys[$i]]??$rules[$legacy[$i]]??null;
            if ($rule && ($this->visible[$rule['ref']]??null)==='category') {
                $rule['unit'] = ReceiptDocument::unit($rule['unit']);
                $item = $rule+$item;
                unset($item['ai']);
            }
        }
    }

    /** A printed zero is a placeholder. A missing or unreadable amount may still be a payment. */
    public static function activePayments(array $payments): array
    {
        return array_values(array_filter($payments,
            static fn($payment)=>!preg_match('/^0+(?:[.,]0+)?$/D',trim($payment['amount']??''))));
    }

    public function defaults(array &$data, array $preferences): void
    {
        $method = self::activePayments($data['payments']??[])[0]['method']??'';
        if (empty($data['account'])) {
            $account = $preferences['receiptAccounts'][$method]??(($data['fallback']??'') ?: ($preferences['defaultAccount']??''));
            $accounts = array_keys($this->visible,'account',true);
            if ($account==='' && count($accounts)===1) $account = (string)$accounts[0];
            if (($this->visible[$account]??'')==='account') $data['account'] = $account;
        }
        if (empty($data['asset'])) {
            $matches = array_filter($this->assets,fn($a)=>!$a['hidden'] && $a['code']===($data['currency']??''));
            if (count($matches)===1) $data['asset'] = (string)array_key_first($matches);
        }
        if (empty($data['draft'])) $this->suggest($data);
    }

    private function amounts(array $data): array
    {
        $asset = $this->assets[$data['asset']??'']??null;
        $currency = $data['currency']??'';
        Problem::check($asset && $currency!=='','Укажи валюту чека и списания.');
        $total = ReceiptAmounts::decimal($data['total']??'');
        $same = $asset['code']===$currency;
        $scale = $asset['scale'];
        if (!$same) {
            Problem::check(($data['debit']??'')!=='','Укажи фактическое списание в валюте счёта.');
            $scales = array_unique(array_column(array_filter($this->assets,fn($a)=>$a['code']===$currency),'scale'));
            $scale = count($scales)===1 ? reset($scales) : max(2,strlen(explode('.',$total)[1]??''));
        }
        $debit = ReceiptAmounts::minor($same ? $total : $data['debit'],$asset['scale']);
        return [$debit,$total,$scale];
    }

    public function matches(array $data): array
    {
        try {
            [$minor] = $this->amounts($data);
            [,$moment] = Clock::at($data['when']??'',$this->zone,null,$data['fold']??null);
        } catch (Problem) {
            return [];
        }
        if ($minor==='0') return [];
        $note=TagNotes::sql();
        return $this->db->fetchAllAssociative(<<<SQL
            SELECT e.op,min(e.moment) AS moment,min(e.account) AS account,min($note) AS note,
                count(*) AS lines,(SELECT id FROM receipts r WHERE r.op=e.op) AS receipt,
                (SELECT coalesce(max(version),0) FROM history h WHERE h.op=e.op) AS version
            FROM entries e WHERE e.op IN (SELECT op FROM entries
                WHERE moment BETWEEN ?::timestamptz-interval '5 minutes' AND ?::timestamptz+interval '5 minutes'
                    AND asset=? AND kind='expense')
            GROUP BY e.op HAVING bool_and(e.kind='expense' AND e.asset=?)
                AND count(DISTINCT e.account)=1 AND sum(e.minor)=-CAST(? AS numeric)
            ORDER BY moment,e.op LIMIT 10
            SQL,[$moment,$moment,$data['asset'],$data['asset'],$minor]);
    }

    /** A single placeholder is the only financial change a worker can make. */
    public function automatic(array $data): ?array
    {
        Problem::check(empty($data['unpaid']),'Проверь, оплачен ли документ.');
        Problem::check(count(self::activePayments($data['payments']??[]))<=1,self::MULTIPLE_PAYMENTS);
        [$minor] = $this->amounts($data);
        if ($minor==='0') return null;
        Problem::check(($this->visible[$data['account']??'']??null)==='account','Выбери счёт списания.');
        Problem::check(!$this->assets[$data['asset']]['hidden'],'Валюта в архиве. Выбери валюту списания.');
        Problem::check(!$this->matches($data),'Есть похожая покупка. Проверь, не внесена ли она уже.');
        return $this->save($this->member,[],[[
            'when'=>$data['when'],'fold'=>$data['fold']??null,'account'=>$data['account'],'asset'=>$data['asset'],'kind'=>'expense',
            'minor'=>'-'.$minor,'note'=>$data['seller']??'',
        ]],'Чек · автоматическая запись');
    }

    private function save(string $author, array $link, array $lines, string $reason): array
    {
        $request = $this->db->fetchOne('SELECT gen_random_uuid()');
        return (new Editor($this->db,$this->zone,$this->member,$this->actor,purchaseAuthor:$author))
            ->run('save',compact('lines','request','reason')+$link);
    }

    public function allocation(array $data): array
    {
        [$debit,$total,$scale] = $this->amounts($data);
        Problem::check((bool)$data['items'],'Добавь позиции чека или внеси итог одной строкой.');
        $amounts = ReceiptAmounts::split($data['items'],$total,$scale,($data['discount']??'') ?: '0',$debit);
        return compact('debit','amounts');
    }

    public function confirm(array $row, array &$data, bool $different): ?array
    {
        $payments = self::activePayments($data['payments']??[]);
        Problem::check(count($payments)<=1,'Разбор оплаты с нескольких счетов пока недоступен.');
        ['debit'=>$debit,'amounts'=>$amounts] = $this->allocation($data);
        $account = $data['account']??'';
        $asset = $data['asset'];
        $when = $data['when']??'';
        $link = [];
        $old = null;
        if ($row['op']) {
            $old = $this->original($row['op']);
            Problem::check($old['version']===$row['op_version'],'Расход изменился. Проверь новую версию и обнови привязку.',409);
            Problem::check($old['asset']===$asset && $old['account']===$account && $old['minor']==='-'.$debit,
                'Сумма, валюта или счёт не совпадают с расходом. Сверь их перед разбором.');
            $link = ['op'=>$row['op'],'version'=>$old['version']];
            $when = $data['when'] = $old['when'];
        } else {
            Problem::check($debit==='0' || ($this->visible[$account]??null)==='account','Выбери счёт списания.');
            Problem::check($different || !$this->matches($data),'Есть похожая покупка. Проверь её перед записью.',409);
            Clock::at($when,$this->zone,null,$data['fold']??null);
        }
        $shop = self::shop($data);
        $rules = $lines = [];
        foreach ($data['items'] as $i=>&$item) {
            $name = trim($item['name']??'');
            $template = trim($item['template']??'') ?: $name;
            $ref = $item['ref']??'';
            $unit = ReceiptDocument::unit($item['unit']??'');
            Problem::check(($this->visible[$ref]??null)==='category','Выбери категорию в строке '.($i+1).'.');
            $note = $item['note'] = ReceiptAmounts::note($template,$item['quantity']??'');
            $item['minor'] = $amounts[$i];
            if ($amounts[$i]!=='0') {
                $line = compact('when','account','asset','ref','note')+[
                    'kind'=>'expense','minor'=>'-'.$amounts[$i],'tags'=>$old['tags']??[],'fold'=>$old ? null : ($data['fold']??null),
                ];
                if (!$lines && $old) {
                    $line['id'] = $old['id'];
                    if ($old['note']!=='' && $old['note']!==$note && $old['note']!==($data['seller']??'')) {
                        $line['note'] = $note==='' ? $old['note'] : $note.' · '.$old['note'];
                    }
                }
                $lines[] = $line;
            }
            if ($shop==='' || $name==='' || !empty($item['skip'])) continue;
            $id = ReceiptDocument::key($shop,$item);
            Problem::check(!isset($rules[$id]) || ($rules[$id]['ref']===$ref && $rules[$id]['template']===$template && $rules[$id]['unit']===$unit),
                'Для одного товара выбраны разные правила. Отметь исключение «Не запоминать в этот раз».');
            $rules[$id] = compact('id','shop','name','unit','ref','template');
        }
        $result = $lines ? $this->save($row['buyer'],$link,$lines,'Разбор чека') : null;
        if ($rules) {
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO receipt_rules(id,shop,name,unit,ref,template)
                    SELECT id,shop,name,unit,ref,template FROM jsonb_populate_recordset(NULL::receipt_rules,?::jsonb)
                ON CONFLICT(book,id) DO UPDATE SET ref=excluded.ref,template=excluded.template,unit=excluded.unit
                SQL,[json_encode(array_values($rules),JSON_THROW_ON_ERROR)]);
        }
        $method = $payments[0]['method']??'';
        if ($result && $row['buyer']===$this->member && (!$old || $old['author']===$this->member) && $method!=='') {
            $this->db->executeStatement("UPDATE book_members SET preferences=preferences||jsonb_build_object(
                'receiptAccounts',coalesce(preferences->'receiptAccounts','{}')||jsonb_build_object(?::text,?::text))
                WHERE member=current_setting('drengi.member') AND book=current_setting('drengi.book')",
                [$method,$account]);
        }
        return $result;
    }
}

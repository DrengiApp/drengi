<?php
declare(strict_types=1);

namespace Drengi;

final class ReceiptDocument
{
    private const FIELDS = ['seller'=>500,'when'=>19,'currency'=>32,'total'=>40,'discount'=>40,
        'asset'=>160,'account'=>160,'debit'=>40];
    private const ITEM = ['name'=>500,'unit'=>50,'quantity'=>40,'amount'=>40,'template'=>1500,'ref'=>160];

    public static function time(string $instant, string $zone): array
    {
        $date = (new \DateTimeImmutable($instant))->setTimezone(Clock::zone($zone));
        $when = $date->format(Clock::FORMAT);
        [, $first] = Clock::at($when,$zone,null,0);
        return ['when'=>$when,'fold'=>(int)(strtotime($first)!==$date->getTimestamp()),'estimated'=>$instant==='now'];
    }

    private static function strings(array $row, array $fields): void
    {
        foreach ($fields as $key=>$limit) {
            $s = array_key_exists($key,$row) ? $row[$key] : '';
            Problem::check(is_string($s) && mb_strlen($s)<=$limit && !str_contains($s,"\0"),'Проверь поля чека.');
        }
    }

    /** Structural validation also applies to drafts. Money and references are checked at posting time. */
    public static function check(array $data): void
    {
        self::strings($data,self::FIELDS+['zone'=>100,'issuer'=>500,'fallback'=>160,'qr'=>32000,'duplicate'=>36]);
        Clock::zone($data['zone']??'');
        Problem::check(in_array($data['fold']??0,[0,1],true),'Проверь время покупки.');
        foreach (['ai','draft','conflict','overlap','calculated','unpaid','estimated'] as $flag) {
            Problem::check(!array_key_exists($flag,$data) || is_bool($data[$flag]),'Проверь признаки чека.');
        }
        Problem::check(!isset($data['duplicate']) || preg_match(Editor::REQUEST_ID,$data['duplicate']),
            'Проверь ссылку на повторный чек.');
        $items = $data['items']??null;
        $payments = array_key_exists('payments',$data) ? $data['payments'] : [];
        Problem::check(is_array($items) && array_is_list($items) && count($items)<=1000
            && (($data['fiscalItems']??0)===0 || $data['fiscalItems']===count($items))
            && is_array($payments) && array_is_list($payments) && count($payments)<=50,'Проверь список товаров и оплат.');
        $origins = [];
        foreach ($items as $item) {
            Problem::check(is_array($item),'Проверь позицию чека.');
            self::strings($item,self::ITEM+['note'=>1500,'minor'=>20,'sourceUnit'=>50]);
            foreach (['ai','overlap','checked','exclude','skip'] as $flag) {
                Problem::check(!array_key_exists($flag,$item) || is_bool($item[$flag]),'Проверь признаки позиции чека.');
            }
            if (array_key_exists('origin',$item)) {
                $id = $item['origin'];
                Problem::check(is_int($id) && $id>=0 && $id<1000 && !isset($origins[$id]),'Проверь источник позиции чека.');
                $origins[$id] = true;
            }
            if (array_key_exists('page',$item)) {
                Problem::check(is_int($item['page']) && $item['page']>=1 && $item['page']<=20,'Проверь номер страницы чека.');
            }
            foreach (['sourceLines'=>1000,'pages'=>20] as $field=>$limit) {
                if (!array_key_exists($field,$item)) continue;
                $numbers = $item[$field];
                Problem::check(is_array($numbers) && array_is_list($numbers) && count($numbers)<=$limit
                    && array_all($numbers,static fn($n)=>is_int($n) && $n>=1 && $n<=$limit),'Проверь источник позиции чека.');
            }
        }
        foreach ($payments as $payment) {
            Problem::check(is_array($payment),'Проверь способ оплаты.');
            self::strings($payment,['method'=>80,'amount'=>40]);
        }
    }

    /** Combine recognized lines before looking up rules. Keep the first occurrence in printed order. */
    public static function consolidate(array $items, array $codes=[]): array
    {
        $keys = $uncertain = $paid = $seen = [];
        foreach ($items as $i=>$item) {
            if (trim($item['name']??'')==='' || empty($item['quantity']) || ($item['amount']??'')==='') continue;
            $key = $keys[$i] = json_encode([self::key('',$item),$codes[$i]??null],JSON_THROW_ON_ERROR);
            if (!empty($item['overlap'])) $uncertain[$key] = true;
            if ($item['amount']!=='0') $paid[$key] ??= $item['exclude']??false;
        }
        foreach ($keys as $i=>$key) {
            // Keep both copies visible when two images may show the same printed line.
            if (isset($uncertain[$key])) continue;
            // A gift contributes no money. Follow the first paid line's discount eligibility.
            if ($items[$i]['amount']==='0' && isset($paid[$key])) $items[$i]['exclude'] = $paid[$key];
            $item = $items[$i];
            $key .= !empty($item['exclude']) ? '1' : '0';
            if (!isset($seen[$key])) {
                $seen[$key] = $i;
                continue;
            }
            $j = $seen[$key];
            $first = &$items[$j];
            foreach (['quantity','amount'] as $field) {
                $first[$field] = ReceiptAmounts::decimal(bcadd($first[$field],$item[$field],18));
            }
            if (isset($item['origin'])) {
                $first['pages'] ??= [$first['page']??1];
                if (!in_array($item['page']??1,$first['pages'],true)) $first['pages'][] = $item['page']??1;
            } else {
                $first['sourceLines'] ??= [$j+1];
                $first['sourceLines'][] = $i+1;
            }
            unset($first,$items[$i]);
        }
        return array_values($items);
    }

    public static function edit(array $data, array $input): array
    {
        $items = $input['items']??null;
        Problem::check(is_array($items) && array_is_list($items) && count($items)<=1000,'Проверь список товаров.');
        if (!empty($data['fiscalItems'])) {
            Problem::check(count($items)===$data['fiscalItems'],'Внеси все позиции чека.');
        }
        $out = array_intersect_key($input,self::FIELDS)+$data;
        if (($data['when']??'')!==($out['when']??'')) {
            unset($out['fold'],$out['estimated']);
        }
        if (isset($input['fold'])) $out['fold'] = $input['fold'];
        $out['items'] = [];
        $sources = [];
        foreach ($data['items'] as $stored) {
            if (isset($stored['origin'])) $sources[$stored['origin']] = $stored;
        }
        foreach ($items as $i=>$row) {
            Problem::check(is_array($row) && is_bool($row['skip']??false) && is_bool($row['exclude']??false)
                && is_bool($row['checked']??false) && is_int($row['origin']??0));
            $item = array_intersect_key($row,self::ITEM+['skip'=>true,'exclude'=>true,'checked'=>true]);
            if (!empty($data['fiscalItems'])) {
                $item['name'] = $data['items'][$i]['name'];
            }
            $source = !empty($data['fiscalItems']) ? $data['items'][$i] : ($sources[$row['origin']??-1]??[]);
            if ($source) $item['sourceUnit'] = $source['sourceUnit']??$source['unit']??'';
            $item += array_intersect_key($source,['origin'=>1,'ai'=>1,'page'=>1,'pages'=>1,'sourceLines'=>1,'overlap'=>1]);
            $out['items'][] = $item;
        }
        self::check($out);
        return $out;
    }

    public static function unit(string $unit): string
    {
        return match (rtrim(mb_strtolower(trim($unit)),'.')) {
            'kom','komad','pcs','pc','шт'=>'шт',
            'kg','кг'=>'кг', 'g','gr','г'=>'г', 'l','л'=>'л', 'ml','мл'=>'мл',
            default=>trim($unit),
        };
    }

    public static function key(string $shop, array $item, bool $original=false): string
    {
        $unit = trim($item['sourceUnit']??$item['unit']??'');
        $text = implode("\0",[$shop,trim($item['name']??''),$original ? $unit : self::unit($unit)]);
        return hash('sha256',mb_strtolower(preg_replace('/\s+/u',' ',$text)));
    }
}

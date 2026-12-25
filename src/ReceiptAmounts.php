<?php
declare(strict_types=1);

namespace Drengi;

final class ReceiptAmounts
{
    public static function decimal(mixed $value): string
    {
        Problem::check(is_string($value) || is_int($value) || is_float($value), 'Укажи число.');
        $s = str_replace(',','.',trim((string)$value));
        Problem::check(preg_match('/^\d{1,19}(?:\.\d{1,18})?$/D',$s)===1,'Проверь число в чеке.');
        $s = ltrim($s,'0');
        if (str_starts_with($s,'.')) $s = '0'.$s;
        if (str_contains($s,'.')) $s = rtrim(rtrim($s,'0'),'.');
        return $s==='' ? '0' : $s;
    }

    public static function minor(string $amount, int $scale): string
    {
        $amount = self::decimal($amount);
        Problem::check(bccomp($amount,bcround($amount,$scale),18)===0,'Слишком много знаков после запятой в итоге.');
        $minor = bcmul($amount,'1'.str_repeat('0',$scale),0);
        Problem::check(bccomp($minor,(string)PHP_INT_MAX,0)<=0,'Слишком большая сумма чека.');
        return $minor;
    }

    public static function note(string $template, string $quantity): string
    {
        if (!str_contains($template,'___')) return $template;
        Problem::check($quantity!=='','Укажи количество для подстановки в примечание.');
        $value = self::decimal($quantity);
        $text = preg_replace('/\(([^()]*___[^()]*)\)/',$value==='1' ? '' : '$1',$template);
        return trim(str_replace('___',str_replace('.',',',$value),$text));
    }

    /** Amounts include item discounts. The receipt discount is an absolute amount in the original currency.
     *  Return one integer per item in the debit currency, retaining even zero shares and duplicate items. */
    public static function split(array $items, string $total, int $scale, string $discount='0', ?string $debit=null): array
    {
        $total = self::decimal($total);
        $target = self::minor($total,$scale);
        $debit ??= $target;
        $discount = self::decimal($discount);
        $sum = $eligible = '0';
        foreach ($items as $i=>$item) {
            $amount = self::decimal($item['amount']??null);
            $amounts[$i] = $amount;
            $sum = bcadd($sum,$amount,18);
            if (empty($item['exclude'])) $eligible = bcadd($eligible,$amount,18);
        }
        Problem::check(bccomp($eligible,$discount,18)>=0,'Скидка больше суммы товаров, на которые она действует.');
        $net = bcsub($sum,$discount,18);
        Problem::check(bccomp(bcround($net,$scale),$total,18)===0,'Позиции с учётом скидки не сходятся с итогом чека.');
        Problem::check(($target==='0')===($debit==='0'),'Проверь итог и фактическую сумму списания.');
        if ($debit==='0') return array_fill(0,count($items),'0');

        // Use the same denominator for all shares. Never round a rate or an intermediate discount.
        $factor = $discount==='0' ? '1' : $eligible;
        foreach ($amounts as $i=>$amount) {
            $weight = !empty($items[$i]['exclude']) ? $factor : bcsub($factor,$discount,18);
            $amounts[$i] = bcmul($amount,$weight,36);
        }
        // Without conversion or discount a price already in whole cents must stay exact.
        $base = $discount==='0' && $debit===$target ? $total : bcmul($net,$factor,36);
        return self::allocate($amounts,$base,$debit);
    }

    /** Allocate a verified total, rounding each exact share down or up by at most one minor unit. */
    public static function allocate(array $weights, string $base, string $debit): array
    {
        $remaining = $debit;
        foreach ($weights as $i=>$weight) {
            $part = bcmul($weight,$debit,36);
            $out[$i] = bcdiv($part,$base,0);
            $remainders[$i] = bcmod($part,$base,36);
            $remaining = bcsub($remaining,$out[$i],0);
        }
        // Stable ordering makes an exact tie go to the earlier printed line.
        uasort($remainders,static fn($a,$b)=>bccomp($b,$a,36));
        foreach (array_keys($remainders) as $i) {
            if ($remaining==='0') break;
            Problem::check($remaining[0]!=='-' && bccomp($remainders[$i],'0',36)>0,'Проверь округление чека.');
            $out[$i] = bcadd($out[$i],'1',0);
            $remaining = bcsub($remaining,'1',0);
        }
        Problem::check($remaining==='0','Проверь округление чека.');
        return $out;
    }
}

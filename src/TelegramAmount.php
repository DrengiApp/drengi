<?php
declare(strict_types=1);

namespace Drengi;

/** Same grammar and exact rational arithmetic as amount() in frontend/money.ts. */
final class TelegramAmount
{
    public static function parse(string $input, int $scale): string
    {
        $s = strtr(trim($input),[' '=>''," "=>''," "=>'',','=>'.','×'=>'*','÷'=>'/']);
        Problem::check($s!=='' && strlen($s)<=100,'Введи сумму до 100 знаков.');
        Problem::check((bool)preg_match('~^\d+(?:\.\d+)?(?:[+*/-]\d+(?:\.\d+)?)*$~D',$s),'Проверь выражение в сумме.');
        preg_match_all('~([+*/-])(\d+)(?:\.(\d+))?~','+'.$s,$terms,PREG_SET_ORDER);
        $sum = $term = '0';
        $div = $den = '1';
        foreach ($terms as $part) {
            [, $op, $whole] = $part;
            $tail = $part[3]??'';
            Problem::check(count($terms)>1 || strlen($tail)<=$scale,'Допустимо знаков после запятой — '.$scale.'.');
            $value = $whole.$tail;
            $factor = '1'.str_repeat('0',strlen($tail));
            if ($op==='*') {
                $term = bcmul($term,$value,0);
                $den = bcmul($den,$factor,0);
            } elseif ($op==='/') {
                Problem::check(bccomp($value,'0',0)!==0,'Делить на ноль нельзя.');
                $term = bcmul($term,$factor,0);
                $den = bcmul($den,$value,0);
            } else {
                $sum = bcadd(bcmul($sum,$den,0),bcmul($term,$div,0),0);
                $div = bcmul($div,$den,0);
                $term = $op==='-' ? '-'.$value : $value;
                $den = $factor;
            }
        }
        $result = bcmul(bcadd(bcmul($sum,$den,0),bcmul($term,$div,0),0),'1'.str_repeat('0',$scale),0);
        $divisor = bcmul($div,$den,0);
        Problem::check(bcmod($result,$divisor,0)==='0','Нужна точная сумма. Уточни округление вручную.');
        $minor = bcdiv($result,$divisor,0);
        Problem::check(bccomp($minor,'0',0)>0,'Сумма должна быть больше нуля.');
        Problem::check(bccomp($minor,(string)PHP_INT_MAX,0)<=0,'Слишком большая сумма.');
        return $minor;
    }

    public static function display(string $minor, int $scale): string
    {
        $value = bcdiv(ltrim($minor,'-'),'1'.str_repeat('0',$scale),$scale);
        if (!$scale) return $value;
        [$whole,$tail] = explode('.',$value);
        $tail = rtrim($tail,'0');
        return $tail==='' ? $whole : $whole.','.str_pad($tail,min(2,$scale),'0');
    }
}

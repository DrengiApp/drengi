<?php
declare(strict_types=1);

namespace Drengi;

final class TelegramInput
{
    /** No classifier is allowed to confirm a financial write. */
    public static function confirms(string $text): bool
    {
        return preg_match('/^(?:да(?:,?\s+(?:вс[её]\s+)?верно)?|(?:вс[её]\s+)?верно|подтверждаю|применить)[.!]?$/iuD',trim($text))===1;
    }

    /** Only an explicit old and new numeric amount can be applied directly to a posted message. */
    public static function correction(string $text): ?array
    {
        if (!preg_match('/^(?:ой[,.]?\s+)?не\s+(\d+(?:[.,]\d+)?),?\s+а\s+(\d+(?:[.,]\d+)?)(?:\s+и\s+(\d{1,2})\s+цент(?:а|ов)?)?[.!]?$/iuD',
            trim($text),$m)) return null;
        if (isset($m[3]) && !ctype_digit($m[2])) return null;
        return [$m[1],$m[2].(isset($m[3]) ? '.'.str_pad($m[3],2,'0',STR_PAD_LEFT) : '')];
    }

    public static function field(TelegramForm $form, array $d, string $field, string $text): array
    {
        $text = trim($text);
        if (str_starts_with($field,'linkTitle:')) {
            $link=$d['externalLinks'][(int)substr($field,10)];
            $link['title']=$text;
            $d['externalLinks']=ExternalLinks::merge($d['externalLinks'],[$link]);
            return $d;
        }
        if ($field==='when') {
            if (mb_strtolower($text)==='сейчас') return $form->revise($d,['when'=>null]);
            [$day,$time] = explode(' ',$d['when']??$form->now);
            if (preg_match('/^(?:(\d{4}-\d\d-\d\d|\d\d\.\d\d\.\d{4})(?:\s+|$))?(\d\d:\d\d(?::\d\d)?)?$/D',$text,$m) && $text!=='') {
                if (($m[1]??'')!=='') $day = str_contains($m[1],'.') ? implode('-',array_reverse(explode('.',$m[1]))) : $m[1];
                $time = $m[2]??$time;
                if (strlen($time)===5) $time .= ':00';
                $text = "$day $time";
                // Validate gaps here. The editor will offer both choices for a repeated hour.
                Clock::at($text,$d['zone'],null,0);
            } else throw new Problem('Нужны дата в формате ДД.ММ.ГГГГ или время ЧЧ:ММ.');
        } elseif ($field==='note') {
            Problem::check($text!=='' && !str_contains($text,"\0"),'Напиши примечание до 500 знаков.');
            $draft=$form->revise($d,['note'=>$text]);
            Problem::check(mb_strlen($draft['note'])<=500,'Напиши примечание до 500 знаков.');
            return $draft;
        } else {
            $asset = match ($field) {
                'amount'=>$d['asset'],'fee'=>$d['feeAsset']??$d['asset'],'received'=>$d['toAsset'],
            };
            $text = $form->amount($text,$asset);
        }
        return $form->revise($d,[$field=>$text]);
    }
}

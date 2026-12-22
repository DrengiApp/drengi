<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class RateRules
{
    public function __construct(private Connection $db) {}

    public function list(string $asset): array
    {
        return $this->db->fetchAllAssociative("SELECT day,method,anchor,trim_scale(factor)::text factor
            FROM rate_rules WHERE asset=? ORDER BY day DESC",[$asset]);
    }

    public static function price(mixed $value): string
    {
        Problem::check(is_string($value) && preg_match('/^\d{1,20}(?:\.\d{1,18})?$/D',$value)===1 && bccomp($value,'0',18)>0,
            'Нужен положительный курс до 18 знаков после запятой.');
        return $value;
    }

    public function set(string $asset,array $rule,array &$before,array &$after): void
    {
        $day=Clock::day($rule['day']??'')->format('Y-m-d');
        $method=$rule['method']??'';
        $old=$this->db->fetchAssociative("SELECT day,method,anchor,trim_scale(factor)::text factor
            FROM rate_rules WHERE asset=? AND day=?",[$asset,$day]);
        $before['rule']=$old?:null;
        if ($method==='remove') {
            Problem::check((bool)$old,'На эту дату правило не задано.');
            $this->db->executeStatement('DELETE FROM rate_rules WHERE asset=? AND day=?',[$asset,$day]);
            $after['rule']=null;
        } else {
            Problem::check(in_array($method,['market','bank','manual','peg','none'],true),'Неизвестный способ оценки.');
            if ($method==='bank') {
                Problem::check((bool)$this->db->fetchOne('SELECT i.bank FROM assets a JOIN instruments i ON i.id=a.instrument WHERE a.id=?',[$asset]),
                    'Для этой валюты нет отдельного ряда центрального банка.');
            }
            $anchor=$factor=null;
            if ($method==='peg') {
                $anchor=$rule['anchor']??'';
                Problem::check($anchor!==$asset && $this->db->fetchOne('SELECT 1 FROM assets WHERE id=?',[$anchor]),
                    'Выбери другую валюту этого бюджета.');
                $factor=self::price($rule['factor']??'');
            }
            $this->db->executeStatement("INSERT INTO rate_rules(book,asset,day,method,anchor,factor)
                VALUES(current_setting('drengi.book'),?,?,?,?,?)
                ON CONFLICT(book,asset,day) DO UPDATE SET method=excluded.method,anchor=excluded.anchor,factor=excluded.factor",
                [$asset,$day,$method,$anchor,$factor]);
            $after['rule']=compact('day','method','anchor','factor');
        }
        $this->checkLinks();
    }

    public function checkLinks(?iterable $rules=null): void
    {
        // A backdated edit can close a cycle only months later. Check the graph at each boundary.
        $links=[];
        $changes=[];
        foreach ($rules??$this->db->iterateAssociative('SELECT day,asset,anchor FROM rate_rules ORDER BY day') as $r) {
            $changes[$r['day']][]=$r;
        }
        foreach ($changes as $date=>$batch) {
            foreach ($batch as $r) {
                if ($r['anchor']===null) unset($links[$r['asset']]);
                else $links[$r['asset']]=$r['anchor'];
            }
            foreach (array_keys($links) as $id) {
                $seen=[];
                while (isset($links[$id])) {
                    Problem::check(!isset($seen[$id]),"Замкнутая цепочка привязок с $date.");
                    Problem::check(count($seen)<16,'Допустимо до 16 последовательных привязок.');
                    $seen[$id]=true;
                    $id=$links[$id];
                }
            }
        }
    }

    // date,rate or date;rate. Each price is in EUR per unit, identical to the single-date editor.
    private function parse(string $asset,string $csv): array
    {
        Problem::check(strlen($csv)<=180000 && !str_contains($csv,"\0"),'Размер CSV не должен превышать 180 000 байт.');
        Problem::check((bool)$this->db->fetchOne("SELECT 1 FROM assets WHERE id=? AND instrument IS DISTINCT FROM 'iso:EUR'",[$asset]),
            'Выбери валюту для импорта.');
        $lines=preg_split('/\R/u',trim(preg_replace('/^\xEF\xBB\xBF/','',$csv)));
        $sep=str_contains($lines[0],';')?';':',';
        $values=[];
        foreach ($lines as $i=>$line) {
            if (trim($line)==='') continue;
            $fields=array_map('trim',str_getcsv($line,$sep,escape:''));
            if (!$i && in_array(array_map('mb_strtolower',$fields),[['date','rate'],['date','eur'],['дата','курс']],true)) continue;
            try {
                Problem::check(count($fields)===2,'Нужны две колонки — дата и курс в EUR.');
                $day=Clock::day($fields[0])->format('Y-m-d');
                Problem::check(!isset($values[$day]),'Дата встречается дважды.');
                $values[$day]=self::price(str_replace(',','.',$fields[1]));
            } catch (Problem $e) {
                throw new Problem('Строка '.($i+1).'. '.$e->getMessage());
            }
        }
        Problem::check(count($values)>0 && count($values)<=10000,'В одном файле допустимо от 1 до 10 000 курсов.');
        ksort($values);
        $old=$this->db->fetchAllKeyValue('SELECT day,trim_scale(eur)::text FROM manual_rates WHERE asset=? AND day BETWEEN ? AND ?',
            [$asset,array_key_first($values),array_key_last($values)]);
        $updates=$new=[];
        foreach ($values as $day=>$price) {
            if (isset($old[$day])) {
                if (!bccomp($old[$day],$price,18)) continue;
                $updates[$day]=$old[$day];
            }
            $new[$day]=$price;
        }
        $summary=['first'=>array_key_first($values),'last'=>array_key_last($values),'added'=>count($new)-count($updates),
            'changed'=>count($updates),'same'=>count($values)-count($new)];
        return [$summary,$updates,$new];
    }

    public function preview(string $asset,string $csv): array
    {
        [$summary,$old,$new]=$this->parse($asset,$csv);
        $conflicts=array_slice($old,0,3,true);
        return $summary+['sample'=>array_slice(array_intersect_key($new,$conflicts)+$new,0,3,true),'conflicts'=>$conflicts];
    }

    public function import(string $asset,string $csv,bool $replace,array &$before,array &$after): void
    {
        [$summary,$old,$new]=$this->parse($asset,$csv);
        Problem::check(!$old || $replace,'Уже есть курсы на эти даты. Подтверди замену.',409);
        Problem::check((bool)$new,'Все курсы уже совпадают.');
        $this->db->executeStatement("INSERT INTO manual_rates(book,asset,day,eur)
            SELECT current_setting('drengi.book'),?,key::date,value::numeric FROM jsonb_each_text(CAST(? AS jsonb))
            ON CONFLICT(book,asset,day) DO UPDATE SET eur=excluded.eur",[$asset,json_encode($new,JSON_THROW_ON_ERROR)]);
        $before['prices']=$old;
        $after['prices']=$new;
        $after['import']=$summary;
    }
}

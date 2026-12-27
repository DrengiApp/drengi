<?php
declare(strict_types=1);

namespace Drengi;

/** Validation at the network boundary. Diagnostics contain only known field names and array offsets. */
final class DebtMessage
{
    public static function check(bool $ok,string $field,string $error='invalid_message'): void
    {
        if (!$ok) throw new Problem("Не удалось проверить данные другой установки ($field).",422,
            compact('error','field')+['retryable'=>false]);
    }

    public static function decode(#[\SensitiveParameter] string $json): array
    {
        $message=json_decode($json,false,16,JSON_THROW_ON_ERROR);
        self::check(is_object($message),'message');
        return self::unpack($message);
    }

    private static function unpack(object|array $record): array
    {
        $fields=(array)$record;
        foreach ($fields as $name=>$value) {
            if (is_object($value) || is_array($value)) {
                // Associative decoding alone silently turns an empty JSON object into an empty list.
                if (in_array($name,['versions','assets','balances','rows','pairs','marks','amounts'],true)) {
                    self::check(is_array($value),$name);
                }
                $fields[$name]=self::unpack($value);
            }
        }
        return $fields;
    }

    public static function fields(mixed $object,array $names,string $path='message'): void
    {
        self::check(is_array($object) && !array_diff(array_keys($object),$names),$path);
    }

    public static function revision(mixed $value): void
    {
        self::check(is_string($value) && preg_match('/^[!-~]{1,128}$/D',$value),'revision');
    }

    private static function records(mixed $items,string $path): void
    {
        self::check(is_array($items) && array_is_list($items),$path);
    }

    private static function key(mixed $value,string $path): void
    {
        self::check(is_string($value) && preg_match('/^[A-Za-z0-9][A-Za-z0-9._:-]{0,63}$/D',$value),$path);
    }

    private static function amount(mixed $value,string $path,bool $zero=false): void
    {
        self::check(($zero && $value==='0') || (is_string($value) && preg_match('/^-?[1-9][0-9]{0,39}$/D',$value)),
            $path,'invalid_amount');
    }

    private static function time(mixed $value,string $path): void
    {
        self::check(is_string($value) && !str_contains($value,"\0"),$path);
        try {
            Clock::cutoff($value);
        } catch (Problem) {
            self::check(false,$path);
        }
    }

    private static function text(mixed $value,int $length,string $path): void
    {
        self::check(is_string($value) && !str_contains($value,"\0") && mb_strlen($value)<=$length,$path);
    }

    private static function units(mixed $list,string $path,bool $opening=false,bool $mark=false): array
    {
        self::records($list,$path);
        $amount=$opening?'opening':'minor';
        $fields=['key','code','name','scale',$amount];
        if (!$mark) $fields[]='instrument';
        $units=[];
        foreach ($list as $i=>$u) {
            $at="{$path}[$i]";
            self::fields($u,$fields,$at);
            self::key($u['key']??null,"$at.key");
            self::check(!isset($units[$u['key']]),"$at.key");
            self::check(is_int($u['scale']??null) && $u['scale']>=0 && $u['scale']<=18,"$at.scale");
            self::amount($u[$amount]??null,"$at.$amount",$opening);
            if (!$mark) {
                self::check(array_key_exists('instrument',$u),"$at.instrument");
                $id=$u['instrument'];
                self::check($id===null || (is_string($id) && preg_match('/^[!-~]{1,256}$/D',$id)
                    && (!str_starts_with($id,'iso:') || preg_match('/^iso:[A-Z]{3}$/D',$id))),"$at.instrument");
                if (!$opening) {
                    $u+=['code'=>str_starts_with($id??'','iso:')?substr($id,4):$u['key']];
                    $u+=['name'=>$u['code']];
                    $u['opening']=$u['minor'];
                    unset($u['minor']);
                }
            }
            self::text($u['code']??null,64,"$at.code");
            self::text($u['name']??null,160,"$at.name");
            $units[$u['key']]=$u;
        }
        return $units;
    }

    private static function pairs(mixed $pairs,array $assets,string $path): void
    {
        self::records($pairs,$path);
        $a=$b=[];
        foreach ($pairs as $i=>$p) {
            $at="{$path}[$i]";
            self::fields($p,['own','peer'],$at);
            self::key($p['own']??null,"$at.own");
            self::key($p['peer']??null,"$at.peer");
            self::check(isset($assets[$p['own']]) && !isset($a[$p['own']]),"$at.own");
            self::check(!isset($b[$p['peer']]),"$at.peer");
            $a[$p['own']]=$b[$p['peer']]=true;
        }
    }

    /** Return the same internal projection used for a second budget on this installation. */
    public static function snapshot(mixed $data,bool $notes): array
    {
        self::fields($data,['assets','rows','marks','pairs'],'data');
        $assets=self::units($data['assets']??null,'data.assets',opening:true);
        self::pairs($data['pairs']??null,$assets,'data.pairs');
        self::records($data['rows']??null,'data.rows');
        $last='';
        foreach ($data['rows'] as $i=>$r) {
            $path="data.rows[$i]";
            self::fields($r,['asset','minor','moment','wall','note'],$path);
            self::key($r['asset']??null,"$path.asset");
            self::check(isset($assets[$r['asset']]),"$path.asset");
            self::amount($r['minor']??null,"$path.minor");
            self::time($r['moment']??null,"$path.moment");
            self::check($r['moment']>=$last,"$path.moment");
            $last=$r['moment'];
            self::check(is_string($r['wall']??null) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',$r['wall'])
                && \DateTimeImmutable::createFromFormat('!'.Clock::FORMAT,$r['wall'],new \DateTimeZone('UTC'))?->format(Clock::FORMAT)===$r['wall'],
                "$path.wall");
            if ($notes) self::text($r['note']??null,32767,"$path.note");
            else self::check(!array_key_exists('note',$r),"$path.note",'scope_mismatch');
        }
        self::records($data['marks']??null,'data.marks');
        foreach ($data['marks'] as $i=>$m) {
            $path="data.marks[$i]";
            self::fields($m,['at','through','previous','amounts'],$path);
            self::time($m['at']??null,"$path.at");
            self::time($m['through']??null,"$path.through");
            self::check($m['through']<=$m['at'],"$path.through");
            self::check(is_bool($m['previous']??null),"$path.previous");
            self::units($m['amounts']??null,"$path.amounts",mark:true);
        }
        $data['assets']=$assets;
        return $data;
    }

    public static function balances(array $reply): array
    {
        $asOf=$reply['asOf']??null;
        self::time($asOf,'asOf');
        self::check($asOf<=Clock::utc('now'),'asOf');
        $assets=self::units($reply['balances']??null,'balances');
        $pairs=$reply['pairs']??null;
        self::pairs($pairs,$assets,'pairs');
        return compact('asOf','assets','pairs')+['rows'=>[],'marks'=>[]];
    }
}

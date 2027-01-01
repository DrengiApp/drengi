<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\{ArrayParameterType,Connection};
use Uri\WhatWg\Url;

/** Plain URL attachments. Parsing is local, without DNS, previews or redirects. */
final class ExternalLinks
{
    private const LIMIT = 'Можно прикрепить до 32 ссылок.';

    private static function address(mixed $value): ?string
    {
        if (!is_string($value) || strlen($value)>4096 || !preg_match('~^https?://[^/?#]~i',$value)
            || preg_match('~[\s\p{C}<>"\\\\]~u',$value)) return null;
        $url=Url::parse($value);
        if (!$url?->getAsciiHost() || $url->getUsername()!==null || $url->getPassword()!==null) return null;
        $ascii=$url->toAsciiString();
        return strlen($ascii)<=4096 ? $ascii : null;
    }

    /** Strip only the URL and its wrapping punctuation. Preserve other spaces, e.g. in item names. */
    public static function extract(string $note,array &$found): string
    {
        $pattern='~(\h?)([(\[«<"\x27]|(?<!\S))(https?://[^\s<>"«»]+)([>"»]?[.,;:!?]*)~iu';
        $plain=preg_replace_callback($pattern,static function($m) use (&$found) {
            $raw=rtrim($m[3],".,;:!?'");
            foreach ([')'=>'(',']'=>'[','}'=>'{'] as $close=>$open) {
                if (!str_ends_with($raw,$close)) continue;
                $extra=substr_count($raw,$close)-substr_count($raw,$open);
                if ($extra>0) $raw=substr($raw,0,max(strlen($raw)-$extra,strlen(rtrim($raw,$close))));
            }
            $url=self::address($raw);
            if (!$url) return $m[0];
            $found[$url]=true;
            Problem::check(count($found)<=64,'Слишком много ссылок в операции.');
            $tail=substr($m[3],strlen($raw)).$m[4];
            $close=['('=>')','['=>']','«'=>'»','<'=>'>','"'=>'"',"'"=>"'"][$m[2]]??'';
            return str_starts_with($tail,$close) ? substr($tail,strlen($close)) : $m[1].$m[2].$tail;
        },$note);
        if ($plain===null || $plain===$note) return $note;
        return preg_match('/^[\s.,;:!?]*$/u',$plain) ? '' : trim($plain);
    }

    /** Omission keeps both the URL and its title. An explicit empty title clears just the title. */
    public static function merge(array $current,mixed $add,mixed $remove=[],array $pasted=[]): array
    {
        foreach ([$add,$remove] as $items) {
            Problem::check(is_array($items) && array_is_list($items) && count($items)<=32,self::LIMIT);
        }
        $links=array_column($current,null,'url');
        $removed=[];
        foreach ($remove as $value) {
            $url=self::address($value);
            Problem::check($url && isset($links[$url]),'Ссылка не найдена. Открой операцию заново.',409);
            unset($links[$url]);
            $removed[$url]=true;
        }
        foreach ([...$add,...$pasted] as $item) {
            if ($item instanceof \stdClass) $item=(array)$item;
            Problem::check(is_array($item) && !array_diff(array_keys($item),['url','title']),'Проверь поля ссылки.');
            $url=self::address($item['url']??null);
            Problem::check($url && !str_starts_with($url,Api::origin().'/#t/'),'Укажи адрес HTTP или HTTPS без логина и пароля.');
            Problem::check(!isset($removed[$url]),'Нельзя добавить и снять одну и ту же ссылку.');
            $title=array_key_exists('title',$item) ? $item['title'] : ($links[$url]['title']??'');
            Problem::check(is_string($title) && mb_strlen($title)<=160 && !preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u',$title),
                'Название ссылки — одна строка до 160 символов.');
            $links[$url]=['url'=>$url,'title'=>trim($title)];
        }
        Problem::check(count($links)<=32,self::LIMIT);
        return array_values($links);
    }

    public static function read(Connection $db,array $ops): array
    {
        if (!$ops) return [];
        $rows=$db->fetchAllKeyValue('SELECT op,urls FROM operation_urls WHERE op IN (?)',[$ops],[ArrayParameterType::STRING]);
        return array_map(static fn($json)=>json_decode($json,true,8,JSON_THROW_ON_ERROR),$rows);
    }

    public static function save(Connection $db,string $op,array $before,array $after): void
    {
        if ($before===$after) return;
        if ($before) $db->executeStatement('DELETE FROM operation_urls WHERE op=?',[$op]);
        if ($after) $db->executeStatement("INSERT INTO operation_urls(book,op,urls) VALUES(current_setting('drengi.book'),?,?)",
            [$op,json_encode($after,JSON_THROW_ON_ERROR)]);
    }
}

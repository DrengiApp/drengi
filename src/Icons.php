<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class Icons
{
    public static function check(Connection $db, ?string $id): void
    {
        Problem::check($id===null || $db->fetchOne('SELECT 1 FROM icons WHERE id=?',[$id]),
            'Иконка удалена. Выбери другую.');
    }

    public static function edit(Connection $db, array $data): array
    {
        if (isset($data['remove'])) {
            $id = $data['remove'];
            Problem::check(is_string($id) && !isset($data['pixels']));
            self::check($db,$id);
            Problem::check(!$db->fetchOne('SELECT 1 FROM objects WHERE icon=?',[$id]), 'Иконка уже используется.',409);
            $db->executeStatement('DELETE FROM icons WHERE id=?',[$id]);
            return [$id,['name'=>'Иконка счёта'],null];
        }

        // Accept only fixed-size RGBA pixels. Neither a file parser nor client metadata reaches storage.
        $input = $data['pixels'] ?? null;
        $pixels = is_string($input) ? base64_decode($input,true) : false;
        Problem::check($pixels!==false && strlen($pixels)===64*64*4, 'Некорректная иконка.');
        $raw = '';
        foreach (str_split($pixels,64*4) as $row) $raw .= "\0".$row;
        $chunk = static fn($type,$body) => pack('N',strlen($body)).$type.$body.pack('N',crc32($type.$body));
        $png = base64_encode("\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',64,64,8,6,0,0,0))
            .$chunk('IDAT',gzcompress($raw)).$chunk('IEND',''));
        $existing = $db->fetchOne('SELECT id FROM icons WHERE png=?',[$png]);
        if ($existing!==false) throw new Problem('Эта иконка уже есть в галерее.',409,['existing'=>$existing]);
        $id = 'i'.bin2hex(random_bytes(10));
        $db->executeStatement("INSERT INTO icons (book,id,png) VALUES (current_setting('drengi.book'),?,?)",[$id,$png]);
        return [$id,null,['name'=>'Иконка счёта','icon'=>$id]];
    }
}

<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class Icons
{
    private const MAX_BYTES = 5*1024*1024;

    public static function check(Connection $db, ?string $id): void
    {
        Problem::check($id===null || $db->fetchOne('SELECT 1 FROM icons WHERE id=?',[$id]),
            'Иконка удалена. Выбери другую.');
    }

    public static function usage(Connection $db, string $id): array
    {
        $rows = $db->fetchAllAssociative('SELECT id,kind FROM objects WHERE icon=? ORDER BY id',[$id]);
        if (!$rows) return [];
        // A catalog key can see accounts and folders, but not necessarily profiles.
        $accountIds = $folderIds = [];
        foreach ($rows as $row) {
            if ($row['kind']==='account') $accountIds[] = $row['id'];
            if ($row['kind']==='folder') $folderIds[] = $row['id'];
        }
        return ['deleteBlocked'=>'Иконка уже используется.']+compact('accountIds','folderIds');
    }

    public static function checkUnused(Connection $db, string $id): void
    {
        if ($usage = self::usage($db,$id)) {
            throw new Problem($usage['deleteBlocked'],409,['code'=>'catalog_in_use']+$usage);
        }
    }

    public static function upload(array $files, array $fields): \stdClass
    {
        $file = $files['file']??null;
        Problem::check(count($files)===1 && $file instanceof UploadedFile && !array_diff(array_keys($fields),
            ['expectedVersion','resetUrl','reason']),'Передай один файл в поле file.');
        Problem::check($file->isValid() && $file->getSize()<=self::MAX_BYTES,'Выбери изображение до 5 МиБ.');
        $bytes = $file->getContent();
        $mime = @getimagesizefromstring($bytes)['mime']??'';
        if (($fields['resetUrl']??null)==='true') $fields['resetUrl'] = true;
        $fields['url'] = 'data:'.$mime.';base64,'.base64_encode($bytes);
        return (object)$fields;
    }

    /** Fit the image into the same transparent square as the browser gallery. Discard metadata. */
    private static function image(mixed $url): string
    {
        Problem::check(is_string($url) && preg_match('~^data:(image/(?:png|jpeg|webp));base64,~D',$url,$header),
            'Передай PNG, JPEG или WebP в виде data URL с Base64.');
        $bytes = base64_decode(substr($url,strlen($header[0])),true);
        Problem::check($bytes!==false && strlen($bytes)<=self::MAX_BYTES,'Проверь Base64 и размер изображения до 5 МиБ.');
        $size = @getimagesizefromstring($bytes);
        Problem::check($size && $size['mime']===$header[1] && min($size[0],$size[1])>0 && $size[0]*$size[1]<=16000000,
            'Выбери PNG, JPEG или WebP до 16 Мп.');
        // Our own PNGs have a single IDAT after IHDR. Preserve all 8 alpha bits on round trips.
        // Only accept an exact match to our encoder, including headers, filters and checksums.
        if ($size[0]===64 && $size[1]===64 && substr($bytes,37,4)==='IDAT') {
            $raw = @gzuncompress(substr($bytes,41,-16),64*257);
            if ($raw!==false && strlen($raw)===64*257) {
                $pixels = implode('',array_map(static fn($row)=>substr($row,1),str_split($raw,257)));
                $png = self::png($pixels);
                if ($png===base64_encode($bytes)) return $png;
            }
        }
        $source = @imagecreatefromstring($bytes);
        Problem::check((bool)$source,'Не удалось открыть изображение.');
        $scale = 64/max($size[0],$size[1]);
        $w = max(1,(int)round($size[0]*$scale));
        $h = max(1,(int)round($size[1]*$scale));
        $image = imagecreatetruecolor(64,64);
        imagealphablending($image,false);
        imagefill($image,0,0,0x7f000000);
        imagecopyresampled($image,$source,intdiv(64-$w,2),intdiv(64-$h,2),0,0,$w,$h,$size[0],$size[1]);
        $pixels = '';
        for ($y=0;$y<64;$y++) for ($x=0;$x<64;$x++) {
            $color = imagecolorat($image,$x,$y);
            // GD stores inverse alpha on a scale from 0 to 127.
            $pixels .= pack('N',($color<<8) | (255-(int)round(($color>>24)*255/127)));
        }
        return self::png($pixels);
    }

    public static function edit(Connection $db, array $data, bool $api=false): array
    {
        if (isset($data['rotate'])) {
            Problem::check($db->fetchOne('SELECT public.book_admin()'),'Только для администратора бюджета.',403);
            $id = $data['rotate'];
            $token = $data['previous']??null;
            Problem::check(is_string($id) && is_string($token) && preg_match(Editor::REQUEST_ID,$token)===1
                && !isset($data['pixels']) && !isset($data['remove']));
            Problem::check($db->executeStatement('UPDATE icons SET public_id=DEFAULT WHERE id=? AND public_id=?',[$id,$token])===1,
                'Ссылка уже изменилась или иконка удалена. Обнови справочник.',409);
            // Do not copy either public link into history or archives.
            return [$id,['name'=>'Ссылка отозвана'],['name'=>'Новая ссылка','icon'=>$id]];
        }
        if (isset($data['remove'])) {
            $id = $data['remove'];
            Problem::check(is_string($id) && !isset($data['pixels']));
            self::check($db,$id);
            self::checkUnused($db,$id);
            $db->executeStatement('DELETE FROM icons WHERE id=?',[$id]);
            return [$id,['name'=>'Иконка счёта'],null];
        }

        $id = null;
        $reset = false;
        if ($api) {
            ['id'=>$id,'fields'=>$fields] = $data;
            $reset = ($fields['resetUrl']??false)===true;
            Problem::check(!array_diff(array_keys($fields),['url','resetUrl'])
                && (!array_key_exists('resetUrl',$fields) || ($id!==null && $reset))
                && ($reset || isset($fields['url'])),'Передай изображение в url или укажи resetUrl при правке.');
            $png = array_key_exists('url',$fields) ? self::image($fields['url']) : null;
            if ($png!==null && $id!==null && $db->fetchOne("SELECT 1 FROM objects WHERE icon=? AND kind='author'",[$id])) {
                throw new Problem('Иконка служит аватаром. Загрузи новую и назначь её нужным счетам.',409,['code'=>'catalog_in_use']);
            }
        } else {
            $input = $data['pixels']??null;
            $pixels = is_string($input) ? base64_decode($input,true) : false;
            Problem::check($pixels!==false && strlen($pixels)===64*64*4,'Некорректная иконка.');
            $png = self::png($pixels);
        }
        if ($png!==null) {
            $existing = $db->fetchOne("SELECT id FROM icons WHERE book=current_setting('drengi.book') AND png=? AND id<>?",[$png,$id??'']);
            if ($existing!==false) throw new Problem('Эта иконка уже есть в галерее.',409,['existing'=>$existing]);
        }
        if ($id!==null) {
            $db->executeStatement('UPDATE icons SET png=coalesce(?,png)'.($reset?',public_id=DEFAULT':'').' WHERE id=?',[$png,$id]);
            return [$id,['name'=>'Иконка счёта'],['name'=>$reset?'Новая ссылка':'Иконка заменена','icon'=>$id]];
        }
        ResourcePolicy::installed()?->addIcon($db);
        $id = 'i'.bin2hex(random_bytes(10));
        $db->executeStatement("INSERT INTO icons (book,id,png) VALUES (current_setting('drengi.book'),?,?)",[$id,$png]);
        return [$id,null,['name'=>'Иконка счёта','icon'=>$id]];
    }

    private static function png(string $pixels): string
    {
        $raw = '';
        foreach (str_split($pixels,64*4) as $row) $raw .= "\0".$row;
        $chunk = static fn($type,$body) => pack('N',strlen($body)).$type.$body.pack('N',crc32($type.$body));
        return base64_encode("\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',64,64,8,6,0,0,0))
            .$chunk('IDAT',gzcompress($raw)).$chunk('IEND',''));
    }
}

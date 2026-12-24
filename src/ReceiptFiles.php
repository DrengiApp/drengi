<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use ZipArchive;

final readonly class ReceiptFiles
{
    private const TYPES = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf'];
    public const MAX = 16*1024*1024;
    public const BATCH = 40*1024*1024;

    public function __construct(private Connection $db) {}

    public static function type(string $content): string
    {
        Problem::check($content!=='' && strlen($content)<=self::MAX,'Файл чека должен быть не больше 16 МиБ.');
        if (str_starts_with($content,'%PDF-')) return 'application/pdf';
        $size = @getimagesizefromstring($content);
        Problem::check($size && isset(self::TYPES[$size['mime']]) && min($size[0],$size[1])>0
            && $size[0]*$size[1]<=32000000,'Нужен снимок JPEG, PNG или WebP до 32 Мп либо PDF.');
        return $size['mime'];
    }

    /** Web uploads and Telegram use the same validation, independent of the client MIME and filename. */
    public static function prepare(array $files): array
    {
        Problem::check(count($files)<=20,'За один раз можно приложить до 20 файлов.');
        $size = 0;
        $out = [];
        foreach ($files as $file) {
            if ($file instanceof UploadedFile) {
                Problem::check($file->isValid() && $file->getSize()<=self::MAX,'Не удалось загрузить файл. Проверь размер.');
                $file = $file->getContent();
            }
            Problem::check(is_string($file),'Проверь вложение чека.');
            $size += strlen($file);
            Problem::check($size<=self::BATCH,'Один чек может занимать до 40 МиБ.');
            $out[] = ['mime'=>self::type($file),'bytes'=>strlen($file),'checksum'=>hash('sha256',$file),'content'=>$file];
        }
        return $out;
    }

    public function save(string $id, array $files): void
    {
        foreach ($files as $i=>$file) {
            $this->db->executeStatement("INSERT INTO receipt_files(receipt,page,mime,bytes,checksum,payload)
                VALUES(?,?,?,?,?,decode(?,'base64'))",
                [$id,$i+1,$file['mime'],$file['bytes'],$file['checksum'],base64_encode($file['content'])]);
        }
    }

    public function listing(string $id): array
    {
        return $this->db->fetchAllAssociative('SELECT id,page,mime,bytes,payload IS NOT NULL AS stored
            FROM receipt_files WHERE NOT previous AND receipt=? ORDER BY page',[$id]);
    }

    public function remove(string $id): void
    {
        $this->db->executeStatement('DELETE FROM receipt_files WHERE NOT previous AND receipt=?',[$id]);
    }

    public function content(string $id): string
    {
        Problem::check(preg_match(Editor::REQUEST_ID,$id)===1,'Проверь файл чека.');
        $encoded = $this->db->fetchOne("SELECT encode(payload,'base64') FROM public.receipt_files
            WHERE NOT previous AND id=?",[$id]);
        Problem::check((bool)$encoded,'Оригинал не найден.',404);
        return base64_decode($encoded,true);
    }

    public function download(string $id): Response
    {
        $content = $this->content($id);
        $type = self::type($content);
        return new Response($content,200,['Content-Type'=>$type,'Cache-Control'=>'no-store',
            'Content-Disposition'=>'attachment; filename="receipt-'.$id.'.'.self::TYPES[$type].'"']);
    }

    public static function path(array $file): string
    {
        Problem::check(is_string($file['id']) && preg_match(Editor::REQUEST_ID,$file['id'])
            && is_string($file['mime']) && isset(self::TYPES[$file['mime']]),'Проверь файл чека.');
        return 'receipts/'.$file['id'].'.'.self::TYPES[$file['mime']];
    }

    public static function validate(array $file, string $bytes): void
    {
        Problem::check(strlen($bytes)===$file['bytes'] && hash('sha256',$bytes)===$file['checksum']
            && self::type($bytes)===$file['mime'],'Файл чека не совпал с описанием.');
    }

    public function fits(): bool
    {
        return $this->db->fetchOne('SELECT coalesce(sum(bytes),0)<=? AND count(*)<=2000
            FROM public.receipt_files WHERE NOT previous AND payload IS NOT NULL',[self::BATCH]);
    }

    /** Bound every ZIP independently of the size of the book. A stale selection never downloads different files. */
    public function parts(): \Generator
    {
        $files = [];
        $size = 0;
        foreach ($this->db->iterateAssociative('SELECT f.id,f.receipt,f.page,f.mime,f.bytes,f.checksum
            FROM receipt_files f JOIN receipts r ON r.id=f.receipt
            WHERE NOT f.previous AND f.payload IS NOT NULL ORDER BY r.created,r.id,f.page') as $file) {
            if ($size+$file['bytes']>self::BATCH || count($files)>=1000) {
                yield $files;
                $files = [];
                $size = 0;
            }
            $files[] = $file;
            $size += $file['bytes'];
        }
        if ($files) yield $files;
    }

    public function batches(?string $token=null): array
    {
        $parts = [];
        foreach ($this->parts() as $files) {
            $id = hash('sha256',implode(',',array_column($files,'id')));
            $parts[$id] = ['id'=>$id,'bytes'=>array_sum(array_column($files,'bytes')),'count'=>count($files)];
            if ($id===$token) $parts[$id]['files'] = $files;
        }
        return $parts;
    }

    public function pack(array $files, string $path): void
    {
        $zip = new ZipArchive();
        Problem::check($zip->open($path,ZipArchive::CREATE|ZipArchive::OVERWRITE)===true,'Не удалось начать выгрузку.',500);
        foreach ($files as $file) {
            $name = self::path($file);
            Problem::check($zip->addFromString($name,$this->content($file['id']))
                && $zip->setCompressionName($name,ZipArchive::CM_STORE),'Не удалось добавить файл.',500);
        }
        $manifest = ['format'=>'drengi-originals/1','files'=>$files];
        Problem::check($zip->addFromString('manifest.json',json_encode($manifest,JSON_THROW_ON_ERROR)) && $zip->close(),
            'Не удалось сохранить архив.',500);
    }

    public function export(string $token): Response
    {
        $files = $this->batches($token)[$token]['files']??null;
        Problem::check((bool)$files,'Состав архива изменился. Обнови список файлов.',409);
        $tmp = tempnam(sys_get_temp_dir(),'receipts-');
        try {
            Problem::check((bool)$tmp,'Не удалось начать выгрузку.',500);
            $this->pack($files,$tmp);
            $body = file_get_contents($tmp);
            Problem::check($body!==false && strlen($body)===filesize($tmp),'Не удалось прочитать архив.',500);
            return new Response($body,200,['Content-Type'=>'application/zip','Cache-Control'=>'no-store',
                'Content-Disposition'=>'attachment; filename="Drengi-receipts-'.substr($token,0,12).'.zip"']);
        } finally {
            if ($tmp && is_file($tmp)) unlink($tmp);
        }
    }

    public function restore(?UploadedFile $upload): array
    {
        $zip = new ZipArchive();
        Problem::check($upload && $upload->isValid() && $upload->getSize()<=BookArchive::MAX_ZIP
            && $zip->open($upload->getPathname(),ZipArchive::RDONLY|ZipArchive::CHECKCONS)===true,
            'Нужен архив оригиналов чеков до 64 МиБ.');
        [$names,$prefix] = BookArchive::inspect($zip);
        Problem::check($prefix==='','Не найдено описание архива чеков.');
        $manifest = json_decode($zip->getFromName('manifest.json'),true,8);
        Problem::check(($manifest['format']??null)==='drengi-originals/1' && is_array($manifest['files']??null)
            && array_is_list($manifest['files']) && count($manifest['files'])<=1000,'Проверь формат архива чеков.');
        unset($names['manifest.json']);
        $added = 0;
        $changed = [];
        foreach ($manifest['files'] as $file) {
            Problem::check(is_array($file) && is_string($file['id']??null)
                && preg_match(Editor::REQUEST_ID,$file['id']),'Проверь описание вложения.');
            $record = $this->db->fetchAssociative('SELECT id,receipt,page,mime,bytes,checksum FROM receipt_files
                WHERE NOT previous AND id=?',[$file['id']]);
            Problem::check($record && $record==$file,'Нет соответствующего чека. Сначала восстанови бюджет.');
            $path = self::path($record);
            Problem::check(isset($names[$path]),'Не найден оригинал чека.');
            unset($names[$path]);
            $bytes = $zip->getFromName($path,self::MAX+1);
            Problem::check(is_string($bytes),'Не удалось прочитать файл чека.');
            self::validate($record,$bytes);
            if ($this->db->executeStatement("UPDATE receipt_files SET payload=decode(?,'base64')
                WHERE NOT previous AND id=? AND payload IS NULL",[base64_encode($bytes),$record['id']])) {
                $changed[$record['receipt']] = true;
                ++$added;
            }
        }
        Problem::check(!$names,'В архиве чеков есть лишние файлы.');
        foreach (array_keys($changed) as $id) {
            $this->db->executeStatement('UPDATE receipts SET revision=revision+1 WHERE id=?',[$id]);
        }
        return compact('added');
    }
}

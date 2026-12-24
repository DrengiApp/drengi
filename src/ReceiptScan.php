<?php
declare(strict_types=1);

namespace Drengi;

/** Decode only pixels. File names, providers and commands never come from the document. */
final class ReceiptScan
{
    private static function run(string $dir, array $command): array
    {
        $process = proc_open(['timeout','-k','1','10','prlimit','--as=536870912','--cpu=8','--fsize=16777216','--',...$command],
            [['file','/dev/null','r'],['pipe','w'],['file','/dev/null','w']],$pipes,$dir,
            ['PATH'=>'/usr/bin:/bin','HOME'=>$dir,'LANG'=>'C']);
        Problem::check(is_resource($process),'Не удалось запустить чтение чека.');
        $text = stream_get_contents($pipes[1],131072);
        fclose($pipes[1]);
        return [proc_close($process),$text];
    }

    private static function photo(string $dir, string $bytes): string
    {
        $image = @imagecreatefromstring($bytes);
        Problem::check((bool)$image,'Не удалось прочитать фотографию.');
        $width = imagesx($image);
        $height = imagesy($image);
        $ratio = min(1,2400/max($width,$height));
        $resized = imagecreatetruecolor(max(1,(int)($width*$ratio)),max(1,(int)($height*$ratio)));
        imagefill($resized,0,0,0xffffff);
        imagecopyresampled($resized,$image,0,0,0,0,imagesx($resized),imagesy($resized),$width,$height);
        $path = $dir.'/photo.jpg';
        Problem::check(imagejpeg($resized,$path,92),'Не удалось подготовить фотографию.');
        return $path;
    }

    public static function pages(array $files): array
    {
        if (!$files) return [];
        $dir = sys_get_temp_dir().'/receipt-'.bin2hex(random_bytes(12));
        Problem::check(mkdir($dir,0700),'Не удалось подготовить страницы чека.');
        $pages = [];
        $size = 0;
        try {
            foreach ($files as $index=>$file) {
                if ($file['mime']==='application/pdf') {
                    Problem::check(file_put_contents($dir.'/in.pdf',$file['content'])===strlen($file['content']),
                        'Не удалось подготовить PDF.');
                    [$status] = self::run($dir,['pdftoppm','-l','21','-jpeg','-scale-to','2200','in.pdf','pdf'.$index]);
                    $paths = glob($dir.'/pdf'.$index.'-*.jpg');
                    Problem::check($status===0 && $paths,'Не удалось прочитать PDF. Проверь файл и защиту паролем.');
                    natsort($paths);
                } else {
                    $paths = [self::photo($dir,$file['content'])];
                }
                Problem::check(count($pages)+count($paths)<=20,'Для распознавания нужно не больше 20 страниц.');
                foreach ($paths as $path) {
                    [$status,$output] = self::run($dir,['ZXingReader','-1','-format','QRCode',basename($path)]);
                    Problem::check(in_array($status,[0,1],true),'Не удалось прочитать QR-код на странице.');
                    preg_match_all('/ QRCode "([^"\r\n]+)"$/m',$output,$codes);
                    $size += filesize($path);
                    Problem::check($size<=ReceiptFiles::BATCH,'Слишком большой объём страниц для распознавания.');
                    $pages[] = ['codes'=>$codes[1],'image'=>file_get_contents($path)];
                    unlink($path);
                }
            }
        } finally {
            foreach (glob($dir.'/*') as $path) unlink($path);
            rmdir($dir);
        }
        return $pages;
    }

    public static function fiscal(string $source, array $pages): ?array
    {
        $codes = [$source];
        foreach ($pages as $page) array_push($codes,...$page['codes']);
        $found = null;
        foreach ($codes as $text) {
            $qr = ReceiptFormat::recognize($text);
            if (!$qr) continue;
            Problem::check(!$found || $found['fiscal']===$qr['fiscal'],
                'На страницах разные чеки. Загрузи каждую покупку отдельно.');
            $found = $qr+['link'=>$text];
        }
        return $found;
    }
}

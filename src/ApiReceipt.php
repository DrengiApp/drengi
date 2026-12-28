<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Only source text, ordered file bytes and optional payment hints cross the API boundary. */
final readonly class ApiReceipt
{
    private array $fields;
    private array $files;

    public function __construct(mixed $input, bool $standalone, array $uploads=[])
    {
        $allowed = $standalone ? ['source','pages','accountId','assetId'] : ['source','pages'];
        Problem::check($input instanceof \stdClass && !array_diff(array_keys((array)$input),$allowed),'Проверь поля чека.');
        $fields = [];
        foreach (['accountId'=>'account','assetId'=>'asset'] as $name=>$field) {
            if (!property_exists($input,$name)) continue;
            $id = $input->$name;
            Problem::check(is_string($id) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$id),'Проверь '.$name.'.');
            $fields[$field] = $id;
        }
        $pages = $uploads;
        $types = [];
        if (property_exists($input,'pages')) {
            Problem::check(!$uploads && is_array($input->pages) && array_is_list($input->pages)
                && count($input->pages)>=1 && count($input->pages)<=20,'Передай от 1 до 20 файлов чека.');
            foreach ($input->pages as $url) {
                Problem::check(is_string($url) && preg_match('~^data:(image/(?:jpeg|png|webp)|application/pdf);base64,~D',$url,$header),
                    'Передай фото или PDF в виде data URL с Base64.');
                $bytes = base64_decode(substr($url,strlen($header[0])),true);
                Problem::check($bytes!==false,'Проверь Base64 файла чека.');
                $pages[] = $bytes;
                $types[] = $header[1];
            }
        }
        $source = property_exists($input,'source') ? $input->source : '';
        Problem::check(is_string($source) && mb_strlen($source)<=32000 && !str_contains($source,"\0")
            && (trim($source)!=='' || $pages),'Передай содержимое QR-кода, текст чека или файлы.');
        $this->fields = ['source'=>$source]+$fields;
        $this->files = ReceiptFiles::prepare($pages);
        Problem::check(!$types || $types===array_column($this->files,'mime'),'Тип файла чека не совпадает с содержимым.');
    }

    public function fingerprintData(): array
    {
        return $this->fields+['pages'=>array_column($this->files,'checksum')];
    }

    public function enqueue(Connection $db, Receipts $inbox, string $id, ?array $expense): void
    {
        $params = ['request'=>$id]+$this->fields;
        if ($expense) {
            $params += ['op'=>$expense['op'],'version'=>$expense['version']];
        } else {
            if (isset($params['account'])) Problem::check((bool)$db->fetchOne(
                "SELECT 1 FROM objects WHERE id=? AND kind='account' AND NOT hidden",[$params['account']]),'Проверь счёт чека.');
            if (isset($params['asset'])) Problem::check((bool)$db->fetchOne(
                'SELECT 1 FROM assets WHERE id=? AND NOT hidden',[$params['asset']]),'Проверь валюту списания.');
        }
        $result = $inbox->enqueue($params,$this->files);
        Problem::check(!$result['duplicate'],'Этот чек уже есть в бюджете. Проверь покупку в «Чеках».',409);
    }
}

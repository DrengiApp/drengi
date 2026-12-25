<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Map a public catalog request to the same commands as the budget editor. */
final class ApiCatalog
{
    public const ITEMS = ['accounts'=>'account','categories'=>'category','sources'=>'source','assets'=>'asset','tags'=>'tag'];
    public const RESOURCES = self::ITEMS + ['icons'=>'icon'];

    public static function etag(string $key, string $resource, string $id, int $version): string
    {
        return '"'.hash('sha256',json_encode([$key,$resource,$id,$version],JSON_THROW_ON_ERROR)).'"';
    }

    private static function item(Connection $db, string $kind, string $id): array
    {
        if ($kind==='icon') {
            Problem::check((bool)$db->fetchOne('SELECT 1 FROM icons WHERE id=?',[$id]),'Иконка не найдена.',404);
            return compact('kind');
        }
        $row = $kind==='asset'
            ? $db->fetchAssociative('SELECT name,code,crypto,scale,hidden,main,auto_rate FROM assets WHERE id=?',[$id])
            : $db->fetchAssociative('SELECT kind,name FROM objects WHERE id=?',[$id]);
        Problem::check($row && ($kind==='asset' || $row['kind']===$kind || ($kind==='account' && $row['kind']==='folder')),
            'Элемент справочника не найден.',404);
        return $row;
    }

    public static function merge(Connection $db, string $resource, string $id, mixed $targetId): array
    {
        Problem::check(is_string($targetId) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$targetId),'Укажи targetId.');
        $kind = substr($resource,0,-5); // accountMerge, categoryMerge, ...
        $field = self::item($db,$kind,$id)['kind']??'asset';
        $target = self::item($db,$kind,$targetId)['kind']??'asset';
        Problem::check($field===$target,'Счета можно объединять со счетами, а папки с папками.');
        return ['field'=>$field,'merge'=>$id,'value'=>$targetId];
    }

    public static function command(Connection $db, Reports $read, array $data, string $key): array
    {
        ['resource'=>$resource,'id'=>$id,'fields'=>$fields] = $data;
        if (str_ends_with($resource,'Merge')) {
            Problem::check(!array_diff(array_keys($fields),['targetId','previewToken'])
                && is_string($fields['previewToken']??null) && preg_match('/^[a-f0-9]{64}$/D',$fields['previewToken']),
                'Передай targetId и previewToken из предпросмотра объединения.');
            return ['bulk',self::merge($db,$resource,$id,$fields['targetId']??null)+['token'=>$fields['previewToken']]];
        }
        $create = $id===null;
        $kind = $create ? self::RESOURCES[$resource] : $resource;
        if ($create && $kind==='account') {
            $kind = $fields['kind']??'account';
            Problem::check(in_array($kind,['account','folder'],true),'Выбери счёт или папку.');
        }
        if (!$create) {
            $row = self::item($db,$kind,$id);
            $kind = $row['kind']??'asset';
            $revision = $read->catalogVersion();
            if (isset($data['ifMatch'])) {
                if (!hash_equals(self::etag($key,$resource,$id,$revision),$data['ifMatch'])) {
                    // A newly assigned icon is now in use, even if it was free at the last GET.
                    if ($kind==='icon') Icons::checkUnused($db,$id);
                    throw new Problem('Перечитай элемент перед удалением.',412,['code'=>'version_conflict']);
                }
                if ($kind==='icon') return ['icon',['remove'=>$id]];
                return ['remove',compact('kind','id','revision')];
            }
            if ($revision!==$data['version']) {
                throw new Problem('Справочники изменились. Перечитай данные перед правкой.',409,['code'=>'version_conflict']);
            }
        }

        if ($kind==='icon') return ['icon',compact('id','fields')];
        $allowed = ['name','hidden'];
        if ($kind==='asset') {
            array_push($allowed,'code','scale','crypto',$create?'instrument':'main');
        } else {
            $allowed[] = 'parentId';
            if ($create && $resource==='accounts') array_push($allowed,'kind','debt');
            if ($kind==='account' || $kind==='folder') array_push($allowed,'description','iconId');
            if ($kind==='account') array_push($allowed,'excluded','preferredAssetId','allowed');
        }
        Problem::check($fields && !array_diff(array_keys($fields),$allowed),'Проверь поля элемента справочника.');
        $mapped = [];
        foreach ($fields as $key=>$value) {
            Problem::check(match ($key) {
                'name','kind'=>is_string($value) && preg_match('/\S/u',$value) && !str_contains($value,"\0"),
                'description'=>is_string($value),
                'code'=>is_string($value) && preg_match('/^[a-zA-Z0-9._-]{1,18}$/D',$value),
                'parentId','preferredAssetId','iconId'=>$value===null || (is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$value)),
                'instrument'=>is_string($value) && $value!=='' && !str_contains($value,"\0"),
                'allowed'=>is_array($value) && array_all($value,static fn($v)=>is_string($v))
                    && count($value)===count(array_unique($value)),
                'scale'=>is_int($value),
                default=>is_bool($value),
            },'Проверь поле '.$key.'.');
            $mapped[match ($key) {'parentId'=>'parent','preferredAssetId'=>'preferred','iconId'=>'icon',default=>$key}] = $value;
        }
        if ($create) {
            if (isset($mapped['instrument'])) {
                Problem::check(!$db->fetchOne('SELECT 1 FROM assets WHERE instrument=?',[$mapped['instrument']]),
                    'Этот инструмент уже есть в бюджете.');
            }
            return ['add',['kind'=>$kind]+$mapped];
        }
        // The catalog version was checked under the book lock. Transactions may have advanced the ledger.
        $mapped['revision'] = $read->version();
        return match ($kind) {
            'asset'=>['asset',['asset'=>$id]+$mapped+$row],
            'account'=>['settings',['account'=>$id]+$mapped],
            default=>['settings',['object'=>$id]+$mapped+['name'=>$row['name']]],
        };
    }
}

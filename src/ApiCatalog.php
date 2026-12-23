<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Map a public catalog request to the same commands as the budget editor. */
final class ApiCatalog
{
    public const ITEMS = ['accounts'=>'account','categories'=>'category','sources'=>'source','assets'=>'asset','tags'=>'tag'];

    public static function command(Connection $db, Reports $read, array $data): array
    {
        ['resource'=>$resource,'id'=>$id,'fields'=>$fields] = $data;
        $create = $id===null;
        $kind = $create ? self::ITEMS[$resource] : $resource;
        if ($create && $kind==='account') {
            $kind = $fields['kind']??'account';
            Problem::check(in_array($kind,['account','folder'],true),'Выбери счёт или папку.');
        }
        if (!$create) {
            $row = $kind==='asset'
                ? $db->fetchAssociative('SELECT name,code,crypto,scale,hidden,main,auto_rate FROM assets WHERE id=?',[$id])
                : $db->fetchAssociative('SELECT kind,name FROM objects WHERE id=?',[$id]);
            Problem::check($row && ($kind==='asset' || $row['kind']===$kind || ($kind==='account' && $row['kind']==='folder')),
                'Элемент справочника не найден.',404);
            $kind = $row['kind']??'asset';
            if ($read->catalogVersion()!==$data['version']) {
                throw new Problem('Справочники изменились. Перечитай данные перед правкой.',409,['code'=>'version_conflict']);
            }
        }

        $allowed = ['name','hidden'];
        if ($kind==='asset') {
            array_push($allowed,'code','scale','crypto',$create?'instrument':'main');
        } else {
            $allowed[] = 'parentId';
            if ($create && $resource==='accounts') array_push($allowed,'kind','debt');
            if ($kind==='account') array_push($allowed,'excluded','preferredAssetId','allowed');
        }
        Problem::check($fields && !array_diff(array_keys($fields),$allowed),'Проверь поля элемента справочника.');
        $mapped = [];
        foreach ($fields as $key=>$value) {
            Problem::check(match ($key) {
                'name','kind'=>is_string($value) && preg_match('/\S/u',$value) && !str_contains($value,"\0"),
                'code'=>is_string($value) && preg_match('/^[a-zA-Z0-9._-]{1,18}$/D',$value),
                'parentId','preferredAssetId'=>$value===null || (is_string($value) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$value)),
                'instrument'=>is_string($value) && $value!=='' && !str_contains($value,"\0"),
                'allowed'=>is_array($value) && array_all($value,static fn($v)=>is_string($v))
                    && count($value)===count(array_unique($value)),
                'scale'=>is_int($value),
                default=>is_bool($value),
            },'Проверь поле '.$key.'.');
            $mapped[match ($key) {'parentId'=>'parent','preferredAssetId'=>'preferred',default=>$key}] = $value;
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

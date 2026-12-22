<?php
declare(strict_types=1);

namespace Drengi;

final class SnapshotFixture
{
    public static function create(string $path): void
    {
        $object = ['hidden_in_tree'=>0,'parent_id'=>null];
        $entry = ['currency_id'=>'1','author_id'=>'7'];
        $posting = $entry + ['group_id'=>null,'match_status'=>'exact'];
        $transfer = $posting + ['kind'=>'transfer','operation_date'=>'2024-01-01 12:00:00','oper_timestamp'=>1704106800];
        $tables = [
            'icons'=>[],
            'currencies'=>[['id'=>'1','name'=>'Евро','code'=>'EUR','ratio'=>1,'scale'=>2,'crypto'=>0,'hidden'=>0,
                'is_default'=>1,'web_order'=>1,'auto_update'=>1,'rate'=>'1.000000','investing'=>0]],
            'objects'=>[
                ['id'=>'10','kind'=>'account','name'=>'Карта','parent_id'=>'9','hidden'=>0,'hidden_in_tree'=>1,
                    'icon_id'=>'41','owner_id'=>'7','credit_card'=>1,'auto_hide'=>0,'description'=>'Виртуальная карта'],
                $object + ['id'=>'20','kind'=>'account','name'=>'Кошелёк'],
                $object + ['id'=>'30','kind'=>'category','name'=>'Кафе'],
                ['id'=>'9','kind'=>'folder','name'=>'Старые счета','parent_id'=>null,'hidden'=>1,'hidden_in_tree'=>1],
            ],
            'authors'=>[['id'=>'7','member_name'=>'Автор снимка','email'=>'author@example.test','postings'=>3,
                'access_label'=>'Редактор','member_json'=>'{"permissionsView":true}']],
            'members'=>[
                ['position'=>0,'name'=>'Автор снимка','email'=>'author@example.test','postings'=>3,'role'=>'Редактор'],
                ['position'=>1,'name'=>'Участник без проводок','email'=>'member@example.test','postings'=>0,'role'=>'Читатель'],
            ],
            'reference_cards'=>[['object_id'=>'30','section'=>'categories','hints'=>'Кофе','personal'=>1,'controls_json'=>'{}']],
            'changes'=>[['revision'=>'501','date'=>'2024-01-02 12:05:00','object_type'=>'3','object_id'=>'102','action'=>'2']],
            'web_history'=>[['position'=>0,'observed_utc'=>'2024-01-03T09:00:00Z','posting_id'=>'102',
                'event_text'=>'Изменена транзакция 102']],
            'tags'=>[$object + ['id'=>'8','name'=>'Обед','web_count'=>1,'family_visible'=>1,'owner_id'=>'7']],
            'posting_tags'=>[['posting_id'=>'102','tag_id'=>'8']],
            'opening_balances'=>[$entry + ['backup_line'=>4,'place_id'=>'10','amount_minor'=>10000,'operation_date'=>'2001-01-01 00:00:00']],
            'postings'=>[
                $transfer + ['id'=>'100','peer_id'=>'101','place_id'=>'10','object_id'=>'20','amount_minor'=>-3000],
                $transfer + ['id'=>'101','peer_id'=>'100','place_id'=>'20','object_id'=>'10','amount_minor'=>3000],
                $posting + ['id'=>'102','kind'=>'expense','operation_date'=>'2024-01-02 12:00:00','oper_timestamp'=>1704193200,
                    'place_id'=>'10','object_id'=>'30','amount_minor'=>-125,'comment'=>'Кофе [Обед]'],
            ],
            'pairs'=>[['debit_id'=>'100','credit_id'=>'101','kind'=>'transfer']],
            'balances'=>[
                ['as_of'=>'2024-01-01','currency_id'=>'1','place_id'=>'10','amount_minor'=>7000],
                ['as_of'=>'2024-01-01','currency_id'=>'1','place_id'=>'20','amount_minor'=>3000],
                ['as_of'=>'current','currency_id'=>'1','place_id'=>'10','amount_minor'=>6875],
                ['as_of'=>'current','currency_id'=>'1','place_id'=>'20','amount_minor'=>3000],
            ],
        ];
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Не удалось создать тестовый снимок.');
        }
        $manifest = ['format'=>'drebedengi-snapshot/1','jsonl'=>[]];
        $sums = '';
        $add = static function (string $file, string $contents) use ($zip, &$sums): void {
            $zip->addFromString('sample/'.$file, $contents);
            $sums .= hash('sha256', $contents)."  $file\n";
        };
        $chunk = static fn($type,$body) => pack('N',strlen($body)).$type.$body.pack('N',crc32($type.$body));
        foreach (['41','42'] as $id) {
            $png = "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',1,1,8,6,0,0,0))
                .$chunk('IDAT',gzcompress(pack('CCCCC',0,(int)$id,160,220,255))).$chunk('IEND','');
            $icon = "icons/$id.png";
            $tables['icons'][] = ['id'=>$id,'path'=>$icon,'width'=>1,'height'=>1,'kind'=>'custom',
                'sha256'=>hash('sha256',$png),'url'=>"https://example.test/$icon"];
            $add($icon,$png);
        }
        foreach ($tables as $table=>$rows) {
            $file = "data/jsonl/$table.jsonl";
            $manifest['jsonl'][] = ['table'=>$table,'path'=>$file,'rows'=>count($rows)];
            $add($file, implode('', array_map(static fn($r)=>json_encode($r, JSON_THROW_ON_ERROR)."\n", $rows)));
        }
        $add('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        $zip->addFromString('sample/SHA256SUMS', $sums);
        $zip->close();
    }
}

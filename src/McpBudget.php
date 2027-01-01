<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Keep IDs for follow-up calls, add readable labels and omit REST navigation. */
final class McpBudget
{
    private array $catalogs = [];
    private string $zone;

    public function __construct(private ApiV1 $api, private Connection $db) {}

    public function call(string $tool, array $args): array
    {
        $profile = $this->api->read('budget',null,[]);
        $budget = ['id'=>$profile['id'],'name'=>$profile['name']];
        $this->zone = $args['timezone']??$profile['timezone']??'UTC';
        if (in_array($tool,['summary','breakdown','statement','peer_statement'],true)) {
            Problem::check(isset($args['period']) || isset($args['from'],$args['to']),'Укажи период или обе даты.');
        }
        if ($tool==='get_budget') {
            return compact('budget')+array_intersect_key($profile,array_flip([
                'member','role','permissions','timezone','mainAsset','revision','catalogVersion',
            ]));
        }
        $result = match ($tool) {
            'find_catalog'=>$this->find($args),
            'list_icons'=>self::slice(array_map(self::icon(...),$this->api->read('icons',null,
                isset($args['ids']) ? ['ids'=>implode(',',$args['ids'])] : [])['items']),$args),
            'get_icon'=>$this->getIcon($args['id'],$profile['permissions']),
            'breakdown'=>$this->breakdown($args,$profile),
            'get_transaction'=>$this->transaction($this->api->read('transaction',$args['id'],
                !empty($args['timeDetails'])?['timeDetails'=>'true']:[]))+['timezone'=>$this->zone],
            'get_receipt_status'=>self::webLinkOnly($this->api->read('receipt',$args['receiptId'],[])),
            'search_transactions','statement','peer_statement'=>$this->page($tool,$args),
            'settlement'=>$this->settlement($args),
            'preview_time_change'=>$this->timePreview($args),
            'balances','summary'=>$this->totals($tool,$args),
            'request_status'=>self::webLinkOnly($this->api->read('request',$args['requestId'],[])),
            default=>$this->write($tool,$args),
        };
        return compact('budget')+$result;
    }

    private static function icon(array $data): array
    {
        return array_intersect_key($data,array_flip(['id','createdAt','url','version','deleteBlocked','accountIds','folderIds']));
    }

    private function getIcon(string $id, array $permissions): array
    {
        $data = $this->api->read('icon',$id,[]);
        // Show the impact of replacement. API detail already includes usage for callers allowed to delete.
        if (in_array('catalog:update',$permissions,true) && !in_array('catalog:delete',$permissions,true)) {
            $data += Icons::usage($this->db,$id);
        }
        return self::icon($data)+['mimeType'=>'image/png','png'=>$this->db->fetchOne('SELECT png FROM icons WHERE id=?',[$id])];
    }

    private static function webLinkOnly(array $data): array
    {
        if (isset($data['links']['web'])) $data['links']=array_intersect_key($data['links'],['web'=>1,'receiptWeb'=>1]);
        else unset($data['links']);
        return $data;
    }

    private function timePreview(array $args): array
    {
        $args['limit']??=20;
        $preview=$this->api->mcpWrite('timePreview',null,'',$args);
        foreach ($preview['items'] as &$item) $item['lines']=array_map($this->describe(...),$item['lines']);
        return $preview;
    }

    private function write(string $tool, array $args): array
    {
        $request = $args['requestId'];
        unset($args['requestId']);
        if ($tool==='create_receipt') return self::webLinkOnly($this->api->mcpWrite('receipts',null,$request,$args));
        if ($tool==='apply_time_change') return self::webLinkOnly($this->api->mcpWrite('timeChange',null,$request,$args));
        if ($tool==='create_catalog_item') {
            $catalog = $args['catalog'];
            Problem::check(isset(ApiCatalog::ITEMS[$catalog]),'Выбери справочник.');
            unset($args['catalog']);
            $saved = self::webLinkOnly($this->api->mcpWrite($catalog,null,$request,$args));
            if (!$saved['replayed']) $saved['item'] = $this->catalog($catalog)[$saved['resourceId']];
            return $saved;
        }
        if ($tool==='create_icon' || $tool==='edit_icon' || $tool==='delete_icon') {
            $method = match ($tool) {'create_icon'=>'POST','edit_icon'=>'PATCH','delete_icon'=>'DELETE'};
            $id = $args['id']??null;
            unset($args['id']);
            $saved = self::webLinkOnly($this->api->mcpWrite($id===null?'icons':'icon',$id,$request,$args,$method));
            if (!$saved['replayed'] && $method!=='DELETE') {
                $saved['item'] = self::icon($this->api->read('icon',$saved['resourceId'],[]));
            }
            return $saved;
        }
        if (in_array($tool,['rename_account','edit_account_description','set_account_icon'],true)) {
            $id = $args['id'];
            unset($args['id']);
            return self::webLinkOnly($this->api->mcpWrite('account',$id,$request,$args,'PATCH'));
        }
        if ($tool==='edit_transaction' || $tool==='void_transaction') {
            $resource = $tool==='edit_transaction' ? 'transaction' : 'void';
            $id = $args['id'];
            unset($args['id']);
            $saved = $this->api->mcpWrite($resource,$id,$request,$args,$resource==='transaction'?'PATCH':'POST');
        } else {
            $fields = ['lines'=>self::createLines($tool,$args)]+array_intersect_key($args,array_flip(['reason','timezone','related','externalLinks','receipt']));
            $saved = $this->api->mcpWrite('transactions',null,$request,$fields);
        }
        // A replay can refer to an operation edited or cancelled later. Keep the historical receipt intact.
        if (!$saved['replayed'] && isset($saved['links']['transaction'])) {
            $saved['transaction'] = $this->transaction($this->api->read('transaction',$saved['transactionId'],[]));
        }
        return self::webLinkOnly($saved);
    }

    private static function createLines(string $tool, array $args): array
    {
        $type = match ($tool) {
            'create_expense'=>'expense','create_income'=>'income','create_transfer'=>'transfer','create_exchange'=>'exchange',
        };
        $line = ['type'=>$type,'occurredAt'=>$args['occurredAt']];
        $asset = $args['assetId'];
        if ($type==='expense' || $type==='income') {
            $line += ['accountId'=>$args['accountId'],'assetId'=>$asset];
            $lines = [];
            foreach ($args['items'] as $item) {
                $item = (array)$item;
                if ($type==='expense') $item['amount'] = '-'.$item['amount'];
                $lines[] = $line+$item;
            }
            return $lines;
        }
        Problem::check(isset($args['receivedAssetId'])===isset($args['receivedAmount']),
            'Вместе укажи валюту и сумму зачисления.');
        $from = $args['accountId']??$args['fromAccountId'];
        $to = $args['accountId']??$args['toAccountId'];
        $line += array_intersect_key($args,['note'=>true,'tagIds'=>true]);
        $lines = [
            $line+['accountId'=>$from,'assetId'=>$asset,'amount'=>'-'.$args['amount']],
            $line+['accountId'=>$to,'assetId'=>$args['receivedAssetId']??$asset,'amount'=>$args['receivedAmount']??$args['amount']],
        ];
        if (isset($args['fee'])) {
            $fee = (array)$args['fee'];
            $fee['amount'] = '-'.$fee['amount'];
            $lines[] = ['type'=>'expense','occurredAt'=>$args['occurredAt']]+$fee+['accountId'=>$from,'assetId'=>$asset];
        }
        return $lines;
    }

    private function catalog(string $kind): array
    {
        if (isset($this->catalogs[$kind])) return $this->catalogs[$kind];
        $rows = array_column($this->api->read($kind,null,[])['items'],null,'id');
        foreach ($rows as &$row) {
            unset($row['links'],$row['actions']);
            if ($kind!=='accounts') unset($row['version']);
            $path = [$row['name']];
            $parent = $row['parentId']??null;
            $seen = [];
            while ($parent!==null && isset($rows[$parent]) && !isset($seen[$parent])) {
                $seen[$parent] = true;
                $ancestor = $rows[$parent];
                if ($ancestor['hidden']) $row['hidden'] = true;
                array_unshift($path,$ancestor['name']);
                $parent = $ancestor['parentId'];
            }
            $row['path'] = implode(' / ',$path);
        }
        return $this->catalogs[$kind] = $rows;
    }

    private function label(string $kind, string $id): string
    {
        $item = $this->catalog($kind)[$id]??[];
        return $item['code']??$item['path']??$id;
    }

    private static function slice(array $items, array $args): array
    {
        $start = $args['offset']??0;
        $limit = $args['limit']??20;
        return ['items'=>array_slice($items,$start,$limit),'nextOffset'=>$start+$limit<count($items)?$start+$limit:null];
    }

    private function find(array $args): array
    {
        $catalog = $args['catalog'];
        $normalize = static fn($s)=>str_replace('ё','е',mb_strtolower(trim($s)));
        $query = $normalize($args['query']??'');
        $items = [];
        foreach ($this->catalog($catalog) as $row) {
            if (!($args['includeHidden']??false) && ($row['hidden']??$row['archived']??false)) continue;
            $text = $row['path'].' '.($row['code']??'').' '.$row['id'];
            if (str_contains($normalize($text),$query)) $items[] = $row;
        }
        return compact('catalog')+self::slice($items,$args);
    }

    private function describe(array $row): array
    {
        $row=self::webLinkOnly($row);
        $row['assetCode'] = $this->label('assets',$row['assetId']);
        foreach (['account'=>'accounts','category'=>'categories','source'=>'sources','author'=>'authors'] as $name=>$kind) {
            if (isset($row[$name.'Id'])) $row[$name] = $this->label($kind,$row[$name.'Id']);
        }
        if (array_key_exists('occurredAt',$row)) {
            $row['localTime'] = $row['occurredAt']===null ? null :
                (new \DateTimeImmutable($row['occurredAt']))->setTimezone(Clock::zone($this->zone))->format('c');
            $row['tags'] = array_map(fn($id)=>$this->label('tags',$id),$row['tagIds']);
        }
        foreach (['initial','incoming','outgoing','closing','running'] as $name) {
            if (isset($row[$name.'Minor'])) $row[$name] = $this->api->amount($row['assetId'],$row[$name.'Minor']);
        }
        return $row;
    }

    private function transaction(array $tx): array
    {
        unset($tx['actions']);
        $tx=self::webLinkOnly($tx);
        $tx['lines'] = array_map($this->describe(...),$tx['lines']);
        return $tx;
    }

    private static function decimal(string $minor,int $scale): string
    {
        return bcdiv($minor,'1'.str_repeat('0',$scale),$scale);
    }

    private function settlement(array $q): array
    {
        $account=$q['account'];
        unset($q['account']);
        $data=$this->api->read('settlement',$account,$q);
        $data=self::webLinkOnly($data);
        $data['account']=$this->label('accounts',$account);
        foreach ($data['balances'] as &$row) {
            foreach (['own','peer'] as $side) {
                $row[$side.'Amount']=self::decimal($row[$side.'Minor'],$row[$side]['scale']??$row['scale']);
            }
            $row['difference']=self::decimal($row['differenceMinor'],$row['scale']);
        }
        foreach ($data['marks'] as &$mark) {
            foreach (['amounts','own','peer'] as $field) {
                if (!isset($mark[$field])) continue;
                foreach ($mark[$field] as &$amount) $amount['amount']=self::decimal($amount['minor'],$amount['scale']);
                unset($amount);
            }
        }
        return $data;
    }

    private function page(string $tool, array $q): array
    {
        $peer = $tool==='peer_statement';
        $statement = $tool==='statement' || $peer;
        $id = $statement ? $q['account'] : null;
        if ($statement) unset($q['account']);
        if (isset($q['timeDetails'])) $q['timeDetails']=$q['timeDetails']?'true':'false';
        $q['limit'] = (string)($q['limit']??20);
        $data = $this->api->read($peer?'peerStatement':($statement?'statement':'transactions'),$id,$q);
        if ($statement) $data['account'] = $this->label('accounts',$id);
        if ($peer) {
            foreach ($data['assets'] as &$unit) $unit['initial']=self::decimal($unit['initialMinor'],$unit['scale']);
            $units=array_column($data['assets'],null,'key');
            foreach ($data['items'] as &$r) {
                $u=$units[$r['assetKey']];
                $r['assetCode']=$u['code'];
                $r['amount']=self::decimal($r['minor'],$u['scale']);
                $r['running']=self::decimal($r['runningMinor'],$u['scale']);
                $r['localTime']=(new \DateTimeImmutable($r['occurredAt']))->setTimezone(Clock::zone($this->zone))->format('c');
            }
        } else {
            if ($statement) $data['totals'] = array_map($this->describe(...),$data['totals']);
            $data['items'] = array_map($statement ? $this->describe(...) : $this->transaction(...),$data['items']);
        }
        $next = $data['links']['next'];
        if ($next) parse_str(parse_url($next,PHP_URL_QUERY),$query);
        $data['nextCursor'] = $query['cursor']??null;
        return self::webLinkOnly($data);
    }

    private function totals(string $tool, array $q): array
    {
        $data = $this->api->read($tool,null,$q);
        $data=self::webLinkOnly($data);
        $data['items'] = array_map($this->describe(...),$data['items']);
        if (isset($data['valuation'])) $data['valuation'] = $this->describe($data['valuation']);
        return $data;
    }

    private function breakdown(array $q, array $profile): array
    {
        Problem::check(in_array('transactions:read',$profile['permissions'],true),'Нужен доступ к журналу.',403);
        $q=Selection::resolve($this->db,$this->zone,$q);
        $group = $q['groupBy']??'category';
        $kind = $q['kind']==='expense' ? 'categories' : 'sources';
        $target = $q['target'] ??= $q['asset']??$profile['mainAsset']['id']??'';
        $groups = $missing = [];
        $sum = '0';
        // Aggregate the same rounded, converted amounts as the screen. Each posting belongs to one group.
        foreach ((new Reports($this->db,$this->zone))->reportRows($q) as $row) {
            $key = ($group==='category'?'':$row['period']).':'.($group==='period'?'':$row['ref']);
            if (!isset($groups[$key])) {
                $item = ['minor'=>'0','count'=>0];
                if ($group!=='category') $item['period'] = $row['period'];
                if ($group!=='period') $item += ['ref'=>$row['ref'],'path'=>$this->label($kind,$row['ref'])];
                $groups[$key] = $item;
            }
            $groups[$key]['count'] += $row['n'];
            if ($row['missing']!==null) {
                $missing[$row['missing']] = true;
                $groups[$key]['minor'] = null;
            } elseif ($groups[$key]['minor']!==null) {
                $minor = ltrim($row['minor'],'-');
                $groups[$key]['minor'] = bcadd($groups[$key]['minor'],$minor,0);
                $sum = bcadd($sum,$minor,0);
            }
        }
        ksort($groups,SORT_STRING);
        foreach ($groups as &$item) {
            $item['amount'] = $item['minor']===null ? null : $this->api->amount($target,$item['minor']);
            unset($item['minor']);
        }
        return ['kind'=>$q['kind'],'from'=>$q['from'],'to'=>$q['to'],'timezone'=>$this->zone,'mode'=>$q['mode']??'historical',
            'assetId'=>$target,'assetCode'=>$this->label('assets',$target),'total'=>$missing?null:$this->api->amount($target,$sum),
            'links'=>$this->api->viewLink('report',$q+['section'=>$q['kind'],'mode'=>'historical','include'=>1]),
            'missingAssetIds'=>array_map('strval',array_keys($missing))]+self::slice(array_values($groups),$q);
    }
}

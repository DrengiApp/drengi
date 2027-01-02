<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

/** Bearer API. Only explicit response fields and links cross the integration boundary. */
final class ApiV1
{
    private const ROOT = '/api/v1';
    private const BUDGET = self::ROOT.'/budgets/{budget}';
    public const PATHS = [
        'root'=>self::ROOT, 'openapi'=>self::ROOT.'/openapi.json', 'budgets'=>self::ROOT.'/budgets',
        'budget'=>self::BUDGET, 'accounts'=>self::BUDGET.'/accounts', 'account'=>self::BUDGET.'/accounts/{id}',
        'icons'=>self::BUDGET.'/icons', 'icon'=>self::BUDGET.'/icons/{id}',
        'assets'=>self::BUDGET.'/assets', 'asset'=>self::BUDGET.'/assets/{id}', 'instruments'=>self::BUDGET.'/instruments',
        'categories'=>self::BUDGET.'/categories', 'category'=>self::BUDGET.'/categories/{id}',
        'sources'=>self::BUDGET.'/sources', 'source'=>self::BUDGET.'/sources/{id}',
        'tags'=>self::BUDGET.'/tags', 'tag'=>self::BUDGET.'/tags/{id}', 'authors'=>self::BUDGET.'/authors',
        'accountMerge'=>self::BUDGET.'/accounts/{id}/merge', 'assetMerge'=>self::BUDGET.'/assets/{id}/merge',
        'categoryMerge'=>self::BUDGET.'/categories/{id}/merge', 'sourceMerge'=>self::BUDGET.'/sources/{id}/merge',
        'tagMerge'=>self::BUDGET.'/tags/{id}/merge',
        'balances'=>self::BUDGET.'/balances', 'rates'=>self::BUDGET.'/rates',
        'summary'=>self::BUDGET.'/summary',
        'timePreview'=>self::BUDGET.'/time-changes/preview', 'timeChange'=>self::BUDGET.'/time-changes',
        'transactions'=>self::BUDGET.'/transactions', 'transaction'=>self::BUDGET.'/transactions/{id}',
        'receipts'=>self::BUDGET.'/receipts', 'receipt'=>self::BUDGET.'/receipts/{id}',
        'void'=>self::BUDGET.'/transactions/{id}/void', 'request'=>self::BUDGET.'/requests/{id}',
        'statement'=>self::BUDGET.'/accounts/{id}/statement', 'changes'=>self::BUDGET.'/changes',
        'settlement'=>self::BUDGET.'/accounts/{id}/settlement',
        'peerStatement'=>self::BUDGET.'/accounts/{id}/peer-statement',
    ];
    private const MERGE = ['catalog:create','catalog:delete'];
    private const ACCESS = [
        'budget:read'=>['root','budgets','budget'],
        'catalog:read'=>['accounts','account','icons','icon','assets','asset','instruments','categories','category','sources','source','tags','tag'],
        'balances:read'=>['balances','rates'],
        'transactions:read'=>['transactions','transaction','receipt','statement','authors','changes','summary','settlement','peerStatement'],
    ];

    private array $permissions;
    private array $allowed;
    private string $zone;
    private Reports $reports;
    private array $scales;

    public function __construct(private Connection $db, private string $origin, private array $identity)
    {
        $this->permissions = match ($identity['scope']) {
            'identity'=>['budget:read'],
            'catalog'=>['budget:read','catalog:read'],
            'balances'=>['budget:read','catalog:read','balances:read'],
            'ledger'=>['budget:read','catalog:read','balances:read','transactions:read'],
        };
        $this->allowed = array_merge(...array_map(static fn($p)=>self::ACCESS[$p],$this->permissions));
        if ($identity['writes'] || $identity['catalogWrites']) $this->allowed[] = 'request';
        foreach ($identity['writes'] as $right) $this->permissions[] = 'transactions:'.$right;
        foreach ($identity['catalogWrites'] as $right) $this->permissions[] = 'catalog:'.$right;
        if (!array_diff(self::MERGE,$this->permissions)) {
            foreach (ApiCatalog::ITEMS as $kind) $this->allowed[] = $kind.'Merge';
        }
        $zone = $identity['timezone'];
        $this->zone = !$zone || $zone==='device' ? ($identity['default_timezone']??'UTC') : $zone;
    }

    public static function writes(string $resource): array
    {
        if (isset(ApiCatalog::RESOURCES[$resource])) return ['POST'=>'catalog:create'];
        if (in_array($resource,ApiCatalog::RESOURCES,true)) return ['PATCH'=>'catalog:update','DELETE'=>'catalog:delete'];
        if (str_ends_with($resource,'Merge')) return ['POST'=>self::MERGE];
        return match ($resource) {
            'transactions','receipts'=>['POST'=>'transactions:create'],
            'transaction'=>['PATCH'=>'transactions:update'],
            'timePreview','timeChange'=>['POST'=>'transactions:update'],
            'void'=>['POST'=>'transactions:void'],
            default=>[],
        };
    }

    private function url(string $resource, ?string $id=null, array $query=[]): string
    {
        $path = strtr(self::PATHS[$resource],['{budget}'=>rawurlencode($this->identity['bookId']),
            '{id}'=>rawurlencode($id??'')]);
        return $this->origin.$path.($query ? '?'.http_build_query($query,'','&',PHP_QUERY_RFC3986) : '');
    }

    private function web(string $op): string
    {
        return OperationLinks::url($this->identity['bookId'],$this->identity['generation'],$op);
    }

    public function viewLink(string $page,array $q): array
    {
        return ['web'=>Selection::url($this->identity['bookId'],$this->identity['generation'],$page,
            $q+['timezone'=>$this->zone])];
    }

    private function discovery(string $resource): array
    {
        $i = $this->identity;
        $self = $this->url($resource);
        $budget = ['id'=>$i['bookId'],'name'=>$i['budget']];
        $link = $budget+['links'=>['self'=>$this->url('budget')]];
        $links = ['self'=>$self,'root'=>$this->url('root'),'openapi'=>$this->url('openapi')];
        if ($resource==='budgets') return ['items'=>[$link],'links'=>$links];
        $profile = [
            'member'=>['id'=>$i['member'],'name'=>$i['profile'],'service'=>$i['service']],
            'role'=>$i['admin']?'admin':'member',
            'key'=>['id'=>$i['id'],'name'=>$i['name'],'scope'=>$i['scope']],
            'permissions'=>$this->permissions,
        ];
        $links['budgets'] = $this->url('budgets');
        if ($resource==='root') {
            $links['budget'] = $link['links']['self'];
            return ['version'=>'v1']+$profile+['budgets'=>[$link],'links'=>$links];
        }
        foreach ($this->allowed as $name) {
            if (str_starts_with(self::PATHS[$name],self::BUDGET.'/') && !str_contains(self::PATHS[$name],'{id}')) {
                $links[$name] = $this->url($name);
            }
        }
        $data = $budget+$profile+['links'=>$links];
        if (in_array('create',$i['writes'],true)) {
            $data['actions']['createTransaction'] = ['method'=>'POST','href'=>$this->url('transactions')];
            $data['actions']['createReceipt'] = ['method'=>'POST','href'=>$this->url('receipts')];
        }
        if (in_array('create',$i['catalogWrites'],true)) {
            foreach (ApiCatalog::RESOURCES as $collection=>$item) {
                $data['actions']['create'.ucfirst($item)] = ['method'=>'POST','href'=>$links[$collection]];
            }
        }
        if (in_array('assets',$this->allowed,true)) {
            $data['catalogVersion'] = (string)$this->reports->catalogVersion();
            $data['timezone'] = $this->zone;
            $data['mainAsset'] = $this->db->fetchAssociative('SELECT id,name,code,scale FROM assets WHERE main') ?: null;
        }
        if (in_array('changes',$this->allowed,true)) {
            $data['revision'] = (string)$this->reports->version();
            $data['links']['updates'] = $this->url('changes',query:['after'=>$data['revision']]);
        }
        return $data;
    }

    public function read(string $resource, ?string $id, array $q): array
    {
        Problem::check(in_array($resource,$this->allowed,true),'Ключ не даёт доступа к этим данным.',403);
        if (str_ends_with($resource,'Merge')) return $this->mergePreview($resource,$id,$q);
        $params = match ($resource) {
            'icons'=>['ids','format'],
            'icon'=>['format'],
            'accounts','account'=>['icon'],
            'balances'=>['date','through','account','timezone','target'],
            'rates'=>['date','timezone'],
            'summary'=>['period','from','to','account','asset','tag','author','text','timezone'],
            'transactions'=>['period','from','to','account','asset','type','category','source','tag','author','text','timezone','cursor','limit','timeDetails',...TimeFilter::FIELDS],
            'transaction'=>['timeDetails'],
            'statement'=>['period','from','to','asset','text','timezone','cursor','limit'],
            'settlement'=>['date','through','timezone'],
            'peerStatement'=>['period','from','to','timezone','cursor','limit'],
            'changes'=>['after','limit'],
            default=>[],
        };
        foreach ($q as $key=>$value) {
            Problem::check(in_array($key,$params,true),'Неизвестный параметр запроса.');
            $max = match ($key) { 'ids'=>100*160+99, 'text'=>Reports::SEARCH_LIMIT, 'recordedZone','recordedOffset'=>4096, default=>160 };
            Problem::check(is_string($value) && $value!=='' && !str_contains($value,"\0")
                && mb_check_encoding($value,'UTF-8') && mb_strlen($value)<=$max,'Проверь параметр '.$key.'.');
            if ($key==='format' || $key==='icon') Problem::check(in_array($value,['url','data'],true),'Выбери формат url или data.');
            if (in_array($key,['account','asset','category','source','tag','author','target'],true)) {
                Problem::check(preg_match('/^[a-zA-Z0-9_-]+$/D',$value)===1,'Проверь идентификатор '.$key.'.');
            }
        }
        if (isset($q['timeDetails'])) Problem::check(in_array($q['timeDetails'],['true','false'],true),'Проверь timeDetails.');
        $this->zone = $q['timezone']??$this->zone;
        $this->reports = new Reports($this->db,$this->zone);
        if (in_array($resource,self::ACCESS['budget:read'],true)) return $this->discovery($resource);
        if (isset($q['limit'])) Problem::check(preg_match('/^([1-9][0-9]?|100)$/D',$q['limit'])===1,'limit должен быть от 1 до 100.');
        $result = match ($resource) {
            'accounts','account','categories','category','sources','source','tags','tag','assets','asset','icons','icon'=>$this->catalog($resource,$id,$q),
            'instruments'=>['items'=>$this->db->fetchAllAssociative('SELECT id,code,kind,name,scale,archived
                FROM instruments ORDER BY archived,code,id')],
            'authors'=>['items'=>$this->db->fetchAllAssociative('SELECT id,name,active,service,assigned_to AS "assignedTo"
                FROM book_people ORDER BY lower(name),id')],
            'balances'=>$this->balances($q),
            'rates'=>$this->rates($q),
            'summary'=>$this->summary($q),
            'transactions','statement','peerStatement'=>$this->page($resource,$id,$q),
            'settlement'=>$this->settlement($id,$q),
            'transaction'=>$this->transaction($this->reports->operation($id,false),($q['timeDetails']??'')==='true'),
            'receipt'=>$this->receiptStatus($id),
            'request'=>$this->writeResult($id),
            'changes'=>$this->changes($q),
        };
        if ($resource==='icon') return $result;
        if ($resource==='transaction' && ($receipt=$this->db->fetchOne('SELECT id FROM receipts WHERE op=?',[$id]))) {
            $result['receiptId']=$receipt;
            $result['links']['receipt']=$this->url('receipt',$receipt);
            $result['links']['receiptWeb']=$this->receiptWeb($receipt);
        }
        $result['links'] = ['self'=>$this->url($resource,$id,$q),'budget'=>$this->url('budget')]+($result['links']??[]);
        return $result;
    }

    private static function iconIds(string $value): array
    {
        $ids = explode(',',$value);
        Problem::check(count($ids)<=100,'Укажи до 100 иконок.');
        foreach ($ids as $id) Problem::check(preg_match('/^[A-Za-z0-9_-]{1,160}$/D',$id)===1,'Проверь идентификатор иконки.');
        return $ids;
    }

    private function icons(string $format, ?array $ids): array
    {
        if ($ids===[]) return [];
        $data = $format==='data';
        $field = $data ? 'png' : 'public_id';
        $where = $ids===null ? '' : ' WHERE id IN (SELECT jsonb_array_elements_text(?::jsonb))';
        $items = $this->db->fetchAllAssociative("SELECT id,created_at AS \"createdAt\",$field AS url FROM icons$where ORDER BY id",
            $ids===null ? [] : [json_encode($ids,JSON_THROW_ON_ERROR)]);
        foreach ($items as &$item) {
            if ($item['createdAt']!==null) $item['createdAt'] = Clock::utc($item['createdAt']);
            $item['url'] = $data ? 'data:image/png;base64,'.$item['url'] : $this->origin.'/icons/'.$item['url'].'.png';
            $item['links']['self'] = $this->url('icon',$item['id'],$data ? ['format'=>'data'] : []);
        }
        return $items;
    }

    private function catalogItem(array &$row, string $kind, string $version, bool $detail): void
    {
        $key = $row['id'];
        $href = $this->url($kind,$key);
        $row['version'] = $version;
        $row['links']['self'] ??= $href;
        if (in_array('catalog:update',$this->permissions,true)) {
            $row['actions']['update'] = ['method'=>'PATCH','href'=>$href];
        }
        if (in_array($kind.'Merge',$this->allowed,true) && empty($row['main']) && empty($row['isDefault'])) {
            $row['links']['mergePreview'] = $this->url($kind.'Merge',$key);
        }
        // Check dependencies only for the detail view. The editor rechecks under the book lock.
        if (!$detail || !in_array('catalog:delete',$this->permissions,true)) return;
        if ($kind==='icon') {
            $row += Icons::usage($this->db,$key);
        } else {
            $blocked = CatalogTree::removal($this->db,['kind'=>$row['kind']??$kind,'id'=>$key])['blocked'];
            if ($blocked) $row['deleteBlocked'] = $blocked;
        }
        if (!isset($row['deleteBlocked'])) {
            $row['actions']['delete'] = ['method'=>'DELETE','href'=>$href,
                'ifMatch'=>ApiCatalog::etag($this->identity['id'],$kind,$key,(int)$version)];
        }
    }

    private function catalog(string $resource, ?string $id, array $q): array
    {
        $kind = ApiCatalog::RESOURCES[$resource]??$resource;
        $args = $id===null ? [] : [$id];
        $rows = match ($kind) {
            'icon'=>$this->icons($q['format']??'url',isset($q['ids']) ? self::iconIds($q['ids']) : ($id===null ? null : [$id])),
            'account'=>$this->db->fetchAllAssociative("SELECT id,name,description,icon AS \"iconId\",kind,parent AS \"parentId\",hidden,debt,excluded,
                preferred AS \"preferredAssetId\",array_to_json(allowed) AS allowed,through,
                (SELECT scope FROM debt_links d WHERE d.account=objects.id AND d.state IN ('local','active')) AS linked
                FROM objects WHERE kind IN ('account','folder')".($id===null?'':' AND id=?').' ORDER BY position,id',$args),
            'asset'=>$this->db->fetchAllAssociative('SELECT id,name,code,scale,crypto,main,hidden,instrument
                FROM assets'.($id===null?'':' WHERE id=?').' ORDER BY main DESC,position,id',$args),
            default=>$this->db->fetchAllAssociative('SELECT id,name,parent AS "parentId",hidden'.($kind==='tag'?'':',is_default AS "isDefault"').'
                FROM objects WHERE kind=?'.($id===null?'':' AND id=?').' ORDER BY is_default DESC,position,id',[$kind,...$args]),
        };
        $version = (string)$this->reports->catalogVersion();
        if (isset($q['icon'])) {
            $ids = array_values(array_unique(array_filter(array_column($rows,'iconId'),'is_string')));
            $icons = array_column($this->icons($q['icon'],$ids),null,'id');
            foreach ($icons as &$image) $this->catalogItem($image,'icon',$version,false);
        }
        foreach ($rows as &$row) {
            $key = $row['id'];
            $this->catalogItem($row,$kind,$version,$id!==null);
            if ($kind!=='account') continue;
            if (isset($q['icon'])) {
                $row['icon'] = $row['iconId']===null ? null : ($icons[$row['iconId']]??null);
                unset($row['iconId']);
            }
            $scope=$row['linked'];
            $row['linked']=$scope!==null;
            $row['allowed'] = json_decode($row['allowed']);
            $row['reconciledThrough'] = $row['through'] ? Clock::utc($row['through']) : null;
            unset($row['through']);
            if ($row['kind']==='folder') continue;
            if (in_array('balances',$this->allowed,true)) $row['links']['balances'] = $this->url('balances',query:['account'=>$key]);
            if (in_array('transactions',$this->allowed,true)) {
                $row['links']['transactions'] = $this->url('transactions',query:['account'=>$key]);
                $row['links']['statement'] = $this->url('statement',$key);
                if ($row['linked']) {
                    $row['links']['settlement']=$this->url('settlement',$key);
                    if ($scope!=='balances') $row['links']['peerStatement']=$this->url('peerStatement',$key);
                }
            }
        }
        if ($id===null) return ['items'=>$rows,'catalogVersion'=>$version];
        Problem::check((bool)$rows,'Элемент справочника не найден.',404);
        return $rows[0];
    }

    private function previewKey(string $purpose): string
    {
        $key = @file_get_contents('/run/secrets/login');
        if (!is_string($key) || strlen($key)!==64) throw new \RuntimeException('Не удалось подтвердить предпросмотр.');
        return hash_hmac('sha256','api-'.$purpose.':'.$this->identity['id'],$key);
    }

    private function mergePreview(string $resource, string $id, array $q): array
    {
        Problem::check(array_keys($q)===['targetId'],'Укажи только targetId.');
        $command = ApiCatalog::merge($this->db,$resource,$id,$q['targetId']);
        $plan = (new BulkEdit($this->db,$this->zone,$this->previewKey('merge'),$this->identity['member']))->preview($command);
        $kind = $command['field']==='folder'?'account':$command['field'];
        $links = $plan['links'];
        // A catalog key need not have access to the journal. Do not expose the editor's rows or snapshots.
        $item = static fn($row)=>array_intersect_key($row,array_flip(['id','name','kind','code','scale']));
        return [
            'source'=>$item($plan['source']),'target'=>$item($plan['target']),
            'impact'=>['transactions'=>$plan['operations'],'lines'=>$plan['lines'],'openingBalances'=>$plan['openings'],
                'children'=>$links['children']??0,'feeCategory'=>!empty($links['fee']),'accounts'=>$links['accounts']??0,
                'manualRates'=>$links['prices']??0,'rateRules'=>$links['rules']??0],
            'previewToken'=>$plan['token'],
            'actions'=>['merge'=>['method'=>'POST','href'=>$this->url($resource,$id)]],
            'links'=>['self'=>$this->url($resource,$id,$q),'budget'=>$this->url('budget'),
                'source'=>$this->url($kind,$id),'target'=>$this->url($kind,$q['targetId'])],
        ];
    }

    private const CATALOG_TARGET = "CASE WHEN action='icon' THEN
            CASE WHEN result IS NULL THEN 'remove' WHEN prior IS NULL THEN 'add' ELSE 'settings' END
            ELSE action END AS action,
        CASE WHEN action='icon' THEN 'icon' WHEN action IN ('add','merge') THEN result->>'kind' END AS kind,
        CASE WHEN action='merge' THEN prior->>'id' END AS source_id,
        CASE WHEN action='merge' THEN result->>'id' END AS target_id";

    /** Resolve the editor's history keys without exposing internal commands or snapshots. */
    private function catalogTarget(array $row): array
    {
        if ($row['action']==='add' || $row['action']==='merge' || $row['kind']==='icon') {
            $kind = $row['kind'];
            $id = $row['source_id']??$row['op'];
        } elseif (in_array($row['action'],['settings','asset','move','remove'],true)) {
            [$kind,$id] = array_pad(explode('-',$row['op'],2),2,null);
        } else {
            return [];
        }
        if ($kind==='folder') $kind = 'account';
        $resource = array_search($kind,ApiCatalog::RESOURCES,true);
        if ($id===null || $id==='' || $resource===false) return [];
        $target = ['resource'=>$resource,'resourceId'=>$id];
        if ($row['action']==='merge') {
            $target['targetId'] = $row['target_id'];
            $target['links']['target'] = $this->url($kind,$row['target_id']);
        } elseif ($row['action']!=='remove') {
            $target['links']['resource'] = $this->url($kind,$id);
        }
        return $target;
    }

    private function receiptWeb(string $id): string
    {
        return Selection::url($this->identity['bookId'],$this->identity['generation'],'receipts',['receipt'=>$id]);
    }

    private function receiptStatus(string $id): array
    {
        Problem::check((bool)preg_match(Editor::REQUEST_ID,$id),'Чек не найден.',404);
        $actor = $this->identity;
        $row = (new Receipts($this->db,$this->zone,$actor['member'],$actor['profile']))->show($id)['receipt'];
        $result = ['receiptId'=>$id,'pending'=>$row['pending'],'completed'=>$row['completed'],
            'issue'=>$row['issue'],'itemCount'=>count($row['data']['items']),'links'=>['web'=>$this->receiptWeb($id)]];
        if ($row['op']!==null && $this->db->fetchOne('SELECT 1 FROM entries WHERE op=?',[$row['op']])) {
            $result['transactionId']=$row['op'];
            $result['links']['transaction']=$this->url('transaction',$row['op']);
        }
        return $result;
    }

    /** A write result describes the committed change, even after a later edit or deletion. */
    private function writeResult(string $request): array
    {
        $request = strtolower($request);
        $row = preg_match(Editor::REQUEST_ID,$request) ? $this->db->fetchAssociative(
            "SELECT op,version,receipt_id,result->>'operations' AS operations,".self::CATALOG_TARGET."
                FROM history WHERE request=? AND api_key_id=? AND fingerprint<>''",
            [$request,$this->identity['id']]) : false;
        Problem::check((bool)$row,'Запрос не найден.',404);
        $links = ['self'=>$this->url('request',$request),'budget'=>$this->url('budget')];
        $receipt = ['requestId'=>$request,'version'=>(string)$row['version']];
        if ($row['receipt_id']!==null) {
            $receipt['receiptId']=$row['receipt_id'];
            if (in_array('receipt',$this->allowed,true)) $links['receipt']=$this->url('receipt',$row['receipt_id']);
            $web=$this->receiptWeb($row['receipt_id']);
            if ($row['action']==='receipt') return $receipt+['action'=>'receipt','links'=>$links+['web'=>$web]];
            $links['receiptWeb']=$web;
        }
        if ($row['action']==='bulk' && str_starts_with($row['op'],'time-')) {
            return $receipt+['action'=>'timeChange','operations'=>(int)$row['operations'],'links'=>$links];
        }
        if ($target = $this->catalogTarget($row)) {
            $target['links'] = $links + ($target['links']??[]);
            $action = match ($row['action']) {'add'=>'create','remove'=>'delete','merge'=>'merge',default=>'edit'};
            return $receipt + compact('action') + $target;
        }
        if ($row['action']!=='void') $links['web']=$this->web($row['op']);
        if ($row['action']!=='void' && in_array('transaction',$this->allowed,true)) {
            $links['transaction'] = $this->url('transaction',$row['op']);
        }
        return $receipt + ['action'=>$row['action'],'transactionId'=>$row['op'],'links'=>$links];
    }

    private function writeAccess(string $resource, string $method, string $token): string|array
    {
        $right = self::writes($resource)[$method]??null;
        Problem::check($right!==null && !array_diff((array)$right,$this->permissions),'Ключ не даёт права на это действие.',403);
        if ($resource!=='timePreview' && !preg_match(Editor::REQUEST_ID,$token)) {
            throw new Problem('Передай уникальный UUID в заголовке Idempotency-Key.',400,['code'=>'invalid_idempotency_key']);
        }
        return $right;
    }

    public function write(string $resource, ?string $id, Request $request): array
    {
        $token = strtolower($request->headers->get('Idempotency-Key',''));
        $right = $this->writeAccess($resource,$request->getRealMethod(),$token);
        Problem::check(!$request->query->count(),'Запрос записи не принимает параметры URL.');
        $data = ['request'=>$token];
        $uploads = [];
        $icon = $resource==='icons' || $resource==='icon';
        if ($right==='catalog:delete') {
            Problem::check($request->getContent()==='' && !$request->request->count() && !$request->files->count(),
                'Для DELETE передай If-Match без тела запроса.');
            $data['ifMatch'] = $request->headers->get('If-Match');
            if (!$data['ifMatch']) {
                // A linked icon has no delete action or ETag. Tell the caller what to detach.
                if ($icon) Icons::checkUnused($this->db,$id);
                throw new Problem('Передай ETag элемента в If-Match.',428,['code'=>'precondition_required']);
            }
            $body = new \stdClass();
        } elseif (($icon || $resource==='receipts') && preg_match('~^multipart/form-data\s*(?:;|$)~i',$request->headers->get('Content-Type',''))) {
            $fields = $request->request->all();
            $files = $request->files->all();
            if ($icon) {
                $body = Icons::upload($files,$fields);
            } else {
                $uploads = $files['pages']??null;
                Problem::check(count($files)===1 && is_array($uploads) && array_is_list($uploads) && $uploads,
                    'Передай файлы чека в pages[].');
                $body = (object)$fields;
            }
        } else {
            Problem::check($request->getContentTypeFormat()==='json',$icon
                ? 'Передай JSON с Content-Type: application/json или файл в multipart/form-data.'
                : 'Передай JSON с Content-Type: application/json.',415);
            try {
                $body = json_decode($request->getContent(),false,16,JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                throw new Problem('Некорректный JSON.',400,['code'=>'invalid_json']);
            }
            Problem::check($body instanceof \stdClass,'Передай объект JSON.');
        }
        return $this->apply($resource,$id,$right,$data,$body,'API',$uploads);
    }

    public function mcpWrite(string $resource, ?string $id, string $request, array $fields, string $method='POST'): array
    {
        $request = strtolower($request);
        $right = $this->writeAccess($resource,$method,$request);
        if (isset($fields['lines'])) $fields['lines'] = array_map(static fn($row)=>(object)$row,$fields['lines']);
        if (isset($fields['receipt']) && is_array($fields['receipt'])) $fields['receipt'] = (object)$fields['receipt'];
        return $this->apply($resource,$id,$right,compact('request'),(object)$fields,'MCP');
    }

    private function apply(string $resource, ?string $id, string|array $right, array $data, \stdClass $body, string $channel,
                           array $uploads=[]): array
    {
        $merge = $right===self::MERGE;
        $catalog = $merge || str_starts_with($right,'catalog:');
        if (!$catalog) $data['op'] = $id??'';
        if ($id!==null && !$merge && !isset($data['ifMatch'])) {
            $version = $body->expectedVersion??null;
            Problem::check(is_string($version) && ctype_digit($version) && (string)(int)$version===$version,
                'Передай текущую версию в expectedVersion.');
            // MCP sends the version it read. Derive the same precondition without looking up a possibly replayed deletion.
            if ($right==='catalog:delete') $data['ifMatch'] = ApiCatalog::etag($this->identity['id'],$resource,$id,(int)$version);
            else $data['version'] = (int)$version;
            unset($body->expectedVersion);
        }
        if (property_exists($body,'reason')) {
            Problem::check($resource!=='timePreview' && is_string($body->reason),'Причину передавай строкой при записи.');
            $data['reason'] = $body->reason;
            unset($body->reason);
        }
        $actor = $this->identity;
        $standalone = $resource==='receipts';
        $receipt = $receiptId = null;
        if ($standalone || (in_array($resource,['transactions','transaction'],true) && property_exists($body,'receipt'))) {
            $receipt = new ApiReceipt($standalone ? $body : $body->receipt,$standalone,$uploads);
            $data['receipt'] = $receipt->fingerprintData();
            $receiptId = $this->db->fetchOne('SELECT gen_random_uuid()');
            unset($body->receipt);
        }
        $time=$resource==='timeChange' || $resource==='timePreview';
        $key=$time?$this->previewKey('time'):($merge?$this->previewKey('merge'):'');
        if ($time) {
            Problem::check(in_array('transactions:read',$this->permissions,true),'Нужен доступ к журналу.',403);
            if (property_exists($body,'timezone')) {
                Problem::check(is_string($body->timezone),'Укажи пояс просмотра.');
                $data['timezone']=$this->zone=Clock::zone($body->timezone)->getName();
                unset($body->timezone);
            }
            $data['plan']=TimeEdit::external($body);
            if ($resource==='timePreview') {
                return (new TimeEdit($this->db,$this->zone,$key,$actor['member'],$actor['id']))->preview($data['plan']);
            }
        }
        $editor = new Editor($this->db,$this->zone,$actor['member'],$actor['profile'].' · '.$channel,$key,
            createTags:in_array('create',$actor['catalogWrites'],true),linkAccess:$actor['scope']==='ledger');
        if ($standalone) {
            $saved = $editor->run('receipt',$data,$actor['id'],receiptId:$receiptId);
        } elseif ($time) {
            $saved=$editor->run('timeChange',$data,$actor['id']);
        } elseif ($catalog) {
            $fields = (array)$body;
            ksort($fields);
            $saved = $editor->run('catalog',$data+compact('resource','id','fields'),$actor['id']);
        } elseif ($right==='transactions:void') {
            Problem::check(!(array)$body,'Проверь поля запроса.');
            $saved = $editor->run('void',$data,$actor['id']);
        } else {
            $linkFields=['related','removeRelated','externalLinks','removeExternalLinks'];
            Problem::check(!array_diff(array_keys((array)$body),['lines','timezone',...$linkFields]),'Проверь поля запроса.');
            $keepLines=$receiptId!==null;
            foreach ($linkFields as $field) {
                if (!property_exists($body,$field)) continue;
                Problem::check($resource==='transaction' || !str_starts_with($field,'remove'),'Связь можно снять при редактировании.');
                $data[$field]=$body->$field;
                if (!empty($data[$field])) $keepLines=true;
            }
            $keepLines=$resource==='transaction' && $keepLines && !property_exists($body,'lines');
            $lines = $keepLines ? [] : ($body->lines??null);
            $data['lines']=[];
            Problem::check(is_array($lines) && ($keepLines || count($lines)>=1) && count($lines)<=150,'Передай от 1 до 150 позиций.');
            foreach ($lines as $line) {
                Problem::check($line instanceof \stdClass,'Позиция должна быть объектом.');
                $item = (array)$line;
                ksort($item); // Object field order does not change the identity of a request.
                $data['lines'][] = $item;
            }
            if (property_exists($body,'timezone')) {
                Problem::check(is_string($body->timezone) && array_column($data['lines'],'occurredAt'),
                    'Передай timezone вместе с occurredAt.');
                $data['timezone'] = Clock::zone($body->timezone)->getName();
            }
            $saved = $editor->run('save',$data,$actor['id'],new ApiTransaction($this->db,$this->zone,$data['timezone']??null),$receiptId);
        }
        if ($receipt && !$saved['replayed']) {
            $inbox = new Receipts($this->db,$this->zone,$actor['member'],$actor['profile'].' · '.$channel);
            $receipt->enqueue($this->db,$inbox,$receiptId,$standalone ? null : $saved);
        }
        return $this->writeResult($data['request'])+['replayed'=>$saved['replayed']];
    }

    private function today(): string
    {
        return (new \DateTimeImmutable('now',Clock::zone($this->zone)))->format('Y-m-d');
    }

    public function amount(string $asset, string $minor): string
    {
        $this->scales ??= $this->db->fetchAllKeyValue('SELECT id,scale FROM assets');
        $scale = $this->scales[$asset];
        return bcdiv($minor,'1'.str_repeat('0',$scale),$scale);
    }

    private function money(string $asset, string $minor): array
    {
        return ['assetId'=>$asset,'minor'=>$minor,'amount'=>$this->amount($asset,$minor)];
    }

    private function balances(array $q): array
    {
        Problem::check(!isset($q['through']) || (!isset($q['date']) && !isset($q['target'])),
            'Для оценки выбери дату. Точный момент указывается отдельно.');
        $account = $q['account']??null;
        if ($account!==null) Problem::check((bool)$this->db->fetchOne("SELECT 1 FROM objects WHERE kind='account' AND id=?",[$account]),
            'Счёт не найден.',404);
        $date = isset($q['through']) ? null : ($q['date']??$this->today());
        $rows = $date===null ? $this->reports->atCutoff($q['through']) : Reports::balances($this->db,$date,$this->zone);
        $items = [];
        foreach ($rows as $row) {
            if ($account!==null && $account!==$row['account']) continue;
            $items[] = ['accountId'=>$row['account']]+$this->money($row['asset'],$row['minor']);
        }
        $data = ['timezone'=>$this->zone,'date'=>$date,'through'=>$q['through']??null,'items'=>$items];
        if ($date!==null) $data['links']=$this->viewLink('balances',['asof'=>$q['date']??'today','balanceAccount'=>$account,
            'balanceTarget'=>$q['target']??'-','archive'=>1,'excluded'=>1,'debts'=>1]);
        if (isset($q['target'])) {
            $target = $q['target'];
            $total = $this->reports->balanceValue(['day'=>$date,'target'=>$target,'accounts'=>$account===null?null:[$account]]);
            $data['valuation'] = ['assetId'=>$target,'minor'=>$total['minor'],'missingAssetIds'=>array_map('strval',$total['missing']),
                'amount'=>$total['minor']===null ? null : $this->amount($target,$total['minor'])];
        }
        return $data;
    }

    private function rates(array $q): array
    {
        $date = $q['date']??$this->today();
        $items = [];
        foreach (Rates::at($this->db,$date,$this->zone) as $asset=>$rate) {
            $items[] = ['assetId'=>(string)$asset,'numerator'=>$rate['n'],'denominator'=>$rate['d'],
                'date'=>$rate['asof'],'source'=>$rate['source']];
        }
        return ['date'=>$date,'timezone'=>$this->zone,'targetCode'=>'EUR','items'=>$items];
    }

    private function summary(array $q): array
    {
        $q=Selection::resolve($this->db,$this->zone,$q);
        $q['to'] ??= $this->today();
        $q['from'] ??= substr($q['to'],0,7).'-01';
        $items = [];
        foreach ($this->reports->summary($q) as $row) {
            $asset = $row['asset'];
            $items[] = ['assetId'=>$asset,'income'=>$this->amount($asset,$row['income']),
                'expense'=>$this->amount($asset,$row['expense']),'net'=>$this->amount($asset,$row['net'])];
        }
        return ['timezone'=>$this->zone,'from'=>$q['from'],'to'=>$q['to'],'items'=>$items,
            'links'=>$this->viewLink('report',$q+['include'=>1,'mode'=>'historical'])];
    }

    private function line(array $row): array
    {
        return [
            'id'=>$row['id'],'type'=>$row['kind'],'occurredAt'=>$row['kind']==='opening' ? null : Clock::utc($row['moment']),
            'accountId'=>$row['account'],
            'categoryId'=>$row['kind']==='expense'?$row['ref']:null,
            'sourceId'=>$row['kind']==='income'?$row['ref']:null,
            'authorId'=>$row['author'],'tagIds'=>$row['tags'],'note'=>$row['note'],
        ]+$this->money($row['asset'],$row['minor']);
    }

    private function transaction(array $op,bool $details=false): array
    {
        $type = $op['lines'][0]['kind'];
        foreach ($op['lines'] as $row) {
            if (in_array($row['kind'],['transfer','exchange'],true)) $type = $row['kind'];
        }
        $lines = [];
        foreach ($op['lines'] as $row) {
            $role = !in_array($type,['transfer','exchange'],true) ? 'item' :
                ($row['kind']==='expense'?'fee':($row['minor']<0?'from':'to'));
            $line = $this->line($row)+['role'=>$role];
            if ($details && $type!=='opening') $line+=TimeFilter::details($row);
            if (isset($row['matched'])) $line['matched'] = $row['matched'];
            $lines[] = $line;
        }
        $data = ['id'=>$op['op'],'type'=>$type,'version'=>(string)$op['version'],'lines'=>$lines,
            'links'=>['self'=>$this->url('transaction',$op['op'])]];
        if ($type!=='opening') {
            $data['links']['web']=$this->web($op['op']);
            $data['externalLinks']=$op['externalLinks']??[];
            $data['related']=array_map(static fn($r)=>array_intersect_key($r,array_flip(['budgetId','transactionId','incoming','links'])),
                $op['related']??[]);
            if (in_array('update',$this->identity['writes'],true)) {
                $data['actions']['update'] = ['method'=>'PATCH','href'=>$data['links']['self']];
            }
            if (in_array('void',$this->identity['writes'],true)) {
                $data['actions']['void'] = ['method'=>'POST','href'=>$this->url('void',$op['op'])];
            }
        }
        return $data;
    }

    private function settlement(string $id,array $q): array
    {
        Problem::check(!isset($q['date'],$q['through']),'Выбери дату или точный момент.');
        $through=$q['through']??Clock::utc('now');
        if (isset($q['date'])) {
            [, $after]=Clock::range($q['date'],$q['date'],$this->zone);
            $through=Clock::utc($after.' -1 second');
        }
        Clock::cutoff($through);
        $view=new DebtView($this->db,$this->origin,$this->zone);
        $result=$view->show(['account'=>$id]+(isset($q['through']) || isset($q['date'])?compact('through'):[]),false);
        $status=$result['status'];
        Problem::check(in_array($status['state'],['local','active'],true),'У счёта нет взаиморасчётов.',404);
        $balances=[];
        foreach ($result['balances']??[] as $row) {
            $balances[]=['own'=>$row['own'],'peer'=>$row['peer'],'manual'=>$row['manual'],
                'ownMinor'=>$row['ownMinor'],'peerMinor'=>$row['peerMinor'],'differenceMinor'=>$row['difference'],
                'scale'=>$row['scale'],'since'=>$row['since']];
        }
        $links=['statement'=>$this->url('statement',$id)]+$this->viewLink('settlements',
            ['account'=>$id,'through'=>$result['through']??($status['scope']==='balances'?null:$through)]);
        if ($status['scope']!=='balances') $links['peerStatement']=$this->url('peerStatement',$id);
        return ['accountId'=>$id,'timezone'=>$this->zone,'through'=>$result['through']??($status['scope']==='balances'?null:$through),
            'equal'=>$result['equal'],
            'since'=>$result['since']??null,'checked'=>$status['checked'],'stale'=>$status['stale'],
            'local'=>$status['state']==='local','notes'=>$status['notes'],'balances'=>$balances,'marks'=>$result['marks']??[],
            'scope'=>$status['scope'],'links'=>$links];
    }

    private function page(string $resource, ?string $id, array $q): array
    {
        $peer = $resource==='peerStatement';
        $statement = $resource==='statement' || $peer;
        $limit = (int)($q['limit']??50);
        $q['timezone'] = $this->zone;
        Problem::check(!$peer || ($q['period']??'')!=='after','Для встречной выписки выбери календарный период.');
        $q=Selection::resolve($this->db,$this->zone,$q,$id);
        $exact=isset($q['timeBasis']) || isset($q['fromAt']) || isset($q['beforeAt']);
        if ($exact) {
            Problem::check(!isset($q['from']) && !isset($q['to']),'Выбери либо даты, либо точный интервал.');
            $period=array_intersect_key($q,array_flip(['timeBasis','fromAt','beforeAt']));
        } else {
            $q['to'] ??= $statement ? $this->today() : '2100-12-31';
            $q['from'] ??= $statement ? substr($q['to'],0,7).'-01' : '1900-01-01';
            $period=['from'=>$q['from'],'to'=>$q['to']];
        }
        $cursor = $q['cursor']??null;
        unset($q['cursor']);
        ksort($q);
        $revision = (string)$this->reports->version();
        // A cursor is a position, never authority. Bind it to the resource and its complete filter.
        $filter = substr(hash('sha256',$this->url($resource,$id,$q)),0,20);
        $position = null;
        if ($cursor!==null) {
            $parts = explode('.',$cursor,3);
            Problem::check(count($parts)===3 && $parts[1]===$filter
                && ($peer?preg_match('/^[a-f0-9]{64}$/D',$parts[0]):ctype_digit($parts[0]))
                && preg_match($statement?'/^[0-9]{1,8}$/D':'/^-?[0-9]{1,11}\.[1-9][0-9]{0,18}$/D',$parts[2]),
                'Недействительный курсор. Повтори первый запрос.');
            Problem::check($peer || $parts[0]===$revision,'Данные изменились. Начни выборку заново.',409);
            $position = explode('.',$parts[2]);
            Problem::check($statement || (string)(int)$position[1]===$position[1],'Недействительный курсор.');
        }
        $data = ['revision'=>$revision,'timezone'=>$this->zone]+$period;
        $next = null;
        if ($peer) {
            $offset=(int)($position[0]??0);
            $report=(new DebtView($this->db,$this->origin,$this->zone))->peerPage(['account'=>$id]+$q,$offset,$limit);
            $data['revision']=$revision=$report['snapshot'];
            Problem::check($cursor===null || $parts[0]===$revision,'Встречная выписка изменилась. Начни выборку заново.',409);
            $data['accountId']=$id;
            $data['checked']=$report['checked'];
            $data['notes']=$report['notes'];
            $data['assets']=array_map(static function($unit) {
                $unit['initialMinor']=$unit['initial'];
                unset($unit['initial']);
                return $unit;
            },$report['assets']);
            $data['items']=array_map(static fn($r)=>['assetKey'=>$r['asset'],'occurredAt'=>$r['moment'],'wall'=>$r['wall'],
                'minor'=>$r['minor'],'runningMinor'=>$r['running']]+(isset($r['note'])?['note'=>$r['note']]:[]),$report['items']);
            if ($offset+$limit<$report['total']) $next=$offset+$limit;
        } elseif ($statement) {
            $offset = (int)($position[0]??0);
            $report = $this->reports->statement(['account'=>$id,'offset'=>$offset]+$q,$limit);
            $data['accountId'] = $id;
            $data['totals'] = array_map(static fn($t)=>['assetId'=>$t['asset'],'initialMinor'=>$t['initial'],
                'incomingMinor'=>$t['incoming'],'outgoingMinor'=>$t['outgoing'],'closingMinor'=>$t['closing']],$report['totals']);
            $data['items'] = array_map(fn($r)=>$this->line($r)+['transactionId'=>$r['op'],'runningMinor'=>$r['running'],
                'links'=>['transaction'=>$this->url('transaction',$r['op']),'web'=>$this->web($r['op'])]],$report['rows']);
            if ($offset+$limit<$report['total']) $next = $offset+$limit;
        } else {
            Problem::check(!isset($q['category'],$q['source']),'Выбери категорию или источник.');
            if (isset($q['type'])) Problem::check(in_array($q['type'],['expense','income','exchange','transfer','opening'],true),
                'Неизвестный тип операции.');
            $opening=($q['type']??'')==='opening';
            Problem::check(!$opening || !array_intersect(array_keys($q),TimeFilter::FIELDS),'У начальных остатков нет времени операции.');
            $selection=$q+['ref'=>$q['category']??$q['source']??''];
            $details=($q['timeDetails']??'')==='true';
            $rows = $this->reports->transactions($selection,$limit+1,$position);
            if ($details && !$opening && $cursor===null) $data['timeCounts']=$this->reports->timeCounts($selection);
            if (count($rows)>$limit) {
                array_pop($rows);
                $next = $rows[$limit-1]['position'];
            }
            $data['items'] = array_map(fn($row)=>$this->transaction($row,$details),$rows);
        }
        if (($q['type']??'')!=='opening') {
            $data['links']=$this->viewLink($peer?'settlements':($statement?'statement':'journal'),
                ($statement?['account'=>$id]:[])+($peer?[]:['target'=>'-'])+$q);
        }
        if (isset($q['period'])) unset($q['from'],$q['to'],$q['after']);
        $data['links']['next'] = $next===null ? null :
            $this->url($resource,$id,$q+['cursor'=>$revision.'.'.$filter.'.'.$next]);
        return $data;
    }

    private function changes(array $q): array
    {
        $limit = (int)($q['limit']??50);
        $after = $q['after']??'0';
        Problem::check(ctype_digit($after) && (string)(int)$after===$after,'Укажи ревизию из предыдущего ответа.');
        $revision = (string)$this->reports->version();
        Problem::check((int)$after<=(int)$revision,'Ревизия неизвестна. Заново загрузи бюджет.',409);
        $rows = $this->db->fetchAllAssociative("SELECT version,op,changed,".self::CATALOG_TARGET." FROM history
            WHERE version>? ORDER BY version LIMIT ".($limit+1),[$after]);
        $more = count($rows)>$limit;
        if ($more) array_pop($rows);
        $items = [];
        foreach ($rows as $row) {
            $after = (string)$row['version'];
            $event = ['revision'=>$after,'changedAt'=>Clock::utc($row['changed']),'action'=>$row['action']];
            if (in_array($row['action'],['create','edit','void'],true)) {
                $event['transactionId'] = $row['op'];
                if ($row['action']!=='void') $event['links']=['transaction'=>$this->url('transaction',$row['op']),'web'=>$this->web($row['op'])];
            }
            $items[] = $event + $this->catalogTarget($row);
        }
        $url = $this->url('changes',query:['after'=>$after,'limit'=>$limit]);
        return ['revision'=>$revision,'items'=>$items,'nextAfter'=>$after,'links'=>['next'=>$more?$url:null,'poll'=>$url]];
    }
}

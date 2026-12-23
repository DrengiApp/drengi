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
        'assets'=>self::BUDGET.'/assets', 'categories'=>self::BUDGET.'/categories',
        'sources'=>self::BUDGET.'/sources', 'tags'=>self::BUDGET.'/tags', 'authors'=>self::BUDGET.'/authors',
        'balances'=>self::BUDGET.'/balances', 'rates'=>self::BUDGET.'/rates',
        'summary'=>self::BUDGET.'/summary',
        'transactions'=>self::BUDGET.'/transactions', 'transaction'=>self::BUDGET.'/transactions/{id}',
        'void'=>self::BUDGET.'/transactions/{id}/void', 'request'=>self::BUDGET.'/requests/{id}',
        'statement'=>self::BUDGET.'/accounts/{id}/statement', 'changes'=>self::BUDGET.'/changes',
    ];
    public const WRITES = ['transactions'=>['POST'=>'create'],'transaction'=>['PATCH'=>'update'],'void'=>['POST'=>'void']];
    private const ACCESS = [
        'budget:read'=>['root','budgets','budget'],
        'catalog:read'=>['accounts','account','assets','categories','sources','tags'],
        'balances:read'=>['balances','rates'],
        'transactions:read'=>['transactions','transaction','statement','authors','changes','summary'],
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
        if ($identity['writes']) $this->allowed[] = 'request';
        foreach ($identity['writes'] as $right) $this->permissions[] = 'transactions:'.$right;
        $zone = $identity['timezone'];
        $this->zone = !$zone || $zone==='device' ? 'UTC' : $zone;
    }

    private function url(string $resource, ?string $id=null, array $query=[]): string
    {
        $path = strtr(self::PATHS[$resource],['{budget}'=>rawurlencode($this->identity['book']),'{id}'=>rawurlencode($id??'')]);
        return $this->origin.$path.($query ? '?'.http_build_query($query,'','&',PHP_QUERY_RFC3986) : '');
    }

    private function discovery(string $resource): array
    {
        $i = $this->identity;
        $self = $this->url($resource);
        $budget = ['id'=>$i['book'],'name'=>$i['budget'],'links'=>['self'=>$this->url('budget')]];
        $links = ['self'=>$self,'root'=>$this->url('root'),'openapi'=>$this->url('openapi')];
        if ($resource==='budgets') return ['items'=>[$budget],'links'=>$links];
        $profile = [
            'member'=>['id'=>$i['member'],'name'=>$i['profile'],'service'=>$i['service']],
            'role'=>$i['admin']?'admin':'member',
            'key'=>['id'=>$i['id'],'name'=>$i['name'],'scope'=>$i['scope']],
            'permissions'=>$this->permissions,
        ];
        $links['budgets'] = $this->url('budgets');
        if ($resource==='root') {
            $links['budget'] = $budget['links']['self'];
            return ['version'=>'v1']+$profile+['budgets'=>[$budget],'links'=>$links];
        }
        foreach ($this->allowed as $name) {
            if (str_starts_with(self::PATHS[$name],self::BUDGET.'/') && !str_contains(self::PATHS[$name],'{id}')) {
                $links[$name] = $this->url($name);
            }
        }
        $data = ['id'=>$i['book'],'name'=>$i['budget']]+$profile+['links'=>$links];
        if (in_array('create',$i['writes'],true)) {
            $data['actions']['createTransaction'] = ['method'=>'POST','href'=>$this->url('transactions')];
        }
        if (in_array('assets',$this->allowed,true)) {
            $data['timezone'] = $this->zone;
            $data['mainAsset'] = $this->db->fetchAssociative('SELECT id,name,code,scale FROM assets WHERE main') ?: null;
        }
        if (in_array('changes',$this->allowed,true)) {
            $data['revision'] = (string)(new Reports($this->db,$this->zone))->version();
            $data['links']['updates'] = $this->url('changes',query:['after'=>$data['revision']]);
        }
        return $data;
    }

    public function read(string $resource, ?string $id, array $q): array
    {
        Problem::check(in_array($resource,$this->allowed,true),'Ключ не даёт доступа к этим данным.',403);
        $params = match ($resource) {
            'balances'=>['date','through','account','timezone','target'],
            'rates'=>['date','timezone'],
            'summary'=>['from','to','account','asset','tag','author','timezone'],
            'transactions'=>['from','to','account','asset','type','category','source','tag','author','text','timezone','cursor','limit'],
            'statement'=>['from','to','asset','timezone','cursor','limit'],
            'changes'=>['after','limit'],
            default=>[],
        };
        foreach ($q as $key=>$value) {
            Problem::check(in_array($key,$params,true),'Неизвестный параметр запроса.');
            Problem::check(is_string($value) && $value!=='' && !str_contains($value,"\0")
                && mb_check_encoding($value,'UTF-8') && mb_strlen($value)<=160,'Проверь параметр '.$key.'.');
            if (in_array($key,['account','asset','category','source','tag','author','target'],true)) {
                Problem::check(preg_match('/^[a-zA-Z0-9_-]+$/D',$value)===1,'Проверь идентификатор '.$key.'.');
            }
        }
        if (in_array($resource,self::ACCESS['budget:read'],true)) return $this->discovery($resource);
        $this->zone = $q['timezone']??$this->zone;
        $this->reports = new Reports($this->db,$this->zone);
        if (isset($q['limit'])) Problem::check(preg_match('/^([1-9][0-9]?|100)$/D',$q['limit'])===1,'limit должен быть от 1 до 100.');
        $result = match ($resource) {
            'accounts','account'=>$this->accounts($id),
            'assets'=>['items'=>$this->db->fetchAllAssociative('SELECT id,name,code,scale,crypto,main,hidden,instrument
                FROM assets ORDER BY main DESC,position,id')],
            'categories','sources','tags'=>$this->catalog($resource),
            'authors'=>['items'=>$this->db->fetchAllAssociative('SELECT id,name,active,service,assigned_to AS "assignedTo"
                FROM book_people ORDER BY lower(name),id')],
            'balances'=>$this->balances($q),
            'rates'=>$this->rates($q),
            'summary'=>$this->summary($q),
            'transactions','statement'=>$this->page($resource,$id,$q),
            'transaction'=>$this->transaction($this->reports->operation($id,false)),
            'request'=>$this->receipt($id),
            'changes'=>$this->changes($q),
        };
        $result['links'] = ['self'=>$this->url($resource,$id,$q),'budget'=>$this->url('budget')]+($result['links']??[]);
        return $result;
    }

    private function accounts(?string $id): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT id,name,kind,parent AS "parentId",hidden,debt,excluded,
            preferred AS "preferredAssetId",array_to_json(allowed) AS allowed,through
            FROM objects WHERE '.($id===null?"kind IN ('account','folder')":"kind='account' AND id=?").' ORDER BY position,id',
            $id===null?[]:[$id]);
        foreach ($rows as &$row) {
            $row['allowed'] = json_decode($row['allowed']);
            $row['reconciledThrough'] = $row['through'] ? Clock::utc($row['through']) : null;
            unset($row['through']);
            if ($row['kind']==='folder') continue;
            $key = $row['id'];
            $row['links'] = ['self'=>$this->url('account',$key)];
            if (in_array('balances',$this->allowed,true)) $row['links']['balances'] = $this->url('balances',query:['account'=>$key]);
            if (in_array('transactions',$this->allowed,true)) {
                $row['links']['transactions'] = $this->url('transactions',query:['account'=>$key]);
                $row['links']['statement'] = $this->url('statement',$key);
            }
        }
        if ($id===null) return ['items'=>$rows];
        Problem::check((bool)$rows,'Счёт не найден.',404);
        return $rows[0];
    }

    /** A receipt describes the committed change, even after a later edit or cancellation. */
    private function receipt(string $request): array
    {
        $request = strtolower($request);
        $row = preg_match(Editor::REQUEST_ID,$request) ? $this->db->fetchAssociative(
            'SELECT op,action,version FROM history WHERE request=? AND api_key_id=?',[$request,$this->identity['id']]) : false;
        Problem::check((bool)$row,'Запрос не найден.',404);
        $links = ['self'=>$this->url('request',$request),'budget'=>$this->url('budget')];
        if ($row['action']!=='void' && in_array('transaction',$this->allowed,true)) {
            $links['transaction'] = $this->url('transaction',$row['op']);
        }
        return ['requestId'=>$request,'action'=>$row['action'],'transactionId'=>$row['op'],
            'version'=>(string)$row['version'],'links'=>$links];
    }

    public function write(string $right, ?string $id, Request $request): array
    {
        Problem::check(in_array($right,$this->identity['writes'],true),'Ключ не даёт права на это действие.',403);
        Problem::check(!$request->query->count(),'Запрос записи не принимает параметры URL.');
        Problem::check($request->getContentTypeFormat()==='json','Передай JSON с Content-Type: application/json.',415);
        $token = strtolower($request->headers->get('Idempotency-Key',''));
        if (!preg_match(Editor::REQUEST_ID,$token)) {
            throw new Problem('Передай уникальный UUID в заголовке Idempotency-Key.',400,['code'=>'invalid_idempotency_key']);
        }
        try {
            $body = json_decode($request->getContent(),false,16,JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new Problem('Некорректный JSON.',400,['code'=>'invalid_json']);
        }
        $fields = match ($right) {
            'create'=>['lines','reason'], 'update'=>['lines','expectedVersion','reason'], 'void'=>['expectedVersion','reason'],
        };
        Problem::check($body instanceof \stdClass && !array_diff(array_keys((array)$body),$fields),'Проверь поля запроса.');
        $data = ['request'=>$token,'op'=>$id??''];
        if ($id!==null) {
            $version = $body->expectedVersion??null;
            Problem::check(is_string($version) && ctype_digit($version) && (string)(int)$version===$version,
                'Передай версию операции в expectedVersion.');
            $data['version'] = (int)$version;
        }
        if (property_exists($body,'reason')) {
            Problem::check(is_string($body->reason),'Причина должна быть строкой.');
            $data['reason'] = $body->reason;
        }
        if ($right!=='void') {
            $lines = $body->lines??null;
            Problem::check(is_array($lines) && count($lines)>=1 && count($lines)<=150,'Передай от 1 до 150 позиций.');
            foreach ($lines as $line) {
                Problem::check($line instanceof \stdClass,'Позиция должна быть объектом.');
                $item = (array)$line;
                ksort($item); // Object field order does not change the identity of a request.
                $data['lines'][] = $item;
            }
        }
        $actor = $this->identity;
        $editor = new Editor($this->db,$this->zone,$actor['member'],$actor['profile'].' · API');
        $saved = $editor->run($right==='void'?'void':'save',$data,$actor['id'],new ApiTransaction($this->db,$this->zone));
        return $this->receipt($token)+['replayed'=>$saved['replayed']];
    }

    private function catalog(string $resource): array
    {
        $kind = match ($resource) {'categories'=>'category','sources'=>'source','tags'=>'tag'};
        return ['items'=>$this->db->fetchAllAssociative('SELECT id,name,parent AS "parentId",hidden
            FROM objects WHERE kind=? ORDER BY position,id',[$kind])];
    }

    private function today(): string
    {
        return (new \DateTimeImmutable('now',Clock::zone($this->zone)))->format('Y-m-d');
    }

    private function amount(string $asset, string $minor): string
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
        $q['to'] ??= $this->today();
        $q['from'] ??= substr($q['to'],0,7).'-01';
        $items = [];
        foreach ($this->reports->summary($q) as $row) {
            $asset = $row['asset'];
            $items[] = ['assetId'=>$asset,'income'=>$this->amount($asset,$row['income']),
                'expense'=>$this->amount($asset,$row['expense']),'net'=>$this->amount($asset,$row['net'])];
        }
        return ['timezone'=>$this->zone,'from'=>$q['from'],'to'=>$q['to'],'items'=>$items];
    }

    private function line(array $row): array
    {
        return [
            'id'=>$row['id'],'type'=>$row['kind'],'occurredAt'=>Clock::utc($row['moment']),'accountId'=>$row['account'],
            'categoryId'=>$row['kind']==='expense'?$row['ref']:null,
            'sourceId'=>$row['kind']==='income'?$row['ref']:null,
            'authorId'=>$row['author'],'tagIds'=>$row['tags'],'note'=>$row['note'],
        ]+$this->money($row['asset'],$row['minor']);
    }

    private function transaction(array $op): array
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
            if (isset($row['matched'])) $line['matched'] = $row['matched'];
            $lines[] = $line;
        }
        $data = ['id'=>$op['op'],'type'=>$type,'version'=>(string)$op['version'],'lines'=>$lines,
            'links'=>['self'=>$this->url('transaction',$op['op'])]];
        if ($type!=='opening') {
            if (in_array('update',$this->identity['writes'],true)) {
                $data['actions']['update'] = ['method'=>'PATCH','href'=>$data['links']['self']];
            }
            if (in_array('void',$this->identity['writes'],true)) {
                $data['actions']['void'] = ['method'=>'POST','href'=>$this->url('void',$op['op'])];
            }
        }
        return $data;
    }

    private function page(string $resource, ?string $id, array $q): array
    {
        $statement = $resource==='statement';
        $limit = (int)($q['limit']??50);
        $q['timezone'] = $this->zone;
        $q['to'] ??= $statement ? $this->today() : '2100-12-31';
        $q['from'] ??= $statement ? substr($q['to'],0,7).'-01' : '1900-01-01';
        $cursor = $q['cursor']??null;
        unset($q['cursor']);
        ksort($q);
        $revision = (string)$this->reports->version();
        // A cursor is a position, never authority. Bind it to the resource and its complete filter.
        $filter = substr(hash('sha256',$this->url($resource,$id,$q)),0,20);
        $position = null;
        if ($cursor!==null) {
            $parts = explode('.',$cursor,3);
            Problem::check(count($parts)===3 && $parts[1]===$filter && ctype_digit($parts[0])
                && preg_match($statement?'/^[0-9]{1,8}$/D':'/^-?[0-9]{1,11}\.[1-9][0-9]{0,18}$/D',$parts[2]),
                'Недействительный курсор. Повтори первый запрос.');
            Problem::check($parts[0]===$revision,'Данные изменились. Начни выборку заново.',409);
            $position = explode('.',$parts[2]);
            Problem::check($statement || (string)(int)$position[1]===$position[1],'Недействительный курсор.');
        }
        $data = ['revision'=>$revision,'timezone'=>$this->zone,'from'=>$q['from'],'to'=>$q['to']];
        $next = null;
        if ($statement) {
            $offset = (int)($position[0]??0);
            $report = $this->reports->statement(['account'=>$id,'offset'=>$offset]+$q,$limit);
            $data['accountId'] = $id;
            $data['totals'] = array_map(static fn($t)=>['assetId'=>$t['asset'],'initialMinor'=>$t['initial'],
                'incomingMinor'=>$t['incoming'],'outgoingMinor'=>$t['outgoing'],'closingMinor'=>$t['closing']],$report['totals']);
            $data['items'] = array_map(fn($r)=>$this->line($r)+['transactionId'=>$r['op'],'runningMinor'=>$r['running'],
                'links'=>['transaction'=>$this->url('transaction',$r['op'])]],$report['rows']);
            if ($offset+$limit<$report['total']) $next = $offset+$limit;
        } else {
            Problem::check(!isset($q['category'],$q['source']),'Выбери категорию или источник.');
            if (isset($q['type'])) Problem::check(in_array($q['type'],['expense','income','exchange','transfer','opening'],true),
                'Неизвестный тип операции.');
            $rows = $this->reports->transactions($q+['ref'=>$q['category']??$q['source']??''],$limit+1,$position);
            if (count($rows)>$limit) {
                array_pop($rows);
                $next = $rows[$limit-1]['position'];
            }
            $data['items'] = array_map($this->transaction(...),$rows);
        }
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
        $rows = $this->db->fetchAllAssociative('SELECT version,op,action,changed FROM history
            WHERE version>? ORDER BY version LIMIT '.($limit+1),[$after]);
        $more = count($rows)>$limit;
        if ($more) array_pop($rows);
        $items = [];
        foreach ($rows as $row) {
            $after = (string)$row['version'];
            $event = ['revision'=>$after,'changedAt'=>Clock::utc($row['changed']),'action'=>$row['action']];
            if (in_array($row['action'],['create','edit','void'],true)) {
                $event['transactionId'] = $row['op'];
                if ($row['action']!=='void') $event['links']['transaction'] = $this->url('transaction',$row['op']);
            }
            $items[] = $event;
        }
        $url = $this->url('changes',query:['after'=>$after,'limit'=>$limit]);
        return ['revision'=>$revision,'items'=>$items,'nextAfter'=>$after,'links'=>['next'=>$more?$url:null,'poll'=>$url]];
    }
}

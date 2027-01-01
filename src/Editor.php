<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final class Editor
{
    public const REQUEST_ID = '/^[a-f0-9]{8}-(?:[a-f0-9]{4}-){3}[a-f0-9]{12}$/D';

    private Reports $read;

    public function __construct(private Connection $db, private string $zone, private string $member='me',
                                private string $actor='Вы · Дреньги', private string $session='',
                                private ?string $purchaseAuthor=null, private bool $createTags=false, private bool $linkAccess=true)
    {
        $this->read = new Reports($db, $zone);
    }

    /** Called inside Database::inBook's write transaction. No partial transfer or receipt. */
    public function run(string $action, array $data, ?string $apiKeyId=null, ?ApiTransaction $prepareLines=null,
                        ?string $receiptId=null): array
    {
        $token = $data['request'] ?? '';
        Problem::check(is_string($token) && preg_match(self::REQUEST_ID,$token)===1,
            'Нет ключа запроса.');
        // An overflowing JSON number can decode to infinity, which cannot identify a valid request.
        $payload = json_encode($data);
        Problem::check($payload!==false,'Проверь формат данных операции.');
        $fingerprint = hash('sha256',$action.$payload);
        $cached = $this->db->fetchAssociative('SELECT op,version,fingerprint,api_key_id FROM history WHERE request=?', [$token]);
        if ($cached) {
            if ($cached['api_key_id']!==$apiKeyId || !hash_equals($cached['fingerprint'],$fingerprint)) {
                throw new Problem('Идентификатор запроса уже использован.',409,['code'=>'idempotency_conflict']);
            }
            return ['op'=>$cached['op'],'version'=>$cached['version'],'replayed'=>true];
        }
        ResourcePolicy::installed()?->writable($this->db);
        $op = $data['op'] ?? '';
        $reason = self::text($data['reason']??'', 500);
        if ($action==='receipt' && $apiKeyId!==null && $receiptId!==null) {
            return $this->record('receipt-'.$receiptId,'receipt',null,null,$reason,$token,$fingerprint,$apiKeyId,$receiptId);
        }
        if ($action==='saveOpenings' && $apiKeyId===null) {
            return $this->saveOpenings($data,$token,$fingerprint);
        }
        // A retry must use the original request, before resolving current catalog fields.
        if ($action==='catalog' && $apiKeyId!==null) {
            [$action,$data] = ApiCatalog::command($this->db,$this->read,$data,$apiKeyId);
        }
        $objectSettings = $action==='settings' && isset($data['object']);
        if (($action==='add' || $action==='icon') && isset($data['revision'])) {
            Problem::check($this->read->version()===$data['revision'], 'Данные изменились. Открой настройки заново.',409);
        }
        if ($action==='move' || $action==='remove' || $objectSettings) {
            $revision = $data['revision'] ?? null;
            Problem::check(is_int($revision) && $revision >= $this->read->catalogVersion() && $revision <= $this->read->version(),
                'Справочник изменился. Обнови его и повтори действие.',409);
        }
        if ($action==='timeChange') {
            [$action,$before,$result,$reason]=(new TimeEdit($this->db,$this->zone,$this->session,$this->member,$apiKeyId))
                ->apply($data['plan']??null,$this->actor,$reason);
            $op='time-'.bin2hex(random_bytes(12));
        } elseif ($action === 'bulk') {
            [$action,$before,$result,$description] = (new BulkEdit($this->db,$this->zone,$this->session,$this->member,$apiKeyId))->apply($data,$this->actor);
            $reason = $description.($apiKeyId!==null && $reason!==''?' · '.$reason:'');
            $op = 'bulk-'.bin2hex(random_bytes(12));
        } elseif ($action === 'add') {
            [$op,$result] = $this->add($data);
            $before = null;
        } elseif ($action === 'asset') {
            [$op,$before,$result] = $this->asset($data);
        } elseif ($action === 'remove') {
            ['name'=>$name,'blocked'=>$blocked] = CatalogTree::removal($this->db,$data);
            if ($blocked) throw new Problem($blocked,$apiKeyId===null?422:409,['code'=>'catalog_in_use']);
            $kind = $data['kind'];
            $id = $data['id'];
            CatalogTree::deleteItem($this->db,$kind,$id);
            $op = $kind.'-'.$id;
            $before = compact('kind','name');
            $result = null;
        } elseif ($objectSettings) {
            [$op,$before,$result] = CatalogTree::edit($this->db,$data);
        } elseif ($action === 'settings' && array_key_exists('exceptionTags',$data)) {
            $op = 'book-exception-tags';
            $current = json_decode($this->db->fetchOne('SELECT array_to_json(exception_tags) FROM books'));
            Problem::check(($data['previousExceptionTags']??null)===$current, 'Теги исключительных операций уже изменены. Обнови страницу.',409);
            $before = CatalogTree::exceptionTags($this->db,$current);
            $result = CatalogTree::exceptionTags($this->db,$data['exceptionTags']);
            Problem::check($before!==$result, 'Теги исключительных операций не изменились.');
            if (array_key_exists('feeCategory',$data)) {
                [$old,$new]=$this->feeCategory($data);
                $this->record('book-fee-category','settings',$old,$new,'',null,'');
            }
            $this->db->executeStatement("UPDATE books SET exception_tags=ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb)))
                WHERE book=current_setting('drengi.book')",[json_encode($result['ids'],JSON_THROW_ON_ERROR)]);
        } elseif ($action === 'settings' && array_key_exists('feeCategory',$data)) {
            $op = 'book-fee-category';
            [$before,$result] = $this->feeCategory($data);
        } elseif ($action === 'settings') {
            [$op,$before,$result] = $this->settings($data,$reason);
        } elseif ($action === 'move') {
            $id = $data['id']??null;
            $anchor = $data['anchor']??null;
            $after = $data['after']??false;
            Problem::check(is_string($id) && ($anchor===null || is_string($anchor)) && is_bool($after)
                && array_key_exists('parent',$data) && !isset($data['excluded']));
            if (($data['kind']??null)==='asset') {
                Problem::check($data['parent']===null, 'Валюты нельзя вкладывать друг в друга.');
                [$op,$before,$result] = CatalogTree::moveAsset($this->db,$id,$anchor,$after);
            } else {
                Problem::check(!isset($data['kind']) && ($data['parent']===null || is_string($data['parent'])));
                [$op,$before,$result] = CatalogTree::move($this->db,$id,$data['parent'],$anchor,$after);
            }
        } elseif ($action === 'icon') {
            [$op,$before,$result] = Icons::edit($this->db,$data,$apiKeyId!==null);
        } else {
            Problem::check(in_array($action, ['save','void'], true));
            $before = $this->original($data,$apiKeyId);
            if ($op==='') $op = 'n'.bin2hex(random_bytes(12));
            $oldUrls=$before ? ExternalLinks::read($this->db,[$op])[$op]??[] : [];
            if ($action === 'void') {
                Problem::check($before && preg_match('/\S/u',$reason), 'Напиши причину удаления.');
                $after = [];
                $urls = [];
            } else {
                $links=new OperationLinks($this->db,$this->zone);
                [$add,$remove,$urls]=$links->extract($data,$before,$op,$this->linkAccess,$oldUrls);
                $keepLines=$before && $data['lines']===[] && ($add || $remove || $data['externalLinks'] || $data['removeExternalLinks'] || $receiptId!==null);
                $after = $keepLines ? $before : $this->validate($data,$before,fn($name)=>$this->addTag($name,$apiKeyId),$prepareLines);
                $action = $before ? 'edit' : 'create';
            }
            (new PostingRules($this->db,$this->zone))->check($before, $after, ($data['once']??false) === true);
            if (array_key_exists('previousFee',$data)) {
                Problem::check(isset($after[2]) && in_array($after[0]['kind'],['transfer','exchange'],true)
                    && ($data['previousFee']===null || is_string($data['previousFee'])), 'Проверь комиссию.');
                // A stale form can record its own fee, but must not override a newer book preference.
                $this->db->executeStatement("UPDATE books SET fee_category=? WHERE book=current_setting('drengi.book')
                    AND public.book_admin() AND fee_category IS NOT DISTINCT FROM CAST(? AS text)",[$after[2]['ref'],$data['previousFee']]);
            }
            if ($action!=='edit') ResourcePolicy::installed()?->operations($this->db,$action==='create' ? 1 : -1);
            $result = $after===$before ? $before : $this->replace($op,$before,$after);
            if ($after) $links->save($op,$add,$remove);
            ExternalLinks::save($this->db,$op,$oldUrls,$urls);
            if ($oldUrls) $before[0]['externalLinks']=$oldUrls;
            if ($urls) $result[0]['externalLinks']=$urls;
            if ($action==='create') Installation::recordActivity($this->db);
        }
        return $this->record($op,$action,$before,$result,$reason,$token,$fingerprint,$apiKeyId,$receiptId);
    }

    private function original(array $data, ?string $apiKeyId=null): array
    {
        $op = $data['op']??'';
        if ($op==='') return [];
        $before = $this->read->lines($op);
        if ($apiKeyId!==null && !$before) throw new Problem('Операция не найдена.',404);
        if (!$before || $this->read->version($op)!==($data['version']??null)) {
            $message = 'Операцию уже изменили. Открой её заново.';
            throw new Problem($apiKeyId ? $message : $message.' Черновик сохранён в форме.',409,['code'=>'version_conflict']);
        }
        Problem::check($before[0]['kind'] !== 'opening', 'Начальные остатки меняются в настройках счёта.');
        return $before;
    }

    /** A draft never gets an override. run() rechecks the final submission under the book lock. */
    public function preview(array $data): void
    {
        $before = $this->original($data);
        $op=$data['op']??'';
        (new OperationLinks($this->db,$this->zone))->extract($data,$before,$op,$this->linkAccess,
            $before ? ExternalLinks::read($this->db,[$op])[$op]??[] : []);
        (new PostingRules($this->db,$this->zone))->check($before,$this->validate($data,$before,static fn($name)=>'@'.$name));
    }

    public function addTag(string $name, ?string $apiKeyId=null): string
    {
        Problem::check($apiKeyId===null || $this->createTags,'Для создания тега нужно право catalog:create.',403);
        [$id,$item]=$this->add(['kind'=>'tag','name'=>$name]);
        $this->record($id,'add',null,$item,'',null,'',$apiKeyId);
        return $id;
    }

    private function replace(string $op, array $before, array $after): ?array
    {
        if ($before) $this->db->executeStatement('DELETE FROM entries WHERE op=?', [$op]);
        foreach ($after as $row) {
            $this->db->executeStatement(<<<'SQL'
                INSERT INTO entries(book,op,original,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author,mentions)
                VALUES(current_setting('drengi.book'),:op,:original,:wall,:moment,:zone,:kind,:account,:ref,
                    :asset,:minor,:note,ARRAY(SELECT jsonb_array_elements_text(CAST(:tags AS jsonb))),:author,:mentions)
                SQL, ['op'=>$op]+$row+['mentions'=>null]);
        }
        return $after ? $this->read->lines($op) : null;
    }

    private function record(string $op, string $action, ?array $before, ?array $result, string $reason,
                            ?string $token, string $fingerprint, ?string $apiKeyId=null, ?string $receiptId=null): array
    {
        if (in_array($action,['create','edit','void'],true)) {
            $names=TagNotes::names($this->db);
            $snapshot=static fn($row)=>TagNotes::snapshot($row,$names);
            if ($before) $before=array_map($snapshot,$before);
            if ($result) $result=array_map($snapshot,$result);
        }
        $version = $this->db->fetchOne(<<<'SQL'
            INSERT INTO history(book,op,action,actor,actor_id,reason,prior,result,request,fingerprint,api_key_id,receipt_id)
            VALUES(current_setting('drengi.book'),?,?,?,?,?,?,?,coalesce(?::uuid,gen_random_uuid()),?,?,?) RETURNING version
            SQL, [$op,$action,$this->actor,$this->member,$reason, $before ? json_encode($before,JSON_THROW_ON_ERROR) : null,
            $result ? json_encode($result,JSON_THROW_ON_ERROR) : null,$token,$fingerprint,$apiKeyId,$receiptId]);
        return ['op'=>$op,'version'=>$version,'replayed'=>false];
    }

    private function saveOpenings(array $data, string $token, string $fingerprint): array
    {
        $account = $data['account']??'';
        $rows = $data['rows']??null;
        Problem::check(is_string($account) && is_array($rows) && array_is_list($rows) && $rows,'Укажи начальные остатки.');
        $current = $this->read->openings($account);
        Problem::check($this->read->version()===($data['revision']??null),'Данные изменились. Открой начальные остатки заново.',409);
        $existing = array_column($current['rows'],null,'id');
        $used = array_column($existing,'asset','id');
        $added = [];
        $rules = new PostingRules($this->db,$this->zone);
        // The archive format requires timestamps. Record creation only, never an effective date.
        $created = new \DateTimeImmutable('now',new \DateTimeZone('UTC'));
        $changes = [];
        foreach ($rows as $row) {
            Problem::check(is_array($row));
            Problem::check(!array_key_exists('day',$row),'У начального остатка нет даты. Обнови страницу.');
            $old = null;
            if (array_key_exists('id',$row)) {
                Problem::check(is_string($row['id']) && isset($existing[$row['id']]),'Проверь начальный остаток и счёт.',409);
                $old = $existing[$row['id']];
                unset($existing[$row['id']]);
            }
            $before = $old ? [$old] : [];
            $after = [];
            if ($row['remove']??false) {
                Problem::check($old && $row['remove']===true,'Выбери остаток для удаления.');
                unset($used[$old['id']]);
            } else {
                $asset = $row['asset']??null;
                $minor = $row['minor']??null;
                Problem::check(is_string($asset) && isset($rules->assets[$asset])
                    && $rules->assets[$asset]['scale']===($row['scale']??null),'Проверь валюту и её точность.');
                if (!$old || $asset!==$old['asset']) {
                    if ($old) unset($used[$old['id']]);
                    $added[] = $asset;
                }
                Problem::check($minor==='0' || self::validMinor($minor),'Проверь сумму остатка.');
                if ($old && $minor===$old['minor'] && $asset===$old['asset']) continue;
                $after[] = compact('account','asset','minor') + ($old ?? [
                    'kind'=>'opening','ref'=>null,'original'=>null,'author'=>$this->member,'note'=>'','tags'=>'[]',
                    'wall'=>$created->format(Clock::FORMAT),'moment'=>$created->format('c'),'zone'=>'UTC',
                ]);
            }
            $rules->check($before,$after,($data['once']??false)===true);
            $changes[] = [$old['op']??'n'.bin2hex(random_bytes(12)),$before,$after];
        }
        // Keep separate openings from imports and merges. Do not introduce new duplicates.
        Problem::check(count($added)===count(array_unique($added)) && !array_intersect($added,$used),
            'Начальный остаток в этой валюте уже есть.');
        Problem::check((bool)$changes,'Начальные остатки не изменились.');
        // The last history row identifies the whole transaction on retry.
        foreach ($changes as $i=>[$op,$before,$after]) {
            if ($before && $after) {
                $this->db->executeStatement('UPDATE entries SET asset=?,minor=? WHERE id=?',
                    [$after[0]['asset'],$after[0]['minor'],$before[0]['id']]);
                $result = $this->read->lines($op);
            } else {
                $result = $this->replace($op,$before,$after);
            }
            $action = !$before ? 'create' : ($after ? 'edit' : 'void');
            $last = $i===array_key_last($changes);
            $receipt = $this->record($op,$action,$before,$result,'',$last?$token:null,$last?$fingerprint:'');
        }
        return $receipt;
    }

    private static function validMinor(mixed $minor): bool
    {
        return is_string($minor) && preg_match('/^-?[1-9]\d{0,18}$/D',$minor)===1
            && bccomp(ltrim($minor,'-'),(string)PHP_INT_MAX,0)<=0;
    }

    private static function text(mixed $text, int $max): string
    {
        Problem::check(is_string($text) && mb_strlen($text)<=$max && !str_contains($text, "\0"), 'Проверь длину текста.');
        return trim($text);
    }

    /** Keep each surviving posting's identity. A newly created opposite side inherits its author and clock. */
    private function conversion(array $before, array $items): ?int
    {
        $from = $before[0]['kind'];
        $to = $items[0]['kind']??'';
        if ($from===$to) return null;
        Problem::check(!$this->db->fetchOne('SELECT 1 FROM receipts WHERE op=? AND NOT completed',[$before[0]['op']]),
            'Сначала заверши разбор чека. До этого операция должна оставаться расходом.',409);
        $wasPair = in_array($from,['transfer','exchange'],true);
        $pair = in_array($to,['transfer','exchange'],true);
        if ($wasPair && $pair) {
            Problem::check(($items[0]['id']??null)===$before[0]['id'] && ($items[1]['id']??null)===$before[1]['id'],
                'При смене перевода на обмен или обратно сохрани обе стороны.');
        } elseif ($wasPair) {
            $side = (int)($to==='income');
            Problem::check(($items[0]['id']??null)===$before[$side]['id']
                && !in_array($before[1-$side]['id'],array_column($items,'id'),true),
                'Для расхода сохрани списание, для дохода — зачисление. Убери вторую сторону.');
        } elseif ($pair) {
            Problem::check(count($before)===1,'В перевод или обмен можно превратить только одиночный расход или доход.');
            $side = (int)($from==='income');
            Problem::check(($items[$side]['id']??null)===$before[0]['id'],
                'Сохрани расход на стороне списания, а доход — на стороне зачисления.');
            return 1-$side;
        } else {
            Problem::check((bool)array_intersect(array_column($before,'id'),array_column($items,'id')),
                'Для смены вида сохрани исходную позицию.');
        }
        return null;
    }

    private function validate(array $data, array $before, callable $createTag, ?ApiTransaction $prepareLines=null): array
    {
        $items = $data['lines'] ?? [];
        $before = PostingRules::ordered($before);
        // Map partial updates only after replay and version checks, while the book is locked.
        if ($prepareLines) $items = $prepareLines($items,$before);
        $limit = $this->purchaseAuthor!==null ? 1000 : max(150,count($before));
        // Splitting an imported expense also preserves an unknown (NULL) author.
        $author = $this->purchaseAuthor!==null && $before ? $before[0]['author'] : ($this->purchaseAuthor??$this->member);
        Problem::check(is_array($items) && array_is_list($items) && count($items)>=1 && count($items)<=$limit, 'Нужны позиции операции.');
        $opposite = $before ? $this->conversion($before,$items) : null;
        $existing = array_column($before,null,'id');
        $refs = $this->db->fetchAllKeyValue('SELECT id,kind FROM objects');
        $notes = new TagNotes(TagNotes::names($this->db));
        $defaults = [];
        $assets = $this->db->fetchFirstColumn('SELECT id FROM assets');
        $out = [];
        foreach ($items as $index=>$item) {
            $old = null;
            if (!empty($item['id'])) {
                $old = $existing[$item['id']] ?? null;
                Problem::check((bool)$old, 'Строка операции изменилась.',409);
                unset($existing[$item['id']]);
            } elseif ($index===$opposite) {
                $old = $before[0];
                $old['original'] = null;
            }
            $kind = $item['kind'] ?? '';
            $account = $item['account'] ?? '';
            $ref = array_key_exists('ref',$item) ? $item['ref'] : (($old['kind']??null)===$kind ? $old['ref'] : null);
            if (($ref===null || $ref==='') && ($kind==='expense' || $kind==='income')) {
                $type = $kind==='expense' ? 'category' : 'source';
                if ($kind==='expense' && in_array($items[0]['kind']??null,['transfer','exchange'],true)) {
                    $ref = $this->db->fetchOne('SELECT fee_category FROM books');
                }
                if ($ref===null || $ref==='') $ref = $defaults[$type] ??= DefaultArticles::id($this->db,$type);
            }
            Problem::check($ref===null || is_string($ref),'Проверь статью.');
            $asset = $item['asset'] ?? '';
            $minor = $item['minor'] ?? '';
            $tags = $item['tags'] ?? [];
            Problem::check(($refs[$account]??null)==='account' && in_array($asset,$assets,true), 'Проверь счёт и валюту.');
            Problem::check(self::validMinor($minor),'Проверь сумму. Нулевые и слишком большие значения не принимаются.');
            Problem::check(is_array($tags) && array_is_list($tags) && count($tags)<=50);
            foreach ($tags as $id) {
                Problem::check(is_string($id) && ($refs[$id]??null)==='tag','Неизвестный тег.');
            }
            Problem::check(match ($kind) {
                'expense' => ($refs[$ref]??null)==='category' && $minor<0,
                'income' => ($refs[$ref]??null)==='source' && $minor>0,
                'transfer','exchange' => $ref===null,
                default => false,
            }, 'Проверь тип, знак суммы и категорию.');
            if ($prepareLines) {
                // ApiTransaction only supplies validated clocks and unchanged database values.
                ['wall'=>$wall,'moment'=>$moment,'zone'=>$zone]=$item;
            } else {
                [$wall,$moment,$zone] = Clock::at($item['when']??'', $this->zone, $old ?? $before[0] ?? null, $item['fold']??null);
            }
            $note = $item['note']??'';
            if (!$old || $note!==$old['note']) $note = self::text($note,1500);
            if (isset($item['previousNote'])) {
                Problem::check($old && $old['note']===$item['previousNote'],'Тег переименовали. Открой операцию заново.',409);
            }
            $joined = $index===0 && in_array($old['kind']??null,['transfer','exchange'],true)
                && in_array($kind,['expense','income'],true);
            if (($joined || isset($old['mentions'])) && !($item['manualTags']??false)) {
                // Older clients and partial API edits submit the union, including derived tags.
                $removed=array_diff($old['tags'],$tags);
                if ($removed && isset($old['mentions']) && $old['note']===$note) $note=TagNotes::detach($old,$removed,$notes->names,false)['note'];
                // A mention on either side stays a mention unless also assigned manually on one side.
                $derived = $joined
                    ? array_diff([...$before[0]['tags'],...$before[1]['tags']],TagNotes::manual($before[0]),TagNotes::manual($before[1]))
                    : array_diff($old['tags'],TagNotes::manual($old));
                $tags=array_values(array_diff($tags,$derived));
            }
            $mentions=null;
            if (str_contains($note,'[') && (!$old || $note!==$old['note'] || isset($old['mentions']))) {
                ['note'=>$note,'tags'=>$tags,'mentions'=>$mentions]=$notes->link($note,$tags,$createTag);
                Problem::check(count($tags)<=50 && (mb_strlen($note)<=1500 || $note===($old['note']??null)),
                    'До 50 тегов и 1 500 знаков в комментарии.');
            }
            $out[] = compact('wall','moment','zone','kind','account','ref','asset','minor','note') + [
                'mentions'=>$mentions ? json_encode($mentions,JSON_THROW_ON_ERROR) : null,
                'tags'=>json_encode(array_values(array_unique($tags)), JSON_THROW_ON_ERROR),
                'author'=>$old ? $old['author'] : $author,'original'=>$old['original']??null,
            ];
        }
        $kind = $out[0]['kind'];
        PostingRules::operation($out);
        if (!in_array($kind,['transfer','exchange'],true)) {
            Problem::check(count(array_unique(array_map(fn($item)=>substr($item['when'],0,10),$items)))===1
                || ($before && count(array_unique(array_map(fn($r)=>substr($r['wall'],0,10),$out)))===1),
                'В одной группе должны быть записи за один день.');
        }
        return $out;
    }

    private function accountAssets(mixed $allowed, mixed $preferred): void
    {
        $assets = $this->db->fetchAllKeyValue('SELECT id,crypto FROM assets');
        Problem::check(is_array($allowed) && array_is_list($allowed) && array_all($allowed,
            static fn($v) => is_string($v) && (isset($assets[$v]) || in_array($v,['fiat','crypto'],true))),
            'Неизвестное ограничение валют.');
        if ($preferred !== null) {
            Problem::check(is_string($preferred) && isset($assets[$preferred]) && (!$allowed || in_array($preferred,$allowed,true)
                || in_array($assets[$preferred]?'crypto':'fiat',$allowed,true)), 'Валюта по умолчанию должна быть разрешена.');
        }
    }

    private function feeCategory(array $data): array
    {
        $current = $this->db->fetchOne('SELECT fee_category FROM books');
        Problem::check(($data['previous']??null)===$current, 'Категория комиссии уже изменена. Обнови страницу.',409);
        $next = $data['feeCategory'];
        $categories = $this->db->fetchAllKeyValue("SELECT id,name FROM objects WHERE kind='category'");
        Problem::check($next===null || (is_string($next) && isset($categories[$next])), 'Выбери категорию расхода.');
        Problem::check($next!==$current, 'Категория комиссии не изменилась.');
        $before = ['id'=>$current,'name'=>$current===null?'Не выбрана':$categories[$current]];
        $result = ['id'=>$next,'name'=>$next===null?'Не выбрана':$categories[$next]];
        $this->db->executeStatement("UPDATE books SET fee_category=? WHERE book=current_setting('drengi.book')",[$next]);
        return [$before,$result];
    }

    private function settings(array $data, string $reason): array
    {
        $id = $data['account'] ?? '';
        $before = $this->db->fetchAssociative("SELECT id,name,description,parent,debt,excluded,hidden,icon,preferred,array_to_json(allowed) allowed,through
            FROM objects WHERE id=? AND kind='account'", [$id]);
        Problem::check((bool)$before, 'Счёт не найден.');
        Problem::check($this->read->version() === ($data['revision']??null), 'Данные изменились. Заново открой сверку.',409);
        $before['allowed'] = json_decode($before['allowed']);
        if ($before['through']) $before['through']=Clock::utc($before['through']);
        if (isset($data['previous'])) {
            foreach (['name','allowed','preferred','through','parent','excluded','hidden','icon','description'] as $k) {
                if (!array_key_exists($k,$data) && !array_key_exists($k,$data['previous'])) continue;
                Problem::check(array_key_exists($k,$data['previous']) && $before[$k] === $data['previous'][$k],
                    'Настройки изменились. Обнови справочник и заново открой сверку.',409);
            }
        }
        // An omitted setting stays unchanged. An explicit null clears it.
        ['parent'=>$parent,'excluded'=>$excluded,'hidden'=>$hidden,'icon'=>$icon,'preferred'=>$preferred,'through'=>$through,'allowed'=>$allowed]=$data+$before;
        Problem::check(is_bool($excluded) && is_bool($hidden));
        Icons::check($this->db,$icon);
        $this->accountAssets($allowed,$preferred);
        if ($through !== null && $through !== $before['through']) {
            Problem::check(Clock::cutoff($through)->getTimestamp() <= time(), 'Нельзя закрыть будущие операции.');
        }
        Problem::check(!$before['through'] || $through >= $before['through'] || $reason !== '', 'Укажи причину открытия периода.');
        $name = CatalogTree::name(($data+$before)['name'],$before['name']);
        $description = CatalogTree::description(($data+$before)['description']);
        if ($parent!==$before['parent'] || $excluded!==$before['excluded']) {
            CatalogTree::move($this->db,$id,$parent,name:$name,excluded:$excluded);
        }
        $this->db->executeStatement('UPDATE objects SET name=?,description=?,hidden=?,icon=?,preferred=?,through=?,
             allowed=ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb))) WHERE id=?',
            [$name,$description,(int)$hidden,$icon,$preferred,$through,json_encode($allowed, JSON_THROW_ON_ERROR),$id]);
        return ['account-'.$id,$before,compact('name','description','parent','excluded','hidden','icon','preferred','allowed','through') + $before];
    }

    private function asset(array $data): array
    {
        $id = $data['asset']??'';
        $db = $this->db;
        $before = $db->fetchAssociative('SELECT name,code,scale,crypto,hidden,main,auto_rate FROM assets WHERE id=?', [$id]);
        Problem::check((bool)$before,'Валюта не найдена.');
        Problem::check($this->read->version()===($data['revision']??null),'Данные изменились. Открой валюту заново.',409);
        if (isset($data['previous'])) {
            foreach ($before as $key=>$value) {
                Problem::check(($data['previous'][$key]??null)===$value,'Валюта изменилась. Открой её заново.',409);
            }
        }
        $instrument=$db->fetchOne('SELECT instrument FROM assets WHERE id=?',[$id]);
        $euro=$instrument==='iso:EUR';
        $name = self::text($data['name']??'',64);
        $code = strtoupper(self::text($data['code']??'',18));
        $scale = $data['scale']??null;
        Problem::check($name!=='' && preg_match('/^[A-Z0-9._-]{1,18}$/D',$code) && is_int($scale) && $scale>=0 && $scale<=18,
            'Проверь название, код и число знаков.');
        Problem::check(!$instrument || ($code===$before['code'] && ($data['crypto']??null)===$before['crypto']),
            'Код и тип валюты из каталога закреплены.');
        if ($code!==$before['code'] || $scale!==$before['scale']) {
            Problem::check(!$this->read->assetUsed($id),
                'Для валюты с историей код и точность фиксированы.');
        }
        Problem::check(!$db->fetchOne('SELECT 1 FROM assets WHERE id<>? AND lower(name)=lower(?) AND code=?',[$id,$name,$code]),
            'Такая валюта уже есть.');
        $after = compact('name','code','scale');
        foreach (['crypto','hidden','main','auto_rate'] as $field) {
            Problem::check(is_bool($data[$field]??null));
            $after[$field]=$data[$field];
        }
        Problem::check(!$before['main'] || $after['main'], 'Сначала выбери другую основную валюту.');
        Problem::check(!$after['main'] || !$after['hidden'], 'Основную валюту нельзя скрыть.');
        Problem::check(!$euro || $after['auto_rate'], 'Евро — опорная единица курсов.');
        if ($after['crypto'] !== $before['crypto']) {
            Problem::check(!$db->fetchOne('SELECT 1 FROM objects WHERE preferred=? AND cardinality(allowed)>0
                AND NOT (?=ANY(allowed) OR ?=ANY(allowed))',[$id,$id,$after['crypto']?'crypto':'fiat']),
                'Сначала измени ограничения счетов, где эта валюта выбрана по умолчанию.');
        }
        if ($after['main'] && !$before['main']) {
            $before['base']=$db->fetchOne('SELECT name FROM assets WHERE main');
            $after['base']=$name;
            $db->executeStatement('UPDATE assets SET main=false WHERE main');
        }
        $db->executeStatement('UPDATE assets SET name=?,code=?,scale=?,crypto=?,hidden=?,main=?,auto_rate=? WHERE id=?',
            [$name,$code,$scale,(int)$after['crypto'],(int)$after['hidden'],(int)$after['main'],(int)$after['auto_rate'],$id]);
        if (array_key_exists('price',$data)) {
            Problem::check(!$euro && $before['code']===$code, 'Проверь код валюты перед заданием курса.');
            $date=Clock::day($data['day']??'')->format('Y-m-d');
            $before['day']=$after['day']=$date;
            $before['price']=$db->fetchOne('SELECT trim_scale(eur)::text FROM manual_rates WHERE asset=? AND day=?',[$id,$date])?:null;
            $price=$data['price'];
            if ($price===null) {
                Problem::check($before['price']!==null,'Ручного курса на этот день нет.');
                $db->executeStatement('DELETE FROM manual_rates WHERE asset=? AND day=?',[$id,$date]);
            } else {
                RateRules::price($price);
                $db->executeStatement("INSERT INTO manual_rates VALUES(current_setting('drengi.book'),?,?,?)
                    ON CONFLICT (book,asset,day) DO UPDATE SET eur=excluded.eur",[$id,$date,$price]);
            }
            $after['price']=$price;
        }
        if (isset($data['rule']) || isset($data['csv'])) {
            Problem::check(!$euro && $before['code']===$code && $after['auto_rate']===$before['auto_rate'],
                'Проверь режим оценки валюты.');
            $rules=new RateRules($db);
            if (isset($data['rule'])) $rules->set($id,$data['rule'],$before,$after);
            if (isset($data['csv'])) {
                Problem::check(!array_key_exists('price',$data),'Сохрани ручную цену отдельно от импорта.');
                $rules->import($id,$data['csv'],($data['replace']??false)===true,$before,$after);
            }
        }
        return ['asset-'.$id,$before,$after];
    }

    private function add(array $data): array
    {
        $id = 'x'.bin2hex(random_bytes(10));
        $kind = $data['kind']??'';
        $hidden = $data['hidden']??false;
        Problem::check(is_bool($hidden));
        $instrument = $data['instrument']??null;
        $inAccounts = in_array($kind,['account','folder'],true);
        Problem::check($inAccounts || !array_key_exists('description',$data),'Описание доступно только для счёта или папки.');
        if ($kind==='asset' && $instrument!==null) {
            $item = $this->db->fetchAssociative('SELECT code,legacy,kind,scale,series FROM instruments WHERE id=?',[$instrument]);
            Problem::check((bool)$item,'Инструмент не найден.');
            $data += ['name'=>$item['code'],'code'=>$item['code'],'scale'=>$item['scale'],
                'crypto'=>in_array($item['kind'],['native','token'],true)];
        }
        $name = CatalogTree::name($data['name']??'');
        if ($kind === 'asset') {
            $scale = $data['scale']??null;
            $code = strtoupper(self::text($data['code']??'',18));
            $crypto = !empty($data['crypto']);
            Problem::check(preg_match('/^[A-Z0-9._-]{1,18}$/D',$code)===1 && is_int($scale) && $scale>=0 && $scale<=18,
                 'Проверь код и число знаков после запятой.');
            Problem::check(!$this->db->fetchOne('SELECT 1 FROM assets WHERE lower(name)=lower(?) AND lower(code)=lower(?)',[$name,$code]),
                'Такая валюта уже есть.');
            if ($instrument!==null) {
                Problem::check(in_array($code,[$item['code'],$item['legacy']],true) && $crypto===in_array($item['kind'],['native','token'],true),
                    'Проверь выбранный инструмент и его код.');
            }
            Problem::check(is_bool($data['auto_rate']??true));
            $auto=isset($item['series']) && ($data['auto_rate']??true);
            $this->db->executeStatement("INSERT INTO assets(book,id,name,code,scale,crypto,hidden,position,instrument,auto_rate)
                VALUES(current_setting('drengi.book'),?,?,?,?,?,?,(SELECT coalesce(max(position),0)+1 FROM assets),?,?)",
                [$id,$name,$code,$scale,(int)$crypto,(int)$hidden,$instrument,(int)$auto]);
            $result = compact('name','kind','scale','code','crypto','instrument','hidden');
        } else {
            Problem::check(in_array($kind,['account','folder','category','source','tag'],true));
            $parent = $data['parent']??null;
            $description = array_key_exists('description',$data) ? CatalogTree::description($data['description']) : '';
            $debt = $inAccounts && !empty($data['debt']);
            $excluded = $data['excluded']??false;
            Problem::check(is_bool($excluded) && (!$excluded || ($kind==='account' && !$debt && $parent===null)),
                'В скрытые суммы можно добавить только обычный счёт.');
            $icon = $inAccounts ? ($data['icon']??null) : null;
            Icons::check($this->db,$icon);
            if ($parent!==null) {
                $p = $this->db->fetchAssociative('SELECT kind,debt,hidden,excluded FROM objects WHERE id=? AND NOT is_default', [$parent]);
                Problem::check($p && $p['kind']===($kind==='account'?'folder':$kind) && $p['debt']===$debt
                    && !$p['hidden'] && !$p['excluded'], 'Проверь родительскую группу.');
            }
            CatalogTree::available($this->db,$kind,$name,$parent,$debt,$excluded);
            $allowed = $kind==='account' ? ($data['allowed']??[]) : [];
            $preferred = $kind==='account' ? ($data['preferred']??null) : null;
            if ($allowed!==[] || $preferred!==null) $this->accountAssets($allowed,$preferred);
            $this->db->executeStatement("INSERT INTO objects(book,id,name,description,kind,parent,debt,excluded,icon,hidden,preferred,allowed,position)
                VALUES(current_setting('drengi.book'),?,?,?,?,?,?,?,?,?,?,ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb))),
                    (SELECT coalesce(max(position),0)+1 FROM objects))",
                [$id,$name,$description,$kind,$parent,(int)$debt,(int)$excluded,$icon,(int)$hidden,$preferred,json_encode($allowed,JSON_THROW_ON_ERROR)]);
            $result = compact('name','kind','parent','debt','excluded','icon','hidden');
            if ($inAccounts) $result['description']=$description;
            if ($kind==='account') $result += compact('preferred','allowed');
        }
        return [$id,$result];
    }
}

<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** The preview uses private, transaction-local copies of the ledger schema and its checks. */
class BookData
{
    public const COLUMNS = [
        'assets'=>'id,name,code,scale,crypto,hidden,main,position,auto_rate,instrument',
        'icons'=>'id,png,created_at',
        'objects'=>'id,kind,name,parent,position,hidden,debt,excluded,icon,preferred,allowed,through,assigned_to,is_default,description',
        'manual_rates'=>'asset,day,eur',
        'rate_rules'=>'asset,day,method,anchor,factor',
        'entries'=>'op,original,wall,moment,zone,kind,account,ref,asset,minor,note,tags,author,mentions',
        'history'=>'op,action,actor,actor_id,changed,reason,prior,result',
        'book_sources'=>'section,key,fields',
        'receipts'=>'id,created,buyer,source,fiscal,digest,evidence,data,op,revision,completed,issue',
        'receipt_rules'=>'id,shop,name,unit,ref,template',
        'receipt_files'=>'id,receipt,page,mime,bytes,checksum',
        'debt_marks'=>'account,created,through,amounts',
        'operation_links'=>'op,target_op',
        'operation_urls'=>'op,urls',
    ];
    private array $batch = [];
    private int $bytes = 0;
    private array $controls = [];
    private ?ImportInstruments $instruments=null;
    private ?array $defaults = null;
    public string $tagMode='link';
    public ?TagNotes $notes=null;
    public array $newTags=[];

    public function externalEntry(array $row): void
    {
        Problem::check(is_string($row['note']??null),'Проверь комментарий проводки.');
        $this->notes??=new TagNotes([]);
        $linked=$this->notes->imported($row['note'],$row['tags']??[],$this->tagMode,function($name) {
            $id='nt'.(count($this->newTags)+1);
            $this->newTags[]=$name;
            $this->add('objects',compact('id','name')+['kind'=>'tag']);
            return $id;
        });
        $this->add('entries',$linked+$row);
    }

    public function __construct(private readonly Connection $db, private readonly bool $undo=false)
    {
        $db->executeStatement('CREATE TEMP TABLE archive_users (id text PRIMARY KEY, name text NOT NULL,
            member boolean NOT NULL) ON COMMIT DROP');
        foreach (self::COLUMNS as $table=>$columns) {
            $db->executeStatement("CREATE TEMP TABLE $table (LIKE public.$table INCLUDING DEFAULTS
                INCLUDING CONSTRAINTS INCLUDING IDENTITY INCLUDING INDEXES) ON COMMIT DROP");
        }
    }

    public function source(string $section, string $key, array $fields): void
    {
        $allowed = DrebedengiSnapshot::SOURCE_FIELDS[$section]??null;
        Problem::check($allowed && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$key)
            && !array_diff(array_keys($fields),$allowed)
            && array_all($fields,static fn($v)=>$v===null || is_int($v) || is_string($v)),
            'Неизвестная запись источника.');
        $this->add('book_sources',['section'=>$section,'key'=>$key,'fields'=>(object)$fields]);
    }

    public function user(array $row): void
    {
        Problem::check(is_bool($row['member']) && is_string($row['id']) && is_string($row['name']), 'Проверь профиль участника.');
        $this->db->executeStatement('INSERT INTO pg_temp.archive_users VALUES (?,?,?)',
            [$row['id'],$row['name'],(int)$row['member']]);
    }

    public function receiptFile(array $file, ?string $bytes): void
    {
        if ($bytes!==null) ReceiptFiles::validate($file,$bytes);
        $this->db->executeStatement("INSERT INTO pg_temp.receipt_files(id,receipt,page,mime,bytes,checksum,payload)
            VALUES(?,?,?,?,?,?,decode(?,'base64'))",[$file['id'],$file['receipt'],$file['page'],$file['mime'],
                $file['bytes'],$file['checksum'],$bytes!==null ? base64_encode($bytes) : null]);
    }

    public function add(string $table, array $row): void
    {
        if ($table==='objects') {
            if (isset($row['through'])) {
                Problem::check(is_string($row['through']) && $row['kind']==='account','Сверка доступна только для счетов.');
                Clock::cutoff($row['through']);
            }
            $row += ['position'=>0,'hidden'=>false,'debt'=>false,'excluded'=>false,'allowed'=>[],'is_default'=>false,'description'=>''];
            CatalogTree::description($row['description']);
            Problem::check($row['description']==='' || in_array($row['kind'],['account','folder'],true),
                'Описание доступно только для счетов и папок.');
            Problem::check(is_bool($row['is_default']),'Неверный признак служебной статьи.');
            Problem::check(!isset($row['assigned_to']) || is_string($row['assigned_to']),'Проверь привязку профиля.');
            Problem::check(is_array($row['allowed']) && array_is_list($row['allowed'])
                && array_all($row['allowed'],static fn($s)=>is_string($s)), 'Проверь ограничения валют.');
        } elseif ($table==='assets') {
            $row += ['auto_rate'=>true];
            if (!$this->undo && ($row['instrument']??'')==='') {
                $this->instruments??=new ImportInstruments($this->db);
                $row=$this->instruments->resolve($row);
            }
        } elseif ($table==='icons') {
            $row['created_at'] ??= null;
            Problem::check($row['created_at']===null || (is_string($row['created_at'])
                && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d{1,6})?Z$/D',$row['created_at'])),
                'Проверь дату добавления иконки.');
            $png = base64_decode($row['png']??'',true);
            $size = $png && strlen($png)<=524288 ? @getimagesizefromstring($png) : false;
            Problem::check($size && $size[2]===IMAGETYPE_PNG && max($size[0],$size[1])<=2048, 'Неверная иконка PNG.');
        } elseif ($table==='operation_urls') {
            $row['urls']=ExternalLinks::merge([],$row['urls']);
            Problem::check((bool)$row['urls'],'Пустой список ссылок в архиве.');
        } elseif ($table==='debt_marks') {
            $error='Проверь подтверждения взаиморасчётов в архиве.';
            Problem::check(is_string($row['account']) && is_string($row['created']) && is_string($row['through'])
                && is_array($row['amounts']) && array_is_list($row['amounts']),$error);
            Clock::cutoff($row['created']);
            Clock::cutoff($row['through']);
            Problem::check($row['through']<=$row['created'],$error);
            // Keep the historic code and scale even if the original asset was later removed.
            $seen=[];
            foreach ($row['amounts'] as $u) {
                Problem::check(is_object($u) && count((array)$u)===5
                    && is_string($u->key??null) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$u->key) && !isset($seen[$u->key])
                    && is_int($u->scale??null) && $u->scale>=0 && $u->scale<=18
                    && is_string($u->name??null) && mb_strlen($u->name)<=160 && is_string($u->code??null) && mb_strlen($u->code)<=64
                    && is_string($u->minor??null) && preg_match('/^-?[1-9][0-9]{0,39}$/D',$u->minor),$error);
                $seen[$u->key]=true;
            }
        } elseif ($table==='receipts') {
            Problem::check(is_object($row['data']) && is_array($row['data']->items??null)
                && is_string($row['buyer']) && is_bool($row['completed']) && is_int($row['revision'])
                && is_string($row['source']) && is_string($row['issue'])
                && ($row['fiscal']===null || is_string($row['fiscal']))
                && ($row['digest']===null || is_string($row['digest'])),'Повреждён чек в архиве.');
            ReceiptDocument::check(json_decode(json_encode($row['data'],JSON_THROW_ON_ERROR),true,48,JSON_THROW_ON_ERROR));
        } elseif ($table==='entries') {
            if (in_array($row['kind']??null,['expense','income'],true) && ($row['ref']??'')==='') {
                // Older files may omit the article. Never replace an explicit, unknown ID.
                if (!$this->defaults) {
                    $this->flush();
                    $this->defaults = DefaultArticles::install($this->db,true);
                }
                $row['ref']=$this->defaults[$row['kind']==='expense'?'category':'source'];
            }
            $minor = $row['minor']??null;
            Problem::check(is_string($minor) && preg_match('/^(0|-?[1-9]\d{0,18})$/D',$minor)
                && bccomp(ltrim($minor,'-'),(string)PHP_INT_MAX,0)<=0, 'Некорректная сумма проводки.');
            Problem::check(is_array($row['tags']??null) && array_is_list($row['tags']) && array_all($row['tags'],static fn($s)=>is_string($s))
                && is_string($row['note']??null) && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/D',$row['wall']??'')
                && preg_match('/^\d{4}-\d\d-\d\d[T ]\d\d:\d\d:\d\d(Z|[+-]\d\d(:\d\d)?)$/D',$row['moment']??''),
                'Некорректное время, примечание или теги проводки.');
        } elseif ($table==='manual_rates' || $table==='rate_rules') {
            Clock::day($row['day']??'');
            if ($table==='manual_rates' || isset($row['factor'])) RateRules::price($row['eur']??$row['factor']??'');
        } elseif ($table==='history') {
            Problem::check(in_array($row['action']??null,['create','void','edit','settings','add','asset','move','remove','merge','bulk','icon','timezone','assign','receipt'],true)
                && is_string($row['actor']??null) && is_string($row['reason']??null), 'Неизвестная запись истории.');
            if ($row['action']==='assign') {
                foreach ([$row['prior']??null,$row['result']??null] as $item) {
                    Problem::check(is_string($item->id??null) && is_string($item->name??null),'Неверная история привязки.');
                }
            }
            if ($row['action']==='merge') {
                foreach ([$row['prior']??null,$row['result']??null] as $item) {
                    Problem::check(is_string($item->id??null) && is_string($item->name??null)
                        && in_array($item->kind??null,['folder','account','category','source','tag','asset'],true)
                        && ($item->kind!=='asset' || (is_string($item->code??null) && is_int($item->scale??null)
                            && $item->scale>=0 && $item->scale<=18)), 'Проверь историю объединений.');
                }
                Problem::check($row['prior']->kind===$row['result']->kind,'Не совпадают типы объединённых элементов.');
            }
        }
        foreach (['id','op','target_op'] as $field) {
            if ($field==='op' && $table==='receipts' && $row[$field]===null) continue;
            if (array_key_exists($field,$row)) {
                Problem::check(is_string($row[$field]) && preg_match('/^[a-zA-Z0-9_-]{1,160}$/D',$row[$field])
                    && $row[$field]!=='__proto__', 'Неверный идентификатор в архиве.');
            }
        }
        $json = json_encode($row, JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE, 48);
        $this->batch[$table][] = $json;
        $this->bytes += strlen($json);
        if (count($this->batch[$table])>=512 || $this->bytes>=2097152) $this->flush();
    }

    private function flush(): void
    {
        foreach ($this->batch as $table=>$rows) {
            $cols = self::COLUMNS[$table];
            // Historic requests are not credentials for replay in the new book.
            $extra = $table==='history' ? ',request,fingerprint' : '';
            $values = $table==='history' ? ",gen_random_uuid(),''" : '';
            $this->db->executeStatement("INSERT INTO pg_temp.$table(book,$cols$extra)
                SELECT current_setting('drengi.book'),$cols$values
                FROM jsonb_populate_recordset(NULL::pg_temp.$table,CAST(? AS jsonb))", ['['.implode(',',$rows).']']);
        }
        $this->batch = [];
        $this->bytes = 0;
    }

    // Earlier full archives only carried the original Drebedengi text in source.jsonl.
    public function restoreDescriptions(array $missing): void
    {
        $this->flush();
        $this->db->executeStatement(<<<'SQL'
            UPDATE pg_temp.objects o SET description=s.fields->>'description'
            FROM pg_temp.book_sources s WHERE s.book=o.book AND s.section='objects' AND s.key=o.id AND s.fields->'id'=to_jsonb(o.id)
              AND jsonb_typeof(s.fields->'description')='string' AND o.kind IN ('account','folder')
              AND o.id IN (SELECT jsonb_array_elements_text(?::jsonb))
            SQL,[json_encode($missing,JSON_THROW_ON_ERROR)]);
    }

    public function control(string $day,string $account,string $asset,string $minor): void
    {
        $this->controls[$day][$account.':'.$asset] = $minor;
    }

    // A snapshot's control totals refer to the source calendar, even if its timestamps cross midnight.
    public static function sourceBalances(Connection $db, string $day): array
    {
        $stop = Clock::day($day==='current'?'2100-12-31':$day)->modify('+1 day')->format('Y-m-d');
        return $db->fetchAllAssociative("SELECT account,asset,sum(minor)::text AS minor FROM entries
            WHERE book=current_setting('drengi.book') AND (kind='opening' OR wall<?) GROUP BY account,asset",[$stop]);
    }

    public function check(bool $native, ?string $fee, bool $legacy=false, bool $partial=false): int
    {
        if (!$native) $this->add('objects',['id'=>'me','kind'=>'author','name'=>'Вы · Дреньги','position'=>1]);
        $this->flush();
        $db = $this->db;
        $names=TagNotes::names($db);
        Problem::check(!$db->fetchOne("SELECT 1 FROM pg_temp.operation_urls u WHERE NOT EXISTS
            (SELECT 1 FROM pg_temp.entries e WHERE e.op=u.op AND e.kind<>'opening')"),
            'В архиве есть внешние ссылки без операции.');
        Problem::check(!$db->fetchOne("SELECT 1 FROM pg_temp.operation_links l WHERE NOT EXISTS
            (SELECT 1 FROM pg_temp.entries e WHERE e.op=l.op AND e.kind<>'opening') OR NOT EXISTS
            (SELECT 1 FROM pg_temp.entries e WHERE e.op=l.target_op AND e.kind<>'opening')"),
            'В архиве есть связь с отсутствующей операцией.');
        Problem::check(!$db->fetchOne("SELECT 1 FROM pg_temp.debt_marks m WHERE NOT EXISTS
            (SELECT 1 FROM pg_temp.objects o WHERE o.id=m.account AND o.kind='account' AND o.debt)"),
            'Для подтверждения взаиморасчётов нужен долговой счёт.');
        // The server's previous copy may predate the naming rules for mentions.
        if (!$this->undo) {
            $tagKeys=[];
            foreach ($names as $name) {
                $key=TagNotes::key($name);
                Problem::check(TagNotes::valid($name),'Проверь названия тегов. Допускается до 64 знаков без квадратных скобок и переносов строк.');
                Problem::check(!isset($tagKeys[$key]),'В архиве несколько тегов с именем «'.$name.'». Задай разные названия.');
                $tagKeys[$key]=true;
            }
        }
        $notes=new TagNotes($names);
        foreach ($db->iterateAssociative('SELECT note,mentions,array_to_json(tags) AS tags FROM entries WHERE mentions IS NOT NULL') as $row) {
            $links=json_decode($row['mentions'],true,8,JSON_THROW_ON_ERROR);
            $tags=json_decode($row['tags'],true,8,JSON_THROW_ON_ERROR);
            $error='Упоминания тегов не совпадают с комментарием или тегами позиции.';
            Problem::check(is_array($links) && count($links)===2 && is_array($links['manual']??null)
                && array_is_list($links['manual']) && array_all($links['manual'],static fn($s)=>is_string($s)),$error);
            $parsed=$notes->link($row['note'],$links['manual'],static fn()=>throw new Problem($error));
            Problem::check($parsed['note']===$row['note'] && isset($parsed['mentions'])
                && ($links['parts']??null)===$parsed['mentions']['parts'] && $links['manual']===$parsed['mentions']['manual']
                && !array_diff($parsed['tags'],$tags) && !array_diff($tags,$parsed['tags']),$error);
        }
        Problem::check(!$db->fetchOne("SELECT 1 FROM pg_temp.receipt_files f LEFT JOIN pg_temp.receipts r ON r.id=f.receipt
            GROUP BY r.id HAVING r.id IS NULL OR min(page)<>1 OR max(page)<>count(*) OR sum(bytes)>?",[ReceiptFiles::BATCH]),
            'Проверь комплект файлов чека.');
        if (!$native) {
            $db->executeStatement("INSERT INTO pg_temp.archive_users SELECT id,name,id='me' FROM objects WHERE kind='author'");
        }
        if (!$legacy && !$partial) {
            Problem::check($db->fetchOne("SELECT 1 FROM archive_users WHERE member")
                && !$db->fetchOne("SELECT 1 FROM archive_users u FULL JOIN (SELECT * FROM objects WHERE kind='author') o USING(id)
                    WHERE u.name IS DISTINCT FROM o.name OR o.preferred IS NOT NULL OR o.parent IS NOT NULL")
                && !$db->fetchOne("SELECT 1 FROM history WHERE actor_id IS NOT NULL AND actor_id NOT IN (SELECT id FROM archive_users)")
                && !$db->fetchOne("SELECT 1 FROM receipts WHERE buyer NOT IN (SELECT id FROM archive_users)"),
                'Не совпали авторы и участники бюджета.');
        }
        Problem::check(($partial || $db->fetchOne("SELECT count(*)=1 FROM assets WHERE main"))
            && ($native || $db->fetchOne("SELECT 1 FROM objects WHERE kind='account'"))
            && !$db->fetchOne("SELECT 1 FROM assets a LEFT JOIN instruments i ON i.id=a.instrument
                WHERE a.instrument IS NOT NULL AND i.id IS NULL"), 'Нужны основная валюта, счёт и корректные связи валют.');
        Problem::check($fee===null || $db->fetchOne("SELECT 1 FROM objects WHERE kind='category' AND id=?",[$fee]),
            'Категория комиссии не найдена.');
        Problem::check(!$db->fetchOne(<<<'SQL'
            WITH RECURSIVE tree(id) AS (
                SELECT id FROM objects WHERE parent IS NULL
                UNION ALL SELECT o.id FROM objects o JOIN tree t ON o.parent=t.id
            )
            SELECT 1 FROM objects o LEFT JOIN tree USING(id)
              LEFT JOIN objects p ON p.id=o.parent
              LEFT JOIN objects u ON u.id=o.assigned_to
              LEFT JOIN icons i ON i.id=o.icon
              LEFT JOIN assets a ON a.id=o.preferred
            WHERE tree.id IS NULL OR p.is_default OR (o.parent IS NOT NULL AND p.kind<>CASE WHEN o.kind='account' THEN 'folder' ELSE o.kind END)
               OR (o.assigned_to IS NOT NULL AND (u.kind IS DISTINCT FROM 'author' OR u.assigned_to IS NOT NULL))
               OR (o.icon IS NOT NULL AND i.id IS NULL)
               OR (o.preferred IS NOT NULL AND a.id IS NULL)
               OR EXISTS (SELECT FROM unnest(o.allowed) v WHERE v NOT IN ('fiat','crypto') AND v NOT IN (SELECT id FROM assets))
            SQL), 'В справочнике есть цикл, некорректная дата или неизвестная ссылка.');
        Problem::check(!$db->fetchOne(<<<'SQL'
            SELECT 1 FROM entries e LEFT JOIN objects a ON e.account=a.id
              LEFT JOIN objects r ON r.id=e.ref LEFT JOIN objects u ON e.author=u.id
              LEFT JOIN assets c ON e.asset=c.id
            WHERE a.kind IS DISTINCT FROM 'account' OR c.id IS NULL OR NOT isfinite(e.moment)
               OR wall::date NOT BETWEEN '1900-01-01' AND '2100-12-31'
               OR (e.author IS NOT NULL AND u.kind IS DISTINCT FROM 'author')
               OR (e.kind='expense' AND r.kind IS DISTINCT FROM 'category')
               OR (e.kind='income' AND r.kind IS DISTINCT FROM 'source')
               OR EXISTS (SELECT FROM unnest(e.tags) t WHERE t NOT IN (SELECT id FROM objects WHERE kind='tag'))
            SQL), 'У проводки неверная дата или ссылка на счёт, валюту, автора, статью или тег.');
        $this->defaults ??= DefaultArticles::install($db,true);
        Problem::check(!$db->fetchOne(<<<'SQL'
            WITH groups AS (
                SELECT op, count(*) n, count(*) FILTER (WHERE kind IN ('transfer','exchange')) legs,
                    count(DISTINCT kind) kinds, count(*) FILTER (WHERE kind='expense') expenses,
                    bool_or(kind='opening') opening FROM entries GROUP BY op
            )
            SELECT 1 FROM groups WHERE (opening AND n<>1) OR (legs=0 AND kinds<>1)
              OR (legs>0 AND (legs<>2 OR n<>legs+expenses OR expenses>1))
            UNION ALL
            SELECT 1 FROM entries a LEFT JOIN entries b ON b.op=a.op AND b.kind=a.kind AND b.minor>0
            WHERE a.kind IN ('transfer','exchange') AND a.minor<0 AND
                (b.id IS NULL OR a.wall<>b.wall OR
                (a.kind='exchange' AND (a.account<>b.account OR a.asset=b.asset)) OR
                (a.kind='transfer' AND (a.account=b.account OR (a.asset=b.asset AND a.minor<>-b.minor))))
            UNION ALL
            SELECT 1 FROM entries WHERE kind IN ('transfer','exchange') GROUP BY op HAVING count(*) FILTER(WHERE minor<0)<>1
            SQL), 'Нарушена связь между строками операции, перевода или обмена.');
        Problem::check(!$db->fetchOne("SELECT 1 FROM manual_rates WHERE asset NOT IN (SELECT id FROM assets)
            UNION ALL SELECT 1 FROM rate_rules WHERE asset NOT IN (SELECT id FROM assets) OR anchor NOT IN (SELECT id FROM assets)"),
            'Неизвестная валюта курса.');
        (new RateRules($db))->checkLinks();
        $total = 0;
        foreach ($this->controls as $day=>$balances) {
            $actual = [];
            foreach (self::sourceBalances($db,$day) as $r) {
                $actual[$r['account'].':'.$r['asset']] = $r['minor'];
            }
            ksort($balances);
            ksort($actual);
            Problem::check(array_filter($actual)===array_filter($balances),"Не сошлись контрольные остатки за $day.");
            $total += count($balances);
        }
        return $total;
    }

    public function historicalOwner(): bool
    {
        return (bool)$this->db->fetchOne("SELECT EXISTS (SELECT FROM pg_temp.entries WHERE author='me')
            OR EXISTS (SELECT FROM pg_temp.receipts WHERE buyer='me')
            OR EXISTS (SELECT FROM pg_temp.history WHERE actor_id='me')
            OR EXISTS (SELECT FROM pg_temp.objects WHERE assigned_to='me' OR
                (id='me' AND (kind<>'author' OR icon IS NOT NULL OR assigned_to IS NOT NULL OR name<>'Вы · Дреньги')))");
    }

    public function authors(bool $historicalOwner, bool $same): array
    {
        return $this->db->fetchAllAssociative(<<<'SQL'
            SELECT o.id,o.name,coalesce(e.total,0) AS total,
                (NOT CAST(? AS boolean) OR p.linked IS NOT TRUE OR u.member IS FALSE) AS "canReplace",
                EXISTS (SELECT FROM pg_temp.objects a WHERE a.assigned_to=o.id) AS grouped
            FROM pg_temp.objects o LEFT JOIN public.book_people p ON p.id=o.id
            LEFT JOIN pg_temp.archive_users u ON u.id=o.id
            LEFT JOIN (SELECT coalesce(a.assigned_to,a.id) AS author,count(DISTINCT e.op) AS total
                FROM pg_temp.entries e JOIN pg_temp.objects a ON a.id=e.author
                WHERE e.kind<>'opening' GROUP BY 1) e ON e.author=o.id
            WHERE o.kind='author' AND o.assigned_to IS NULL AND (o.id<>'me' OR CAST(? AS boolean))
            ORDER BY total DESC,o.name,o.id
            SQL,[(int)$same,(int)$historicalOwner]);
    }

    public function profileWarnings(bool $same): array
    {
        $db = $this->db;
        Problem::check(!$db->fetchOne("SELECT 1 FROM public.book_people p JOIN pg_temp.objects o USING(id)
            WHERE p.linked AND o.kind<>'author' LIMIT 1") &&
            !$db->fetchOne('SELECT 1 FROM public.book_people p JOIN public.icons i ON i.id=p.icon
                JOIN pg_temp.icons t ON i.id=t.id WHERE p.linked AND i.png<>t.png'),
            'В архиве занят идентификатор участника или его аватара. Выбери другой бюджет.');
        $warnings = [];
        if (!$same) return $warnings;
        foreach ($db->fetchAllAssociative("SELECT left(o.name,80) AS original,p.name
            FROM public.book_people p JOIN pg_temp.objects o USING(id)
            LEFT JOIN pg_temp.archive_users u USING(id)
            WHERE p.linked AND u.member IS NOT FALSE AND o.assigned_to IS NULL AND o.name<>p.name
              AND EXISTS (SELECT FROM pg_temp.entries e JOIN pg_temp.objects a ON a.id=e.author
                          WHERE a.id=o.id OR a.assigned_to=o.id)
            ORDER BY p.id") as $match) {
            $warnings[] = "Операции автора «{$match['original']}» попадут в местный профиль «{$match['name']}». Совпал идентификатор автора.";
        }
        return $warnings;
    }

    /** A previously invited ghost may now have a local login. Keep file-only authors separate. */
    public function separateGhosts(bool $same, bool $historicalOwner): array
    {
        $db = $this->db;
        $map = [];
        if (!$historicalOwner && !$db->fetchOne("SELECT 1 FROM public.book_people WHERE id='me' AND linked")) {
            $db->executeStatement("DELETE FROM pg_temp.objects WHERE id='me' AND kind='author'");
            $db->executeStatement("DELETE FROM pg_temp.archive_users WHERE id='me'");
        }
        foreach ($db->fetchFirstColumn("SELECT o.id FROM pg_temp.objects o
            JOIN public.book_people p USING(id) LEFT JOIN pg_temp.archive_users u USING(id)
            WHERE p.linked AND (o.id<>'me' OR CAST(? AS boolean))
              AND (NOT CAST(? AS boolean) OR NOT u.member OR o.assigned_to IS NOT NULL)",
            [(int)$historicalOwner,(int)$same]) as $old) {
            $id = $map[$old] = 'g'.bin2hex(random_bytes(12));
            $db->executeStatement('UPDATE pg_temp.objects SET id=? WHERE id=?',[$id,$old]);
            $db->executeStatement('UPDATE pg_temp.objects SET assigned_to=? WHERE assigned_to=?',[$id,$old]);
            $db->executeStatement('UPDATE pg_temp.archive_users SET id=? WHERE id=?',[$id,$old]);
            $db->executeStatement('UPDATE pg_temp.entries SET author=? WHERE author=?',[$id,$old]);
            $db->executeStatement('UPDATE pg_temp.receipts SET buyer=? WHERE buyer=?',[$id,$old]);
            $db->executeStatement('UPDATE pg_temp.history SET actor_id=? WHERE actor_id=?',[$id,$old]);
            foreach (['prior','result'] as $field) {
                // History also contains snapshots of lines. Remap references only, never notes or signatures.
                $db->executeStatement("UPDATE pg_temp.history SET $field=(
                    SELECT jsonb_agg(CASE WHEN line->>'author'=? THEN jsonb_set(line,'{author}',to_jsonb(?::text))
                        ELSE line END ORDER BY n) FROM jsonb_array_elements($field) WITH ORDINALITY AS x(line,n))
                    WHERE $field @> jsonb_build_array(jsonb_build_object('author',?::text))",[$old,$id,$old]);
                $db->executeStatement("UPDATE pg_temp.history SET $field=jsonb_set($field,'{id}',to_jsonb(?::text))
                    WHERE action='assign' AND $field->>'id'=?",[$id,$old]);
            }
            $db->executeStatement("UPDATE pg_temp.book_sources SET key=? WHERE section IN ('authors','members') AND key=?",[$id,$old]);
        }
        return $map;
    }

    public function replace(string $backup, array $settings, bool $native, bool $undo): void
    {
        $db = $this->db;
        // Preserve the local identity of both current and former members, including their avatars.
        $db->executeStatement('INSERT INTO pg_temp.icons AS saved(book,id,png,created_at)
            SELECT i.book,i.id,i.png,i.created_at FROM public.icons i
            WHERE i.id IN (SELECT icon FROM public.book_people WHERE linked)
            ON CONFLICT(book,id) DO UPDATE SET created_at=coalesce(excluded.created_at,saved.created_at)');
        $db->executeStatement("INSERT INTO pg_temp.objects(book,id,kind,name,position,icon)
            SELECT o.book,o.id,o.kind,o.name,o.position,o.icon FROM public.objects o JOIN public.book_people p USING(id)
            WHERE p.linked ON CONFLICT(book,id) DO UPDATE SET name=excluded.name,icon=excluded.icon");
        $db->executeStatement('SET CONSTRAINTS ALL DEFERRED');
        $db->fetchOne("SELECT public.begin_full_restore(decode(?,'base64'),?,
            (SELECT jsonb_agg(to_jsonb(u)) FROM pg_temp.archive_users u),?)",
            [base64_encode($backup),$settings['name']??null,(int)$undo]);
        $db->executeStatement('DELETE FROM public.book_sources');
        $db->executeStatement('DELETE FROM public.operation_urls');
        $db->executeStatement('DELETE FROM public.receipts');
        $db->executeStatement('DELETE FROM public.receipt_rules');
        // The rollback ZIP contains file metadata. Swap originals in place, without a second copy in PHP.
        if (!$undo) $db->executeStatement('DELETE FROM public.receipt_files WHERE previous');
        $db->executeStatement('UPDATE public.receipt_files SET previous=NOT previous');
        $this->install($settings,$native,$undo);
    }

    public function install(array $settings, bool $native, bool $undo=false): void
    {
        $db = $this->db;
        foreach (self::COLUMNS as $table=>$cols) {
            if ($table==='receipt_files') {
                if ($undo) continue;
                $cols .= ',payload';
            }
            $order = match ($table) {
                'entries' => $native ? ' ORDER BY id' : ' ORDER BY wall,id',
                'history' => ' ORDER BY version',
                default => '',
            };
            if ($table==='history') $cols .= ',request,fingerprint';
            $db->executeStatement("INSERT INTO public.$table(book,$cols)
                SELECT current_setting('drengi.book'),$cols FROM pg_temp.$table$order");
        }
        if ($native && array_key_exists('default_timezone',$settings)) {
            $db->executeStatement('UPDATE public.books SET default_timezone=?',[$settings['default_timezone']]);
        }
        $db->executeStatement("UPDATE public.books SET imported_through=?,movements=?,controls=?,fee_category=?,
            exception_tags=ARRAY(SELECT jsonb_array_elements_text(CAST(? AS jsonb)))",
            [$settings['imported_through'],$settings['movements'],$settings['controls'],$settings['fee_category'],
                json_encode($settings['exception_tags']??[],JSON_THROW_ON_ERROR)]);
        $db->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
    }
}

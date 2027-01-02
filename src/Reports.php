<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\{ArrayParameterType,Connection,ParameterType};

final readonly class Reports
{
    private const PAGE = 60;
    public const SEARCH_LIMIT = 4096;
    public const REVISION = 'SELECT coalesce(max(version),0) FROM history';
    private const EXCEPTIONAL = "(kind IN ('expense','income') AND tags && (SELECT exception_tags FROM books))";

    public const HAS_RATES = <<<'SQL'
        EXISTS(SELECT 1 FROM manual_rates WHERE asset=assets.id)
        OR EXISTS(SELECT 1 FROM rate_rules WHERE asset=assets.id OR anchor=assets.id)
        SQL;

    private const ASSET_USED = self::HAS_RATES."\n".<<<'SQL'
        OR EXISTS(SELECT 1 FROM entries WHERE asset=assets.id)
        OR assets.id IN (SELECT DISTINCT jsonb_array_elements(prior)->>'asset' FROM history WHERE jsonb_typeof(prior)='array')
        SQL;

    public function __construct(private Connection $db, private string $zone)
    {
        Clock::zone($zone);
    }

    public static function balances(Connection $db, string $day, string $zone): array
    {
        [,$until] = Clock::range($day,$day,$zone);
        return $db->fetchAllAssociative("SELECT account,asset,sum(minor)::text AS minor FROM entries
                WHERE book=current_setting('drengi.book') AND (kind='opening' OR moment<?) GROUP BY account,asset", [$until]);
    }

    public function atCutoff(string $through): array
    {
        Clock::cutoff($through);
        return $this->db->fetchAllAssociative("SELECT account,asset,sum(minor)::text AS minor FROM entries
            WHERE kind='opening' OR moment<=? GROUP BY account,asset", [$through]);
    }

    // Round each account's currency balance exactly as shown in the balance panel.
    private const ACCOUNT_BALANCES = <<<'SQL'
        SELECT CAST(:day AS date) AS day,account,asset,sum(minor) AS minor FROM entries
        WHERE book=current_setting('drengi.book') AND (kind='opening' OR moment<:until)
            AND (CAST(:accounts AS jsonb) IS NULL OR account IN (SELECT jsonb_array_elements_text(CAST(:accounts AS jsonb))))
        GROUP BY account,asset
        SQL;

    public function balanceRows(string $day,?array $accounts,string $target): iterable
    {
        [,$until]=Clock::range($day,$day,$this->zone);
        $params=compact('day','until')+['accounts'=>$accounts===null ? null : json_encode($accounts,JSON_THROW_ON_ERROR)];
        if ($target==='') {
            $sql='SELECT account,asset,minor::text FROM ('.self::ACCOUNT_BALANCES.') b';
        } else {
            Rates::target($this->db,$target);
            $params['target']=$target;
            $sql=Rates::valued($this->db,$this->zone,'historical',self::ACCOUNT_BALANCES).'
                SELECT account,asset,minor::text,trim_scale(converted)::text AS converted,
                    CASE WHEN converted IS NULL THEN missing_asset END AS missing,
                    converted IS NULL AND target_source IS NULL AS "missingTarget" FROM valued';
        }
        return $this->db->iterateAssociative($sql.' JOIN assets a ON a.id=asset ORDER BY a.main DESC,a.position,a.id',$params);
    }

    // A compact answer for callers that only need the value, without the full account list.
    public function balanceValue(array $q): array
    {
        $day=$q['day']??'';
        $target=$q['target']??'';
        Rates::target($this->db,$target);
        [,$until]=Clock::range($day,$day,$this->zone);
        if (isset($q['accounts'])) {
            $accounts=$q['accounts'];
            Problem::check(is_array($accounts) && array_is_list($accounts) && $accounts!==[] &&
                !array_diff($accounts,$this->db->fetchFirstColumn("SELECT id FROM objects WHERE kind='account'")),
                'Проверь список счетов.');
        } else {
            $accounts=$this->db->fetchFirstColumn("WITH RECURSIVE visible AS (
                SELECT id,kind,excluded FROM objects WHERE parent IS NULL AND NOT hidden AND kind IN ('folder','account')
                UNION SELECT o.id,o.kind,o.excluded FROM objects o JOIN visible v ON v.id=o.parent WHERE NOT o.hidden)
                SELECT id FROM visible WHERE kind='account' AND NOT excluded");
        }
        $rows=self::ACCOUNT_BALANCES.' HAVING sum(minor)<>0';
        $mode=$q['mode']??'historical';
        $sql=Rates::valued($this->db,$this->zone,$mode,$rows).'
            SELECT asset,sum(minor)::text AS minor,trim_scale(sum(converted))::text AS converted,
                   CASE WHEN converted IS NULL THEN missing_asset END AS missing FROM valued GROUP BY 1,4 ORDER BY asset';
        $parts=$this->db->fetchAllAssociative($sql,compact('target','day','until')+['accounts'=>json_encode($accounts,JSON_THROW_ON_ERROR)]);
        $minor='0';
        $missing=[];
        foreach ($parts as $part) {
            if ($part['missing']!==null) $missing[$part['missing']]=true;
            else $minor=bcadd($minor,$part['converted'],0);
        }
        return compact('day','target','mode','parts')+['minor'=>$missing?null:$minor,'missing'=>array_keys($missing)];
    }

    public function catalog(): array
    {
        $db = $this->db;
        $book = $db->fetchAssociative('SELECT *, array_to_json(exception_tags) AS exception_tags,
            EXISTS(SELECT FROM book_copies) AS can_undo FROM books');
        Problem::check((bool)$book, 'Личный архив ещё не загружен.', 409);
        $book['exception_tags'] = json_decode($book['exception_tags']);
        unset($book['archive_id']);
        $book['viewStamp'] = OperationLinks::stamp($book['generation'],'');
        $objects = $db->fetchAllAssociative('SELECT id,kind,name,description,parent,position,hidden,debt,excluded,icon,
            preferred,array_to_json(allowed) AS allowed,through,assigned_to,is_default FROM objects ORDER BY is_default DESC,position,id');
        foreach ($objects as &$object) {
            $object['allowed'] = json_decode($object['allowed']);
            if ($object['through']) $object['through']=Clock::utc($object['through']);
        }
        return [
            'book'=>$book, 'objects'=>$objects, 'zones'=>\DateTimeZone::listIdentifiers(),
            'merged'=>array_map(static fn($value)=>json_decode($value),$db->fetchFirstColumn(
                "SELECT prior || jsonb_build_object('into',result->>'id') FROM history WHERE action='merge' ORDER BY version")),
            'instruments'=>$db->fetchAllAssociative('SELECT id,code,kind,name,scale,series,archived,bank FROM instruments ORDER BY archived,code,id'),
            'assets'=>$db->fetchAllAssociative('SELECT id,name,code,scale,crypto,hidden,main,auto_rate,instrument
                FROM assets ORDER BY main DESC,position,id'),
            'icons'=>$db->fetchAllKeyValue('SELECT id,png FROM icons ORDER BY id'),
        ];
    }

    public function assetUsed(string $asset): bool
    {
        return (bool)$this->db->fetchOne('SELECT '.self::ASSET_USED.' FROM assets WHERE id=?',[$asset]);
    }

    public function version(?string $op = null): int
    {
        return (int)$this->db->fetchOne(self::REVISION.
            ($op!==null ? ' WHERE op=?' : ''), $op!==null ? [$op] : []);
    }

    public function catalogVersion(): int
    {
        return (int)$this->db->fetchOne("SELECT coalesce(max(version),0) FROM history
            WHERE action IN ('move','add','settings','asset','remove','merge','icon')");
    }

    private function local(string $alias=''): string
    {
        return 'timezone('.$this->db->quote($this->zone).', '.$alias.'moment)';
    }

    private function fields(): string
    {
        return 'e.id::text,e.op,e.original,e.wall,e.moment,e.zone,e.kind,e.account,e.ref,e.asset,
                e.minor::text,'.TagNotes::sql().' AS note,e.mentions,array_to_json(e.tags) AS tags,e.author,'.$this->local('e.').' AS "when"';
    }

    private static function decode(array &$row): void
    {
        $row['tags']=json_decode($row['tags']);
        if ($row['mentions']!==null) $row['mentions']=json_decode($row['mentions'],true,8,JSON_THROW_ON_ERROR);
    }

    public function lines(string $op): array
    {
        return $this->entryRows('op=?',$op);
    }

    /** Private details for the visible rows on our side of a debt comparison. */
    public function debtLines(string $account,array $ids): array
    {
        if (!$ids) return [];
        $rows=$this->db->fetchAllAssociative("SELECT {$this->fields()},
            (SELECT p.account FROM entries p WHERE e.kind='transfer' AND p.op=e.op AND p.kind='transfer'
                AND p.id<>e.id LIMIT 1) AS peer FROM entries e WHERE e.account=? AND e.id IN (?)",
            [$account,$ids],[ParameterType::STRING,ArrayParameterType::STRING]);
        foreach ($rows as &$row) self::decode($row);
        return array_column($rows,null,'id');
    }

    public function openings(string $account): array
    {
        $row = $this->db->fetchAssociative("SELECT through FROM objects WHERE id=? AND kind='account'",[$account]);
        Problem::check((bool)$row,'Счёт не найден.',404);
        if ($row['through']) $row['through'] = Clock::utc($row['through']);
        return $row + ['rows'=>$this->entryRows("account=? AND kind='opening'",$account)];
    }

    private function entryRows(string $where, string $id): array
    {
        $rows = $this->db->fetchAllAssociative("SELECT {$this->fields()} FROM entries e WHERE $where ORDER BY e.id", [$id]);
        foreach ($rows as &$row) {
            self::decode($row);
        }
        return $rows;
    }

    public function operation(string $op, bool $includeHistory=true, bool $locate=false): array
    {
        $rows = $this->lines($op);
        Problem::check((bool)$rows, 'Запись удалена или отсутствует.', 404);
        $data=['op'=>$op,'version'=>$this->version($op),'lines'=>$rows];
        if ($rows[0]['kind']!=='opening') {
            $links=new OperationLinks($this->db,$this->zone);
            $data['links']=['web'=>$links->web($op)];
            $data['related']=$links->related([$op],true)[$op]??[];
            $data['externalLinks']=ExternalLinks::read($this->db,[$op])[$op]??[];
            if ($locate) {
                $day=substr(max(array_column($rows,'when')),0,10);
                [$where,$p]=$this->filter(['from'=>$day,'to'=>$day]);
                // Use exactly the journal order, including ties and groups crossing midnight.
                $position=$this->db->fetchOne("SELECT n FROM (
                    SELECT op,row_number() OVER (ORDER BY max(moment) DESC,max(id) DESC)-1 AS n
                    FROM entries WHERE $where GROUP BY op) ranked WHERE op=:op",$p+['op'=>$op]);
                $data['journal']=['day'=>$day,'offset'=>intdiv((int)$position,self::PAGE)*self::PAGE];
            }
        }
        return $data+($includeHistory ? $this->history(['op'=>$op]) : []);
    }

    private static function textFilter(array $q, array &$p, bool $statement=false): string
    {
        $text=$q['text']??'';
        Problem::check(is_string($text) && mb_strlen($text)<=self::SEARCH_LIMIT && !str_contains($text,"\0"),'Проверь строку поиска.');
        $text=trim($text);
        if ($text==='') return '';
        $p['txt']=str_replace('ё','е',mb_strtolower($text));
        $fields=$statement
            ? "strpos(replace(lower(note),'ё','е'),:txt)>0 OR EXISTS (
                SELECT 1 FROM objects o WHERE o.id IN (s.ref,s.peer)
                  AND strpos(replace(lower(o.name),'ё','е'),:txt)>0)"
            : "strpos(replace(lower(".TagNotes::sql()."),'ё','е'),:txt)>0
                OR account IN (SELECT id FROM objects WHERE strpos(replace(lower(name),'ё','е'),:txt)>0)
                OR ref IN (SELECT id FROM objects WHERE strpos(replace(lower(name),'ё','е'),:txt)>0)
                OR asset IN (SELECT id FROM assets WHERE strpos(lower(name||' '||code),:txt)>0)";
        // Keep literal fragments searchable, including when a complete pasted URL normalizes to ASCII.
        $url=ExternalLinks::address($text);
        $canonical='';
        if ($url!==null && $url!==$text) {
            $p['canonical']=strtolower($url);
            $canonical=' OR strpos(lower(l.url),:canonical)>0';
        }
        // A matching attachment selects the operation once, even if several links match.
        return "($fields OR op IN (
            SELECT u.op FROM operation_urls u CROSS JOIN LATERAL jsonb_to_recordset(u.urls) l(url text,title text)
            WHERE strpos(lower(l.url),:txt)>0 OR strpos(replace(lower(l.title),'ё','е'),:txt)>0$canonical))";
    }

    private function filter(array $q, bool $openingsOnly=false): array
    {
        [$basis,$start,$stop] = TimeFilter::period($q,$this->zone);
        if (isset($q['after']) || isset($q['since'])) {
            // A bookmarked fixed boundary stays put even after the next reconciliation.
            Problem::check(!isset($q['after'],$q['since']) && !isset($q['timeBasis']) && !empty($q['account']));
            $cut=Clock::cutoff($q['after']??$q['since']);
            $next=$cut->modify('+1 second');
            if (isset($q['after'])) Problem::check((bool)$this->db->fetchOne(
                "SELECT 1 FROM objects WHERE kind='account' AND id=? AND through=?",[$q['account'],$q['after']]),
                'Изменилась сверка счёта. Заново открой выписку.',409);
            Problem::check($next->setTimezone(Clock::zone($this->zone))->format('Y-m-d')===$q['from'],
                'Проверь начало периода после сверки.');
            $start=$next->format('c');
        }
        $parts = $openingsOnly ? ["kind='opening'"] : ["kind<>'opening'","$basis >= :first","$basis < :stop"];
        $p = $openingsOnly ? [] : ['first'=>$start,'stop'=>$stop];
        TimeFilter::conditions($q,$parts,$p);
        foreach (['kind','asset'] as $key) {
            if (($q[$key]??'') !== '') {
                $parts[] = "$key=:$key";
                $p[$key] = $q[$key];
            }
        }
        if (($q['author']??'')!=='') {
            $parts[] = '(author=:author OR author IN (SELECT id FROM objects WHERE assigned_to=:author))';
            $p['author'] = $q['author'];
        }
        foreach (['account','ref'] as $key) {
            if (($q[$key]??'')!=='') {
                if ($key==='ref' && !empty($q['exactRef'])) {
                    $parts[] = 'ref=:ref';
                    $p['ref']=$q['ref'];
                    continue;
                }
                $parts[] = "$key IN (WITH RECURSIVE branch(id) AS (
                  SELECT CAST(:$key AS text) UNION SELECT o.id FROM objects o JOIN branch b ON o.parent=b.id)
                  SELECT id FROM branch)";
                $p[$key] = $q[$key];
            }
        }
        if (($q['tag']??'')!=='') {
            $parts[] = ':tag = ANY(tags)';
            $p['tag'] = $q['tag'];
        }
        if (isset($q['exceptions'])) {
            Problem::check(in_array($q['exceptions'],['exclude','only'],true),'Проверь фильтр исключительных операций.');
            $parts[] = ($q['exceptions']==='exclude'?'NOT ':'').self::EXCEPTIONAL;
        }
        $text=self::textFilter($q,$p);
        if ($text!=='') $parts[]=$text;
        foreach (['min'=>'>=','max'=>'<='] as $key=>$sign) {
            if (($q[$key]??'') !== '') {
                Problem::check(isset($p['asset']) && preg_match('/^\d{1,19}$/D', $q[$key])===1,
                    'Для фильтра по сумме выбери валюту.');
                $parts[] = "abs(minor::numeric) $sign :$key";
                $p[$key] = $q[$key];
            }
        }
        // Type belongs to the whole transaction. A fee can match a category without making the transfer an expense.
        if (isset($q['category'])) $parts[]="kind='expense'";
        if (isset($q['source'])) $parts[]="kind='income'";
        if (isset($q['type']) && !$openingsOnly) {
            if (in_array($q['type'],['transfer','exchange'],true)) {
                $parts[]='EXISTS(SELECT 1 FROM entries leg WHERE leg.op=entries.op AND leg.kind=:type)';
            } else {
                $parts[]='kind=:type';
                if ($q['type']==='expense') {
                    $parts[]="NOT EXISTS(SELECT 1 FROM entries leg WHERE leg.op=entries.op AND leg.kind IN ('transfer','exchange'))";
                }
            }
            $p['type']=$q['type'];
        }
        return [implode(' AND ', $parts),$p];
    }

    public function timeCounts(array $q): array
    {
        $counts=['recordedZone'=>[],'recordedOffset'=>[]];
        foreach (['recordedZone'=>TimeFilter::NAME,'recordedOffset'=>TimeFilter::OFFSET] as $field=>$expr) {
            $other=$q;
            unset($other[$field]);
            [$where,$params]=$this->filter($other);
            $archive=$field==='recordedZone'?",count(DISTINCT op) FILTER (WHERE zone='archive') AS archived":'';
            $rows=$this->db->fetchAllAssociative("SELECT $expr AS value,count(DISTINCT op) AS n $archive
                FROM entries WHERE $where GROUP BY 1 ORDER BY 1",$params);
            foreach ($rows as $row) {
                $value=$row['value'];
                if ($field==='recordedOffset') {
                    if (abs($value)>50400) continue;
                    $value=TimeFilter::offset((int)$value);
                }
                $counts[$field][]=['value'=>$value,'count'=>(int)$row['n']];
                if (!empty($row['archived'])) $counts[$field][]=['value'=>'archive','count'=>(int)$row['archived']];
            }
        }
        return $counts;
    }

    private static function page(array $q, int $size=self::PAGE): array
    {
        $offset = $q['offset']??0;
        Problem::check(is_int($offset) && $offset>=0 && $offset<=10000000);
        return [!empty($q['asc']) ? 'ASC' : 'DESC', ' LIMIT '.$size.' OFFSET '.$offset];
    }

    public function priceSnapshot(): string
    {
        return $this->db->fetchOne("SELECT revision||'/'||".Rates::today($this->db,$this->zone)." FROM rate_version");
    }

    // Price all matching lines in one query, without sending all IDs back as a page parameter.
    private function linePrices(array $q,string $where,array &$p,string $id): array
    {
        if (($q['target']??'')==='') return ['WITH ','',''];
        Rates::target($this->db,$q['target']);
        $p['target']=$q['target'];
        $rows="SELECT id,asset,minor,({$this->local()})::date AS day FROM entries WHERE $where";
        return [Rates::valued($this->db,$this->zone,$q['mode']??'historical',$rows).', ',
            ',trim_scale(price.converted)::text AS converted'," LEFT JOIN valued price ON price.id=$id"];
    }

    /** Same hits as the journal, but across every page. A merge also includes openings. */
    public function batchLines(array $filter, ?string $source, string $kind): \Generator
    {
        if ($source===null) {
            [$where,$params] = $this->filter($filter);
        } else {
            if ($kind==='folder') return;
            $where = match ($kind) {
                'category','source'=>'ref=?', 'tag'=>'?=ANY(tags)', 'account'=>'account=?', 'asset'=>'asset=?',
            };
            $params = [$source];
        }
        [$dir] = self::page($filter);
        [$with,$price,$join] = $this->linePrices($filter,$where,$params,'e.id');
        $sql = $with."selection AS (SELECT op,array_agg(id) hits,max(moment) last,max(id) tiebreak FROM entries WHERE $where GROUP BY op)
            SELECT {$this->fields()},e.id=ANY(hits) AS matched $price FROM selection s JOIN entries e USING(op) $join
            ORDER BY s.last $dir,s.tiebreak $dir,e.id";
        $lines = [];
        foreach ($this->db->iterateAssociative($sql,$params) as $row) {
            if ($lines && $lines[0]['op']!==$row['op']) {
                yield $lines;
                $lines = [];
            }
            self::decode($row);
            $lines[] = $row;
        }
        if ($lines) yield $lines;
    }

    /** Match all rules against one snapshot. Keep missing IDs for conflict reporting. */
    public function timeGroups(array $rules,int $lastId,?array $undo): \Generator
    {
        $parts=$params=$ids=[];
        foreach ($rules as $i=>$rule) {
            if (isset($rule['id'])) {
                $ids[]=['op'=>$rule['id'],'idx'=>$i];
                continue;
            }
            [$where,$values]=$this->filter($rule['filter']);
            $names=[];
            foreach ($values as $key=>$v) {
                $name='r'.$i.'_'.$key;
                $names[':'.$key]=':'.$name;
                $params[$name]=$v;
            }
            $params['lastId']=$lastId;
            $parts[]="SELECT op,$i AS idx,count(*) AS hits FROM entries WHERE id<=:lastId AND ".strtr($where,$names).' GROUP BY op';
        }
        if ($ids) {
            $params['direct']=json_encode($ids,JSON_THROW_ON_ERROR);
            $parts[]='SELECT op,idx,NULL::bigint AS hits FROM jsonb_to_recordset(CAST(:direct AS jsonb)) d(op text,idx int)';
        }
        if ($undo) {
            $selection="SELECT op,version AS edited,prior,NULL AS idx,NULL AS hits FROM history
                WHERE version>:since AND version<:until AND action='edit'";
            $params=['since'=>$undo['since'],'until'=>$undo['until']];
        } else {
            $selection='SELECT op,NULL AS edited,NULL AS prior,CASE WHEN count(*)=1 THEN min(idx) END AS idx,max(hits) AS hits
                FROM ('.implode(' UNION ALL ',$parts).') matches GROUP BY op';
        }
        $sql="WITH selected AS ($selection)
            SELECT s.op AS selected_op,s.idx,s.hits,s.edited,
                CASE WHEN e.id=min(e.id) OVER (PARTITION BY s.op) THEN s.prior END AS prior,
                coalesce((SELECT max(version) FROM history h WHERE h.op=s.op),0) AS version,{$this->fields()}
            FROM selected s LEFT JOIN entries e ON e.op=s.op
            ORDER BY max(e.moment) OVER (PARTITION BY s.op) DESC,s.op,e.id";
        $group=null;
        foreach ($this->db->iterateAssociative($sql,$params) as $row) {
            if (!$group || $group['id']!==$row['selected_op']) {
                if ($group) yield $group;
                $group=['id'=>$row['selected_op'],'version'=>(string)$row['version'],'idx'=>$row['idx'],
                    'hits'=>$row['hits'],'edited'=>$row['edited'],'prior'=>$row['prior'],'lines'=>[]];
            }
            if ($row['id']===null) continue;
            unset($row['selected_op'],$row['idx'],$row['hits'],$row['edited'],$row['prior'],$row['version']);
            self::decode($row);
            $group['lines'][]=$row;
        }
        if ($group) yield $group;
    }

    // Limit the window to the page's time span for each account and asset. Include every
    // earlier movement in the opening amount, even when the journal filter hides it.
    // Materialize both sums so nested loops cannot recompute them for each entry.
    private const JOURNAL_BALANCES = <<<'SQL'
        , bounds AS (
            SELECT account,asset,min(moment) AS first_at,max(moment) AS last_at
            FROM entries JOIN page USING(op) GROUP BY account,asset
        ), initial AS MATERIALIZED (
            SELECT account,asset,sum(minor) AS opening
            FROM entries JOIN bounds USING(account,asset)
            WHERE kind='opening' OR moment<first_at GROUP BY account,asset
        ), balances AS MATERIALIZED (
            SELECT id,(coalesce(opening,0)+sum(minor) OVER(
                PARTITION BY account,asset ORDER BY moment,id ROWS UNBOUNDED PRECEDING))::text AS running
            FROM entries JOIN bounds USING(account,asset) LEFT JOIN initial USING(account,asset)
            WHERE kind<>'opening' AND moment BETWEEN first_at AND last_at
        )
        SQL;

    public function journal(array $q, int $size=self::PAGE): array
    {
        [$where,$p] = $this->filter($q);
        [$dir,$limit] = self::page($q,$size);
        $with=$join=$amount='';
        if (($q['running']??false)===true) {
            $with=self::JOURNAL_BALANCES;
            $join='JOIN balances b ON b.id=e.id';
            // A split purchase or a fee in the same currency has just one final balance.
            $amount=',first_value(b.running) OVER (PARTITION BY e.op,e.account,e.asset ORDER BY e.moment DESC,e.id DESC) AS running';
        }
        // Filter movements first. Fetch all sides of each matched operation exactly once.
        $sql = "WITH page AS (
              SELECT op, array_agg(id) AS hits, max(moment) AS last, max(id) AS tiebreak, count(*) OVER() AS total
              FROM entries WHERE $where GROUP BY op ORDER BY last $dir,tiebreak $dir $limit) $with
            SELECT {$this->fields()}, e.id=ANY(hits) AS matched, total $amount
            FROM page JOIN entries e ON e.op=page.op $join ORDER BY last $dir,tiebreak $dir,e.id";
        $ops = [];
        $total = 0;
        foreach ($this->db->iterateAssociative($sql,$p) as $row) {
            $total = (int)$row['total'];
            unset($row['total']);
            self::decode($row);
            $ops[$row['op']][] = $row;
        }
        $sums="SELECT kind,asset,sum(minor)::text minor,
            sum(greatest(-minor,0))::text outgoing,sum(greatest(minor,0))::text incoming";
        if (($q['target']??'')!=='') {
            Rates::target($this->db,$q['target']);
            $p['target']=$q['target'];
            $ids=[];
            foreach ($ops as $lines) foreach ($lines as $line) if ($line['matched']) $ids[]=$line['id'];
            $p['page']='{'.implode(',',$ids).'}';
            $rows="SELECT id,kind,asset,minor,({$this->local()})::date AS day FROM entries WHERE $where";
            $sql=Rates::valued($this->db,$this->zone,$q['mode']??'historical',$rows).$sums.",
                CASE WHEN count(converted)=count(*) THEN trim_scale(sum(converted))::text END AS converted,
                json_object_agg(id,trim_scale(converted)::text) FILTER(WHERE id=ANY(CAST(:page AS bigint[]))) AS detail
                FROM valued GROUP BY kind,asset";
            $totals=$this->db->fetchAllAssociative($sql,$p);
            $prices=[];
            foreach ($totals as &$t) {
                if ($t['detail']) $prices+=json_decode($t['detail'],true,flags:JSON_THROW_ON_ERROR);
                unset($t['detail']);
            }
            foreach ($ops as &$lines) foreach ($lines as &$line) {
                if ($line['matched']) $line['converted']=$prices[$line['id']]??null;
            }
        } else {
            $totals=$this->db->fetchAllAssociative("$sums FROM entries WHERE $where GROUP BY kind,asset",$p);
        }
        $counts=(new OperationLinks($this->db,$this->zone))->counts(array_keys($ops));
        foreach ($counts as $op=>$count) foreach ($ops[$op] as &$item) $item['relatedCount']=(int)$count;
        $data = ['ops'=>array_values($ops), 'total'=>$total,'totals'=>$totals];
        if (!empty($q['timeDetails'])) $data['timeCounts']=$this->timeCounts($q);
        if (($q['target']??'')!=='') $data['snapshot']=$this->priceSnapshot();
        if (!empty($q['nearby']) && !$ops) {
            foreach (['earlier'=>['<','DESC','first'],'later'=>['>=','ASC','stop']] as $key=>[$sign,$order,$param]) {
                $data[$key] = $this->db->fetchOne("SELECT ({$this->local()})::date FROM entries
                    WHERE moment $sign ? AND kind<>'opening' ORDER BY moment $order LIMIT 1", [$p[$param]]) ?: null;
            }
            if ($data['earlier'] && ($q['recent']??false)===true) {
                $day=$data['earlier'];
                $data['recent']=$this->journal(['from'=>$day,'to'=>$day],6)['ops'];
            }
        }
        return $data;
    }

    public function summary(array $q): array
    {
        [$where,$p] = $this->filter($q);
        return $this->db->fetchAllAssociative("SELECT asset,sum(greatest(minor,0))::text AS income,
            sum(greatest(-minor::numeric,0))::text AS expense,sum(minor)::text AS net
            FROM entries WHERE $where AND kind IN ('expense','income') GROUP BY asset ORDER BY asset",$p);
    }

    /** Seek by the last matching group, never by a single movement of a multi-line operation. */
    public function transactions(array $q, int $limit, ?array $before): array
    {
        $openings = ($q['type']??'')==='opening';
        [$where,$p] = $this->filter($q,$openings);
        $having = '';
        if ($before) {
            $having = 'HAVING (max(moment),max(id)) < (to_timestamp(:stamp),:entry)';
            [$p['stamp'],$p['entry']] = $before;
        }
        $sql = "WITH page AS (
                SELECT op,array_agg(id) AS hits,max(moment) AS last,max(id) AS tiebreak
                FROM entries WHERE $where GROUP BY op $having ORDER BY last DESC,tiebreak DESC LIMIT $limit)
            SELECT {$this->fields()},e.id=ANY(hits) AS matched,extract(epoch FROM last)::bigint AS stamp,tiebreak,
                (SELECT coalesce(max(version),0)::text FROM history WHERE op=page.op) AS version
            FROM page JOIN entries e ON e.op=page.op ORDER BY last DESC,tiebreak DESC,e.id";
        $ops = [];
        foreach ($this->db->iterateAssociative($sql,$p) as $row) {
            $op = $row['op'];
            $ops[$op] ??= ['op'=>$op,'version'=>$row['version'],'position'=>$row['stamp'].'.'.$row['tiebreak']];
            self::decode($row);
            $ops[$op]['lines'][] = $row;
        }
        $related=(new OperationLinks($this->db,$this->zone))->related(array_keys($ops));
        $external=ExternalLinks::read($this->db,array_keys($ops));
        foreach ($ops as $key=>&$operation) {
            $operation['related']=$related[$key]??[];
            $operation['externalLinks']=$external[$key]??[];
        }
        return array_values($ops);
    }

    public function statement(array $q, int $size=self::PAGE, bool $preview=false): array
    {
        [$lines,$totals,$where,$p]=$this->statementQuery($q,$size);
        $rows=iterator_to_array($lines,false);
        $total=(int)($rows[0]['total']??0);
        $counts=(new OperationLinks($this->db,$this->zone))->counts(array_unique(array_column($rows,'op')));
        foreach ($rows as &$r) {
            unset($r['total']);
            if (isset($counts[$r['op']])) $r['relatedCount']=(int)$counts[$r['op']];
        }
        $result=['total'=>$total,'totals'=>$totals];
        if (($q['target']??'')!=='') {
            $result['valuation']=$this->statementValue($q,$totals,$rows,$where,$p);
        }
        if ($preview) $result['otherLines']=$this->otherLines($rows);
        return $result+['rows'=>$rows];
    }

    /** Web preview only. Complete small operations first and never send a partial group. */
    private function otherLines(array $rows): object
    {
        if (!$rows) return (object)[];
        $sql = "SELECT missing.op AS parent, {$this->fields()} FROM (
            SELECT op, array_agg(id) AS ids, sum(count(*)) OVER (ORDER BY count(*),op) AS needed
            FROM entries WHERE op IN (?) AND id NOT IN (?) GROUP BY op
        ) missing LEFT JOIN entries e ON missing.needed<=? AND e.id=ANY(missing.ids)";
        $result=[];
        foreach ($this->db->iterateAssociative($sql,
            [array_unique(array_column($rows,'op')),array_column($rows,'id'),self::PAGE*3],
            [ArrayParameterType::STRING,ArrayParameterType::STRING,ParameterType::INTEGER]) as $row) {
            $op=$row['parent'];
            if ($row['id']===null) {
                $result[$op]=null;
                continue;
            }
            unset($row['parent']);
            self::decode($row);
            $result[$op][]=$row;
        }
        return (object)$result;
    }

    /** One journal operation or one statement movement per group, across all pages. */
    public function exportRows(array $q,bool $statement): \Generator
    {
        if (!$statement) {
            yield from $this->batchLines($q,null,'');
            return;
        }
        [$lines]=$this->statementQuery($q,null);
        foreach ($lines as $line) yield [$line];
    }

    private function statementQuery(array $q, ?int $size): array
    {
        Problem::check(($q['account']??'')!=='','Выбери счёт для выписки.');
        Problem::check((bool)$this->db->fetchOne(
            "SELECT 1 FROM objects WHERE id=? AND kind='account'", [$q['account']]), 'Счёт не найден.',404);
        [$where,$p] = $this->filter(array_intersect_key($q,array_flip(['from','to','account','asset','after','since'])));
        [$dir,$limit] = self::page($q,$size??self::PAGE);
        if ($size===null) $limit='';
        $asset = isset($p['asset']) ? 'AND asset=:asset' : '';
        // An opening precedes every period, including one entirely before the first payment.
        $totals = $this->db->fetchAllAssociative("WITH amounts AS (
            SELECT asset,minor,kind<>'opening' AND moment>=:first AS movement
            FROM entries WHERE account=:account $asset AND (kind='opening' OR moment<:stop))
            SELECT asset,
            sum(CASE WHEN movement THEN 0 ELSE minor END)::text initial,
            sum(CASE WHEN movement THEN greatest(minor,0) ELSE 0 END)::text incoming,
            sum(CASE WHEN movement THEN greatest(-minor,0) ELSE 0 END)::text outgoing,
            sum(minor)::text closing
            FROM amounts GROUP BY asset
            HAVING sum(minor)<>0 OR bool_or(movement) ORDER BY asset", $p);
        $initial = array_column($totals,'initial','asset');
        $text=self::textFilter($q,$p,statement:true);
        $match=$text==='' ? '' : "WHERE $text";
        // Apply text search after the window. A hidden payment still affects the running balance.
        [$with,$price,$join] = $size===null ? $this->linePrices($q,$where,$p,'s.id::bigint') : ['WITH ','',''];
        $extra = $size===null ? ",e.kind='expense' AND EXISTS (SELECT 1 FROM entries pair
            WHERE pair.op=e.op AND pair.kind IN ('transfer','exchange')) AS fee" : '';
        $rows = $this->db->iterateAssociative($with."s AS (SELECT {$this->fields()},moment AS at_stamp,
            sum(minor) OVER(PARTITION BY asset ORDER BY moment,id ROWS UNBOUNDED PRECEDING)::text AS delta,
            (SELECT peer.account FROM entries peer WHERE e.kind='transfer' AND peer.op=e.op AND peer.kind='transfer' AND peer.id<>e.id LIMIT 1) peer $extra
            FROM entries e WHERE $where)
            SELECT s.*,count(*) OVER() AS total $price FROM s $join $match ORDER BY at_stamp $dir,s.id::bigint $dir $limit", $p);
        return [self::runningBalances($rows,$initial),$totals,$where,$p];
    }

    private static function runningBalances(iterable $rows,array $initial): \Generator
    {
        foreach ($rows as $r) {
            $r['running'] = bcadd($initial[$r['asset']], $r['delta'], 0);
            self::decode($r);
            unset($r['at_stamp'],$r['delta']);
            yield $r;
        }
    }

    // Value the boundaries independently. A text search and paging affect only the requested detail lines.
    private function statementValue(array $q,array $totals,array &$page,string $where,array $p): array
    {
        $db=$this->db;
        $mode=$q['mode']??'historical';
        Rates::target($db,$q['target']);
        $start=isset($q['after']) || isset($q['since']) ? Clock::cutoff($q['after']??$q['since'])->setTimezone(Clock::zone($this->zone))->format('Y-m-d')
            : Clock::day($q['from'])->modify('-1 day')->format('Y-m-d');
        $bounds=[];
        foreach ($totals as $t) {
            foreach (['initial'=>$start,'closing'=>$q['to']] as $part=>$day) {
                if ($t[$part]!=='0') $bounds[]=[$part,$day,$t['asset'],$t[$part]];
            }
        }
        $rows=<<<SQL
            SELECT id,CASE WHEN minor>0 THEN 'incoming' ELSE 'outgoing' END AS part,
                ({$this->local()})::date AS day,asset,minor FROM entries WHERE $where
            UNION ALL SELECT NULL,j->>0,(j->>1)::date,j->>2,(j->>3)::numeric
            FROM jsonb_array_elements(CAST(:bounds AS jsonb)) j
            SQL;
        $sql=Rates::valued($db,$this->zone,$mode,$rows).<<<'SQL'
            SELECT part, trim_scale(sum(converted))::text AS minor,
                bool_or(converted IS NULL) missing,
                json_object_agg(id,trim_scale(converted)::text)
                    FILTER (WHERE id=ANY(CAST(:page AS bigint[]))) AS detail
            FROM valued GROUP BY part
            SQL;
        unset($p['txt'],$p['canonical']);
        $p+=['bounds'=>json_encode($bounds,JSON_THROW_ON_ERROR),'page'=>'{'.implode(',',array_column($page,'id')).'}',
            'target'=>$q['target']];
        $result=['asset'=>$q['target'],'mode'=>$mode,'initial'=>'0','incoming'=>'0','outgoing'=>'0','closing'=>'0'];
        $lines=[];
        foreach ($db->iterateAssociative($sql,$p) as $row) {
            $result[$row['part']]=$row['missing']?null:($row['part']==='outgoing'?bcsub('0',$row['minor'],0):$row['minor']);
            if ($row['detail']) $lines+=json_decode($row['detail'],true,flags:JSON_THROW_ON_ERROR);
        }
        foreach ($page as &$r) $r['converted']=$lines[$r['id']]??null;
        $result['difference']=in_array(null,$result,true)?null:
            bcsub(bcsub($result['closing'],$result['initial'],0),bcsub($result['incoming'],$result['outgoing'],0),0);
        $result['snapshot']=$this->priceSnapshot();
        return $result;
    }

    // Export and screen share the same grouping, conversion and treatment of neutral transfers.
    public function reportRows(array $q, bool $separate=false): iterable
    {
        // The screen also needs excluded amounts, valued once with the same rates as the visible rows.
        if ($separate) unset($q['exceptions']);
        [$where,$p] = $this->filter($q);
        $step = ['day'=>10, 'month'=>7, 'year'=>4][$q['step']??'month']??7;
        return Rates::reportRows($this->db,$where,$p,$this->zone,$step,$q['target'],$q['mode']??'historical',
            $separate ? self::EXCEPTIONAL : 'false');
    }

    public function report(array $q): array
    {
        // An open 0.1.0 tab supplies only asset and labels the result in that currency.
        $asset=$q['asset']??'';
        $q['target']??=$asset!=='' ? $asset : $this->db->fetchOne('SELECT id FROM assets WHERE main');
        $mode=$q['mode']??'historical';
        $groups=$missing=$excluded=[];
        $trade=false;
        foreach ($this->reportRows($q,($q['exceptions']??null)==='exclude') as $row) {
            if ($row['exceptional']) {
                $kind=$row['kind'];
                $excluded+=[$kind=>'0'];
                $excluded[$kind]=$row['missing']!==null || $excluded[$kind]===null ? null : bcadd($excluded[$kind],$row['minor'],0);
                continue;
            }
            unset($row['exceptional']);
            if ($row['missing']!==null) {
                $id=$row['missing'];
                $m=$missing[$id]??$row;
                $missing[$id]=['asset'=>$id,'n'=>($missing[$id]['n']??0)+$row['n'],
                    'first'=>min($m['first'],$row['first']),'last'=>max($m['last'],$row['last'])];
                continue;
            }
            $trade=$trade||$row['trade'];
            unset($row['trade'],$row['missing'],$row['first'],$row['last']);
            $groups[]=$row;
        }
        $result=['groups'=>$groups,'missing'=>array_values($missing),'trade'=>$trade,'target'=>$q['target'],'mode'=>$mode];
        if ($excluded) $result['excluded']=$excluded;
        if (!empty($q['tree'])) $result['tree']=$this->tree($result['groups'],$q['ref']??'');
        return $result;
    }

    private function tree(array $groups,string $root): array
    {
        $parents=$this->db->fetchAllKeyValue("SELECT id,parent FROM objects WHERE kind IN ('category','source')");
        $tree=[];
        foreach ($groups as $row) {
            $ref=$row['ref'];
            if ($ref===null || !in_array($row['kind'],['expense','income'],true)) continue;
            $id=$ref;
            $seen=[];
            do {
                Problem::check(!isset($seen[$id]),'Проверь вложенность статей.');
                $seen[$id]=true;
                $parent=$id===$root?null:($parents[$id]??null);
                $tree[$id]??=['ref'=>$id,'parent'=>$parent,'kind'=>$row['kind'],'minor'=>'0','direct'=>null,'n'=>0];
                $tree[$id]['minor']=bcadd($tree[$id]['minor'],$row['minor'],0);
                $tree[$id]['n']+=$row['n'];
                if ($id===$ref) $tree[$id]['direct']=bcadd($tree[$id]['direct']??'0',$row['minor'],0);
                $id=$parent;
            } while ($id!==null);
        }
        return array_values($tree);
    }

    public function history(array $q): array
    {
        $op = $q['op']??null;
        $timeEdit="action='bulk' AND op LIKE 'time-%' AND fingerprint<>''";
        $where=$op!==null?'WHERE op=?':(!empty($q['timeOnly'])?"WHERE $timeEdit":'');
        if (isset($q['change']) && $op===null) {
            Problem::check(is_int($q['change']) && $q['change']>0);
            $position=$this->db->fetchOne("SELECT count(*) FILTER (WHERE version>?) FROM history $where
                HAVING bool_or(version=?)",[$q['change'],$q['change']]);
            Problem::check($position!==false,'Правка недоступна.',404);
            $q['offset']=intdiv((int)$position,self::PAGE)*self::PAGE;
        }
        [, $limit] = self::page($q);
        $rows = $this->db->fetchAllAssociative("SELECT op,version,action,actor,changed,reason,
            $timeEdit AS \"timeEdit\",
            CASE WHEN action='asset' THEN prior-'prices' ELSE prior END prior,
            CASE WHEN action='asset' THEN result-'prices' ELSE result END result,
            count(*) OVER() AS total FROM history $where ORDER BY version DESC $limit", $op!==null ? [$op] : []);
        foreach ($rows as &$r) {
            $r['prior'] = json_decode($r['prior']??'null');
            $r['result'] = json_decode($r['result']??'null');
        }
        return ['changes'=>$rows,'changeCount'=>(int)($rows[0]['total']??0)]+(isset($position)?['offset'=>$q['offset']]:[]);
    }
}

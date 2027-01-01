<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class Receipts
{
    public const PENDING_COUNT = 'SELECT count(*) FROM receipts WHERE NOT completed';

    public function __construct(private Connection $db, private string $zone, private string $member, private string $actor) {}

    private function ledger(string $zone): ReceiptLedger
    {
        return new ReceiptLedger($this->db,$zone,$this->member,$this->actor);
    }

    public function count(): int
    {
        return (int)$this->db->fetchOne(self::PENDING_COUNT);
    }

    public function atCutoff(string $account, string $through): array
    {
        Clock::cutoff($through);
        return $this->db->fetchAllAssociative("SELECT r.id, r.data->>'seller' AS seller, max(e.moment) AS moment,
            count(*) OVER () AS total FROM receipts r JOIN entries e ON e.op=r.op
            WHERE NOT r.completed AND e.account=? AND e.moment<=?
            GROUP BY r.book,r.id ORDER BY moment DESC,r.id LIMIT 5",[$account,$through]);
    }

    private static function closed(array $data, ?string $through): bool
    {
        if (!$through) return false;
        try {
            [,$moment] = Clock::at($data['when']??'',$data['zone'],null,$data['fold']??null);
            return strtotime($moment)<=strtotime($through);
        } catch (Problem) {
            return false; // An unfinished draft may have no date yet.
        }
    }

    /** Older workers stored a mixed payment warning even when only one amount was nonzero. */
    private static function reviewPayments(array $payments, string &$issue): array
    {
        $active = ReceiptLedger::activePayments($payments);
        if ($issue===ReceiptLedger::MULTIPLE_PAYMENTS && count($active)<=1) $issue = '';
        return $active;
    }

    public function listing(array $p): array
    {
        $filter = !empty($p['completed']) ? 'completed' : 'NOT completed';
        if (!empty($p['mine'])) $filter .= " AND buyer=current_setting('drengi.member')";
        $offset = $p['offset']??0;
        Problem::check(is_int($offset) && $offset>=0);
        $rows = $this->db->fetchAllAssociative("SELECT id,created,buyer,op,completed,revision,
            CASE WHEN NOT completed AND op IS NOT NULL AND EXISTS(
                SELECT FROM entries e JOIN objects a ON a.id=e.account WHERE e.op=r.op AND e.moment<=a.through
            ) THEN 'Период закрыт сверкой счёта.' ELSE issue END AS issue,
            CASE WHEN issue=? THEN data->'payments' END AS payments,
            CASE WHEN NOT completed AND op IS NULL THEN
                (SELECT through FROM objects WHERE id=r.data->>'account') END AS through,
            data->>'zone' AS zone,(data->>'fold')::integer AS fold,
            due IS NOT NULL AS pending, data->>'seller' AS seller, data->>'when' AS \"when\",
            data->>'currency' AS currency, data->>'total' AS total,data->>'account' AS account,
            jsonb_array_length(data->'items') AS items, data->>'ai'='true' AS ai,
            CASE WHEN op IS NOT NULL THEN EXISTS(SELECT FROM entries e WHERE e.op=r.op) END AS posted
            FROM receipts r WHERE $filter ORDER BY created DESC,id LIMIT 51 OFFSET ?",[ReceiptLedger::MULTIPLE_PAYMENTS,$offset]);
        foreach ($rows as &$row) {
            if ($row['payments']!==null) {
                self::reviewPayments(json_decode($row['payments'],true,48,JSON_THROW_ON_ERROR),$row['issue']);
            }
            if (self::closed($row,$row['through'])) $row['issue'] = 'Период закрыт сверкой счёта.';
            unset($row['through'],$row['zone'],$row['fold'],$row['payments']);
        }
        return ['rows'=>array_slice($rows,0,50),'more'=>count($rows)>50,'count'=>$this->count()];
    }

    private function row(string $id): array
    {
        Problem::check(preg_match(Editor::REQUEST_ID,$id)===1,'Проверь чек.');
        $row = $this->db->fetchAssociative('SELECT id,created,buyer,source,fiscal,op,op_version,revision,
            completed,issue,data,evidence IS NOT NULL AS evidence,due IS NOT NULL AS pending FROM receipts WHERE id=?',[$id]);
        Problem::check((bool)$row,'Чек удалён или отсутствует.',404);
        $row['data'] = json_decode($row['data'],true,48,JSON_THROW_ON_ERROR)
            + ['when'=>'','currency'=>'','asset'=>'','account'=>'','total'=>''];
        return $row;
    }

    /** Rebuild the printed view from the saved response, without another network request. */
    public function fiscal(string $id): array
    {
        $row = $this->row($id);
        $qr = ReceiptFormat::recognize($row['data']['qr']??$row['source']);
        Problem::check($row['evidence'] && $qr && $qr['fiscal']===$row['fiscal'],'Нет исходного фискального ответа.',404);
        $raw = $this->db->fetchOne('SELECT evidence FROM receipts WHERE id=?',[$id]);
        $document = $qr['format']::document($qr,json_decode($raw,true,512,JSON_THROW_ON_ERROR),true);
        ReceiptDocument::check($document+['zone'=>$row['data']['zone']]);
        return ['document'=>array_intersect_key($document,array_flip(['seller','currency','total','payments','items']))
            + ['instant'=>$qr['instant']]];
    }

    public function show(string $id): array
    {
        $row = $this->row($id);
        $row['files'] = (new ReceiptFiles($this->db))->listing($id);
        $data = &$row['data'];
        if (isset($data['payments'])) $data['payments'] = self::reviewPayments($data['payments'],$row['issue']);
        $ledger = $this->ledger($data['zone']);
        $matches = [];
        $original = null;
        if (!$row['completed']) {
            if (empty($data['draft'])) $ledger->suggest($data);
            if ($row['op']) {
                try {
                    $original = $ledger->original($row['op']);
                    if ($original['version']!==$row['op_version']) $row['issue'] = 'Проверь новую версию привязанного расхода.';
                    (new PostingRules($this->db,$data['zone']))->check([$original],[]);
                } catch (Problem $e) {
                    $row['issue'] = $e->getMessage();
                }
            } else {
                $matches = $ledger->matches($data);
                $through = $this->db->fetchOne('SELECT through FROM objects WHERE id=?',[$data['account']??'']);
                if (self::closed($data,$through?:null)) {
                    $row['issue'] = 'Период закрыт. Сними сверку счёта, внеси чек и верни сверку либо удали чек.';
                }
            }
        }
        return ['receipt'=>$row,'matches'=>$matches,'original'=>$original,'count'=>$this->count()];
    }

    private function link(string $id, array &$data, string $op, ?int $version): array
    {
        Problem::check(!$this->db->fetchOne('SELECT 1 FROM receipts WHERE op=? AND id<>?',[$op,$id]),
            'К расходу уже прикреплён другой чек.',409);
        $old = $this->ledger($data['zone'])->original($op);
        Problem::check($version===$old['version'],'Расход изменился. Открой его заново.',409);
        foreach (['account','asset','when','debit'] as $key) $data[$key] = $old[$key];
        unset($data['fold'],$data['estimated']);
        if (empty($data['currency'])) $data['currency'] = $old['currency'];
        if (($data['total']??'')==='' && $data['currency']===$old['currency']) $data['total'] = $old['debit'];
        return $old;
    }

    public function add(array $p, array $files=[], string $fallback=''): array
    {
        $queued = $this->enqueue($p,ReceiptFiles::prepare($files),$fallback);
        return $this->show($queued['id'])+['duplicate'=>$queued['duplicate']];
    }

    /** Accept only ReceiptFiles::prepare output. API writers need no access to the review screen. */
    public function enqueue(array $p, array $files, string $fallback=''): array
    {
        $id = $p['request']??'';
        $source = $p['source']??'';
        $op = $p['op']??null;
        Problem::check(is_string($id) && preg_match(Editor::REQUEST_ID,$id) && is_string($source)
            && mb_strlen($source)<=32000 && (trim($source)!=='' || $files) && !str_contains($source,"\0")
            && ($op===null || is_string($op)),'Пришли текст чека или ссылку из QR-кода.');
        $source = trim($source);
        $purchase = $p['purchase']??null;
        if ($purchase!==null) {
            Problem::check(!$op && is_array($purchase) && ($purchase['line']['kind']??'')==='expense',
                'С чеком можно внести один расход.');
        }
        $digest = $files ? hash('sha256',implode('',array_column($files,'checksum'))) : null;
        $qr = ReceiptFormat::recognize($source);
        $fiscal = $qr['fiscal']??null;
        $upload = hash('sha256',json_encode([$source,$digest,$purchase,$op,$p['version']??null,$p['account']??'',$p['asset']??''],JSON_THROW_ON_ERROR));
        $known = $this->db->fetchAssociative("SELECT id,op,data->>'upload' AS upload FROM receipts
            WHERE id=? OR fiscal=? OR digest=? ORDER BY id=? DESC LIMIT 1",[$id,$fiscal,$digest,$id]);
        if ($known) {
            Problem::check(!$purchase || $id===$known['id'],'Этот чек уже есть. Проверь покупку в «Чеках». Повторного списания не было.',409);
            Problem::check($known['id']!==$id || $upload===$known['upload'],
                'Идентификатор загрузки уже использован.',409);
            Problem::check(!$op || $known['op']===$op,'Этот чек уже есть в бюджете. Проверь привязку.',409);
            return ['id'=>$known['id'],'duplicate'=>true];
        }

        ResourcePolicy::installed()?->writable($this->db);
        $data = ['upload'=>$upload,'zone'=>$this->zone,'account'=>$p['account']??'','asset'=>$p['asset']??'',
            'fallback'=>$fallback,'items'=>[],'currency'=>$qr['currency']??'','total'=>$qr['total']??'']
            + ReceiptDocument::time($qr['instant']??'now',$this->zone);
        $buyer = $this->member;
        $version = null;
        if ($purchase) {
            $saved = (new Editor($this->db,$this->zone,$this->member,$this->actor))->run('save',[
                'request'=>$id,'lines'=>[$purchase['line']],'related'=>$purchase['related']??[],
                'externalLinks'=>$purchase['externalLinks']??[],'once'=>($purchase['once']??false)===true,
            ]);
            $op = $saved['op'];
            $p['version'] = $saved['version'];
        }
        if ($op!==null) {
            $old = $this->link($id,$data,$op,$p['version']??null);
            $buyer = $old['author']??$this->member;
            $version = $old['version'];
        }
        ReceiptDocument::check($data);
        $this->db->executeStatement('INSERT INTO receipts(id,buyer,source,fiscal,digest,op,op_version,data,due,queued_by)
            VALUES(?,?,?,?,?,?,?,?,now(),?)',[$id,$buyer,$source,$fiscal,$digest,$op,$version,json_encode($data,JSON_THROW_ON_ERROR),$this->member]);
        (new ReceiptFiles($this->db))->save($id,$files);
        return ['id'=>$id,'duplicate'=>false];
    }

    public function rule(array $p): array
    {
        $data = ['zone'=>$this->zone,'seller'=>$p['seller']??'','issuer'=>$p['issuer']??'',
            'items'=>[['name'=>$p['name']??'','unit'=>$p['unit']??'']]];
        ReceiptDocument::check($data);
        $this->ledger($this->zone)->suggest($data);
        return ['ref'=>$data['items'][0]['ref']??null,'template'=>$data['items'][0]['template']??null];
    }

    public function preview(array $data): array
    {
        ReceiptDocument::check($data);
        $ledger = $this->ledger($data['zone']);
        return $ledger->allocation($data)+['matches'=>$ledger->matches($data)];
    }

    public function change(array $p): array
    {
        $id = $p['id']??'';
        $row = $this->row($id);
        $action = $p['action']??'';
        if ($action==='confirm') {
            $confirmation = hash('sha256',json_encode([$this->member,$p['version']??null,$p['data']??null],JSON_THROW_ON_ERROR));
            if ($row['completed'] && ($row['data']['confirmation']??null)===$confirmation) return $this->show($id);
        }
        ResourcePolicy::installed()?->writable($this->db);
        Problem::check($row['revision']===($p['version']??null),'Чек уже изменился. Обнови данные перед сохранением.',409);
        if ($action==='delete') {
            (new ReceiptFiles($this->db))->remove($id);
            $this->db->executeStatement('DELETE FROM receipts WHERE id=?',[$id]);
            return ['deleted'=>true,'count'=>$this->count()];
        }
        Problem::check(!$row['completed'],'Чек уже разобран.',409);
        $data = $row['data'];
        $done = false;
        if ($action==='retry') {
            // Only a new purchase can debit an account. Always use its buyer's preferences and rights.
            $this->db->executeStatement("UPDATE receipts SET due=now(),queued_by=?,attempts=0,lease=NULL,issue='',revision=revision+1
                WHERE id=?",[$row['op'] ? $this->member : $row['buyer'],$id]);
            return $this->show($id);
        }
        Problem::check(empty($data['duplicate']),'Этот чек уже есть в бюджете. Открой первую копию.',409);
        if ($action==='link') {
            $op = $p['op']??'';
            Problem::check(!$row['op'] || $row['op']===$op,'У чека уже есть расход.');
            if (isset($p['data'])) {
                $data = ReceiptDocument::edit($data,$p['data']);
                $data['draft'] = true;
            }
            $old = $this->link($id,$data,$op,$p['opVersion']??null);
            $row['op'] = $op;
            $row['buyer'] = $old['author']??$this->member;
            $row['op_version'] = $old['version'];
        } else {
            Problem::check(in_array($action,['draft','confirm'],true) && is_array($p['data']??null));
            $data = ReceiptDocument::edit($data,$p['data']);
            $data['draft'] = $action==='draft';
            if ($action==='confirm') {
                $result = $this->ledger($data['zone'])->confirm($row,$data,($p['different']??false)===true);
                $data['confirmation'] = $confirmation;
                $row['op'] = $result['op']??null;
                $row['op_version'] = $result['version']??null;
                $done = true;
            }
        }
        $this->db->executeStatement("UPDATE receipts SET data=?,op=?,op_version=?,buyer=?,completed=?,revision=revision+1,
            due=NULL,lease=NULL,issue='' WHERE id=?",
            [json_encode($data,JSON_THROW_ON_ERROR),$row['op'],$row['op_version'],$row['buyer'],(int)$done,$id]);
        return $this->show($id);
    }
}

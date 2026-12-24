<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class ReceiptWorker
{
    public function __construct(private Connection $db, private ?\Closure $fetch=null) {}

    public function run(): int
    {
        while (true) {
            if (!$this->process()) sleep(2);
        }
    }

    private function inside(array $job, callable $action): mixed
    {
        return Database::inBook($this->db,$job['book'],$action,true,$job['buyer']);
    }

    private function member(): ?array
    {
        $row = $this->db->fetchAssociative("SELECT o.name,m.preferences,m.access_id FROM book_members m
            JOIN objects o ON o.id=m.member AND o.kind='author' WHERE m.active AND m.member=current_setting('drengi.member')");
        if (!$row) return null;
        $row['preferences'] = json_decode($row['preferences'],true,16,JSON_THROW_ON_ERROR);
        return $row;
    }

    public function process(): bool
    {
        $job = $this->db->fetchAssociative('SELECT * FROM next_receipt');
        if (!$job) return false;
        $id = $job['id'];
        $task = $this->inside($job,function () use ($id) {
            $task = $this->db->fetchAssociative("UPDATE receipts SET lease=gen_random_uuid(),
                due=now()+interval '5 minutes',attempts=attempts+1
                WHERE id=? AND due<=now() AND NOT completed AND buyer=current_setting('drengi.member')
                RETURNING lease,source,data,attempts,op",[$id]);
            if (!$task) return null;
            $task['member'] = $this->member();
            $task['data'] = json_decode($task['data'],true,48,JSON_THROW_ON_ERROR);
            return $task;
        });
        if (!$task) return true;
        try {
            Problem::check($task['member']!==null,'Доступ покупателя изменился. Проверь чек вручную.');
            // Never keep a book transaction open during network calls.
            [$data,$evidence,$issue] = $this->read($task);
            $this->inside($job,function () use ($id,$job,$task,$data,$evidence,$issue) {
                $row = $this->db->fetchAssociative('SELECT op,op_version FROM receipts WHERE id=? AND lease=?',[$id,$task['lease']]);
                if (!$row) return; // A user edited, retried or deleted the receipt, or another worker took over.
                $member = $this->member();
                Problem::check($member && $member['access_id']===$task['member']['access_id'],
                    'Доступ покупателя изменился. Проверь чек вручную.');
                $ledger = new ReceiptLedger($this->db,$data['zone'],$job['buyer'],$member['name']);
                $ledger->defaults($data,$member['preferences']);
                ReceiptDocument::check($data);
                try {
                    if ($row['op']) {
                        $old = $ledger->original($row['op']);
                        Problem::check($old['version']===$row['op_version'],'Расход изменился. Проверь новую версию.');
                        (new PostingRules($this->db,$data['zone']))->check([$old],[]);
                        if ($old['currency']===($data['currency']??'') && ($data['total']??'')!=='') {
                            Problem::check(ReceiptAmounts::decimal($data['total'])===$old['debit'],'Итог чека не совпадает с расходом.');
                        }
                    } elseif (($member['preferences']['receiptAuto']??true) && ($data['total']??'')!=='' && empty($data['conflict'])) {
                        $result = $ledger->automatic($data);
                        $row['op'] = $result['op']??null;
                        $row['op_version'] = $result['version']??null;
                    }
                } catch (Problem $problem) {
                    $issue = $problem->getMessage();
                }
                $this->db->executeStatement('UPDATE receipts SET due=NULL,lease=NULL,revision=revision+1,
                    data=?,evidence=?,issue=?,op=?,op_version=? WHERE id=?',[
                    json_encode($data,JSON_THROW_ON_ERROR),$evidence ? json_encode($evidence,JSON_THROW_ON_ERROR) : null,
                    $issue,$row['op'],$row['op_version'],$id]);
            });
        } catch (\Throwable $error) {
            $this->inside($job,function () use ($id,$task,$error) {
                $retry = $error instanceof Problem && $error->getCode()===502 && $task['attempts']<3;
                $issue = $error instanceof Problem ? $error->getMessage() : 'Не удалось обработать чек. Проверь его вручную.';
                if (!$error instanceof Problem) error_log('Receipts: '.$error::class.' in '.basename($error->getFile()).':'.$error->getLine());
                $this->db->executeStatement("UPDATE receipts SET lease=NULL,revision=revision+1,issue=?,
                    due=CASE WHEN ?::boolean THEN now()+interval '30 seconds'*attempts ELSE NULL END WHERE id=? AND lease=?",
                    [$issue,(int)$retry,$id,$task['lease']]);
            });
        }
        return true;
    }

    private function read(array $task): array
    {
        $data = $task['data'];
        $qr = ReceiptME::read($task['source']);
        if (!$qr) return [$data,null,'Формат не распознан. Заполни чек вручную.'];
        $raw = ($this->fetch??ReceiptME::fetch(...))($qr);
        $document = ReceiptME::document($qr,$raw);
        $issue = '';
        if ($qr['total']!=='' && $qr['total']!==$document['total']) {
            $issue = 'Итог в QR-коде отличается от ответа сервиса. Сверь суммы.';
            $document['conflict'] = true;
        }
        $document['fiscalItems'] = count($document['items']);
        unset($data['draft']);
        return [$document+$data,$raw,$issue];
    }
}

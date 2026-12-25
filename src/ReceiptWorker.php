<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class ReceiptWorker
{
    public function __construct(private Connection $db, private ?\Closure $fetch=null,
        private ?AiSettings $ai=null, private ?\Closure $provider=null) {}

    public function run(): int
    {
        WorkerStop::listen();
        $exports = new BookExports($this->db);
        while (!WorkerStop::requested()) {
            $receipt = $this->process();
            if (WorkerStop::requested()) break;
            if (!$exports->process() && !$receipt && !WorkerStop::requested()) sleep(2);
        }
        return 0;
    }

    private function inside(array $job, callable $action): mixed
    {
        return Database::inBook($this->db,$job['book'],$action,true,$job['queued_by']);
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
                WHERE id=? AND due<=now() AND NOT completed AND queued_by=current_setting('drengi.member')
                RETURNING lease,source,data,attempts,op",[$id]);
            if (!$task) return null;
            $task['member'] = $this->member();
            $task['data'] = json_decode($task['data'],true,48,JSON_THROW_ON_ERROR);
            return $task;
        });
        if (!$task) return true;
        try {
            Problem::check($task['member']!==null,'Доступ отправителя изменился. Проверь чек вручную.');
            // Read binary data once. Decode and make network calls outside the book transaction.
            $files = $this->inside($job,function () use ($id) {
                $media = new ReceiptFiles($this->db);
                $files = $media->listing($id);
                foreach ($files as &$file) $file['content'] = $media->content($file['id']);
                return $files;
            });
            $pages = ReceiptScan::pages($files);
            unset($files);
            $qr = ReceiptScan::fiscal($task['data']['qr']??$task['source'],$pages);
            if ($qr && !$this->identify($job,$task,$qr)) return true;
            [$data,$evidence,$issue] = $this->read($task,$qr);
            $freshTotal = ($qr['total']??'')!=='' || ($evidence && ($data['total']??'')!=='');
            if ($this->ai) {
                try {
                    if (empty($data['fiscalItems'])) {
                        $freshTotal = $this->extract($job,$task,$pages,$data,$issue) || $freshTotal;
                    }
                    if ($data['items'] && empty($data['draft'])) $this->suggest($job,$task,$data);
                } catch (Problem|\TypeError|\JsonException) {
                    $issue = $issue ?: 'ИИ не смог помочь. Продолжи вручную или повтори распознавание.';
                }
            }
            unset($pages);
            $this->inside($job,function () use ($id,$job,$task,$data,$evidence,$issue,$freshTotal) {
                $row = $this->db->fetchAssociative('SELECT op,op_version FROM receipts WHERE id=? AND lease=?',[$id,$task['lease']]);
                if (!$row) return; // A user edited, retried or deleted the receipt, or another worker took over.
                $member = $this->member();
                Problem::check($member && $member['access_id']===$task['member']['access_id'],
                    'Доступ отправителя изменился. Проверь чек вручную.');
                $ledger = new ReceiptLedger($this->db,$data['zone'],$job['queued_by'],$member['name']);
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
                    } elseif ($freshTotal && ($member['preferences']['receiptAuto']??true) && empty($data['conflict'])) {
                        $result = $ledger->automatic($data);
                        $row['op'] = $result['op']??null;
                        $row['op_version'] = $result['version']??null;
                    }
                } catch (Problem $problem) {
                    // Reconciliation can be lifted without changing this receipt. Recheck it on every read.
                    if (($problem->fields['code']??'')!=='account_reconciled') $issue = $problem->getMessage();
                }
                $complete = $evidence && empty($data['ai']) && self::complete($data,$issue);
                $this->db->executeStatement('UPDATE receipts SET due=NULL,lease=NULL,revision=revision+1,
                    data=?,evidence=coalesce(?,evidence),issue=?,op=?,op_version=? WHERE id=?',[
                    json_encode($data,JSON_THROW_ON_ERROR),$evidence ? json_encode($evidence,JSON_THROW_ON_ERROR) : null,
                    $issue,$row['op'],$row['op_version'],$id]);
                if ($complete) {
                    $media = new ReceiptFiles($this->db);
                    if (!in_array('application/pdf',array_column($media->listing($id),'mime'),true)) $media->remove($id);
                }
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

    private function connection(array $job, array $task): ?array
    {
        return $this->inside($job,function () use ($task) {
            if (($this->member()['access_id']??null)!==$task['member']['access_id']) return null;
            return $this->ai->receipt($task['lease'],$this->provider);
        });
    }

    /** A failed reread must not replace the draft or post its old amount. */
    private function extract(array $job, array $task, array $pages, array &$data, string &$issue): bool
    {
        $config = $this->connection($job,$task);
        $images = ($config['images']??false) ? array_column($pages,'image') : [];
        $text = ($config['details']??false) && empty($data['qr']) ? $task['source'] : '';
        if (!$images && $text==='') return false;
        $parsed = ReceiptAi::read($config['client'],$text,$images);
        $current = $this->connection($job,$task);
        if (!$current || $current['version']!==$config['version'] || !$current[$images ? 'images' : 'details']) return false;
        if (($parsed['total']??'')==='' && !$parsed['items']) return false;
        if (!empty($parsed['when']) && !$task['op'] && empty($data['qr'])) {
            Clock::at($parsed['when'],$data['zone'],null,0);
            unset($data['estimated'],$data['fold']);
            $data['when'] = $parsed['when'];
        }
        unset($parsed['when']);
        foreach (['currency','total','seller','payments'] as $field) {
            $known = !in_array($data[$field]??null,[null,'',[]],true);
            if (($parsed[$field]??'')==='' || (!empty($data['qr']) && $known)) unset($parsed[$field]);
        }
        unset($data['draft'],$data['calculated'],$data['overlap']);
        if (empty($data['qr'])) unset($data['conflict']);
        $data = $parsed+$data;
        if (empty($data['conflict'])) $issue = '';
        if (!empty($data['overlap'])) $issue = 'Проверь повторяющиеся строки на стыке страниц.';
        return isset($parsed['total']);
    }

    private function suggest(array $job, array $task, array &$data): void
    {
        $config = $this->connection($job,$task);
        if (!($config['details']??false)) return;
        $context = $this->inside($job,function () use ($job,&$data) {
            $ledger = new ReceiptLedger($this->db,$data['zone'],$job['queued_by'],'');
            $ledger->suggest($data);
            return ReceiptAi::context($this->db,$data);
        });
        if (!$context) return;
        foreach (array_chunk($context['unknown'],60) as $items) {
            $current = $this->connection($job,$task);
            if (!($current['details']??false) || $current['version']!==$config['version']) return;
            $proposed = $data;
            ReceiptAi::suggest($config['client'],['unknown'=>$items]+$context,$proposed);
            // Reject bad suggestions before they can replace the seller's valid document.
            ReceiptDocument::check($proposed);
            $current = $this->connection($job,$task);
            if (!($current['details']??false) || $current['version']!==$config['version']) return;
            $data = $proposed;
        }
    }

    private function identify(array $job, array &$task, array $qr): bool
    {
        return $this->inside($job,function () use ($job,&$task,$qr) {
            $id = $job['id'];
            $duplicate = $this->db->fetchOne('SELECT id FROM receipts WHERE fiscal=? AND id<>?',[$qr['fiscal'],$id]);
            $data = &$task['data'];
            if ($duplicate) {
                $data['duplicate'] = $duplicate;
                $this->db->executeStatement("UPDATE receipts SET data=?,revision=revision+1,lease=NULL,due=NULL,
                    issue='Чек уже есть в этом бюджете. Открой первую копию.' WHERE id=? AND lease=?",
                    [json_encode($data,JSON_THROW_ON_ERROR),$id,$task['lease']]);
                return false;
            }
            unset($data['duplicate']);
            $data['qr'] = $qr['link'];
            $data['issuer'] = $qr['issuer'];
            if (!$task['op']) $data = ReceiptDocument::time($qr['instant'],$data['zone'])+$data;
            // A linked expense supplies the debit. Its amount may be in a different currency from the printed total.
            if ($qr['currency']!=='') {
                if ($qr['currency']!==($data['currency']??'')) $data['total'] = '';
                $data['currency'] = $qr['currency'];
            }
            if ($qr['total']!=='') $data['total'] = $qr['total'];
            return (bool)$this->db->executeStatement('UPDATE receipts SET data=?,fiscal=? WHERE id=? AND lease=?',
                [json_encode($data,JSON_THROW_ON_ERROR),$qr['fiscal'],$id,$task['lease']]);
        });
    }

    private static function complete(array $data, string &$issue): bool
    {
        if (empty($data['fiscalItems']) || !empty($data['conflict']) || $data['currency']!=='EUR'
            || array_any($data['items'],static fn($item)=>$item['name']==='')) return false;
        try {
            ReceiptAmounts::split($data['items'],$data['total'],2);
            return true;
        } catch (Problem $failure) {
            $issue = $issue ?: $failure->getMessage();
            return false;
        }
    }

    private function read(array $task, ?array $qr): array
    {
        $data = $task['data'];
        if (!$qr) return [$data,null,'Формат не распознан. Заполни чек вручную.'];
        $format = $qr['format'];
        try {
            $raw = ($this->fetch??$format::fetch(...))($qr);
        } catch (Problem $failure) {
            if ($failure->getCode()!==502 || $task['attempts']<3) throw $failure;
            return [$data,null,'Сервис недоступен. Реквизиты взяты из QR-кода. Проверь товары вручную.'];
        }
        $document = $format::document($qr,$raw);
        $issue = '';
        if ($qr['total']!=='' && $qr['total']!==$document['total']) {
            $issue = 'Итог в QR-коде отличается от ответа сервиса. Сверь суммы.';
            $document['conflict'] = true;
        }
        $document['fiscalItems'] = count($document['items']);
        unset($data['draft'],$data['conflict'],$data['calculated'],$data['ai'],$data['overlap'],$data['unpaid']);
        return [$document+$data,$raw,$issue];
    }
}

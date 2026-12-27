<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

final readonly class DebtWorker
{
    public function __construct(private Connection $db,private DebtProtocol $protocol,private ?\Closure $send=null) {}

    public function run(): int
    {
        WorkerStop::listen();
        while (!WorkerStop::requested()) {
            if (!$this->process() && !WorkerStop::requested()) sleep(2);
        }
        return 0;
    }

    public function process(): bool
    {
        $job=$this->db->fetchAssociative('SELECT * FROM next_debt_sync');
        if (!$job) return false;
        $id=$job['id'];
        $task=Database::inBook($this->db,$job['book'],static function(Connection $db) use ($id) {
            $db->executeStatement('DELETE FROM debt_links WHERE id=? AND expires<=now()',[$id]);
            return $db->fetchAssociative("UPDATE debt_links SET lease=gen_random_uuid(),due=now()+interval '2 minutes'
                WHERE id=? AND due<=now() RETURNING id,state,origin,box,notes,etag,lease",[$id]);
        },true);
        if (!$task) return true;
        $lease=$task['lease'];
        try {
            $result=$this->protocol->exchange($task,$this->send);
            Database::inBook($this->db,$job['book'],function(Connection $db) use ($id,$lease,$result) {
                $link=$db->fetchAssociative('SELECT * FROM debt_links WHERE id=? AND lease=?',[$id,$lease]);
                if (!$link) return;
                if (isset($result['wait'])) {
                    $db->executeStatement("UPDATE debt_links SET lease=NULL,issue=NULL,due=now()+interval '30 seconds' WHERE id=?",[$id]);
                    return;
                }
                if (isset($result['box'])) {
                    $db->executeStatement("UPDATE debt_links SET state='active',ticket=NULL,expires=NULL,lease=NULL,
                        issue=NULL,due=now(),box=?,protocol=? WHERE id=?",[$result['box'],$result['version'],$id]);
                    return;
                }
                $mapping=DebtLinks::mapping($link);
                $remote=$result['mapping'];
                // Pair order is always inviter first. Break simultaneous edits consistently on both servers.
                if ([$remote['number'],$remote['issuer']]>[$mapping['number'],$mapping['issuer']]) {
                    $mapping=$remote;
                    $link['mapping']=json_encode($mapping,JSON_THROW_ON_ERROR);
                }
                $error=null;
                if ($link['pending_mark']) {
                    try {
                        $peer=$result['data']??json_decode($link['replica'],true,16,JSON_THROW_ON_ERROR);
                        (new DebtLedger($db,$link))->stamp($peer,DebtLinks::pairs($link),
                            json_decode($link['pending_mark'],true,8,JSON_THROW_ON_ERROR));
                    } catch (Problem $e) {
                        $error=$e->getMessage();
                    }
                }
                $summary=$result['data']===null?null:DebtLedger::summary($result['data'],Clock::utc('now'));
                $db->executeStatement("UPDATE debt_links SET replica=coalesce(?::jsonb,replica),summary=coalesce(?::jsonb,summary),
                    etag=?,mapping=?,protocol=?,
                    pending_mark=NULL,mark_issue=?,lease=NULL,issue=NULL,checked=clock_timestamp(),due=now()+interval '5 minutes'
                    WHERE id=?",[$result['data']===null?null:json_encode($result['data'],JSON_THROW_ON_ERROR),
                        $summary===null?null:json_encode($summary,JSON_THROW_ON_ERROR),
                        $result['etag'],$link['mapping'],$result['version'],$error,$id]);
            },true);
        } catch (\Throwable $e) {
            Database::inBook($this->db,$job['book'],static function(Connection $db) use ($e,$id,$lease,$task) {
                if ($e instanceof Problem && $e->getCode()===410 && $task['state']!=='join') {
                    $db->executeStatement('DELETE FROM debt_links WHERE id=? AND lease=?',[$id,$lease]);
                    return;
                }
                $message=$e instanceof Problem?$e->getMessage():'Не удалось обновить взаиморасчёты.';
                $db->executeStatement("UPDATE debt_links SET issue=?,lease=NULL,due=now()+interval '1 minute',
                    mark_issue=CASE WHEN pending_mark IS NOT NULL THEN 'Не удалось проверить остатки. Подтверди заново.' ELSE mark_issue END,
                    pending_mark=NULL WHERE id=? AND lease=?",[$message,$id,$lease]);
            },true);
        }
        return true;
    }
}

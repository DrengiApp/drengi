<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/** One private transfer per administrator and book. Only the worker can write the spool. */
final class BookExports
{
    private const DIR = '/var/lib/drengi-exports';
    private const ERROR = 'Не удалось подготовить ZIP. Проверь место на диске или скачай части отдельно.';
    private int $sweep = 0;

    public function __construct(private Connection $db) {}

    private function current(): ?array
    {
        return $this->db->fetchAssociative("SELECT x.id,x.lease,x.progress,x.bytes,x.issue,x.due IS NOT NULL AS pending,
            extract(epoch from x.requested)::bigint AS requested, extract(epoch from x.expires)::bigint AS expires
            FROM book_exports x JOIN book_members m USING(book,member,access_id) JOIN books b USING(book)
            WHERE m.active AND m.admin AND b.generation=x.generation AND x.expires>now()") ?: null;
    }

    public function status(): ?array
    {
        $job = $this->current();
        if (!$job) return null;
        if ($job['bytes'] && !is_file(self::DIR.'/'.$job['lease'].'.zip')) {
            $job['bytes'] = 0;
            $job['issue'] = 'Временный файл недоступен. Подготовь архив заново.';
        }
        unset($job['lease']);
        return $job;
    }

    public function request(?string $replace): array
    {
        $job = $this->status();
        if ($job && ($replace!==$job['id'] || $job['pending'])) return $job;
        $this->db->executeStatement("DELETE FROM book_exports WHERE member=current_setting('drengi.member')");
        $this->db->executeStatement("INSERT INTO book_exports(access_id,generation)
            SELECT access_id,generation FROM book_members JOIN books USING(book) WHERE active AND admin");
        return $this->status();
    }

    public function download(string $id): BinaryFileResponse
    {
        $job = $this->current();
        Problem::check($job && $job['id']===$id && $job['bytes']>0,'Ссылка на архив недоступна.',404);
        $path = self::DIR.'/'.$job['lease'].'.zip';
        Problem::check(is_file($path) && filesize($path)===$job['bytes'],'Подготовь архив заново.',404);
        $response = new BinaryFileResponse($path,200,['Content-Type'=>'application/zip'],false);
        return $response->setContentDisposition('attachment','Drengi-transfer-'.substr($id,0,12).'.zip');
    }

    public static function diskUsage(): int
    {
        $size = 0;
        foreach (glob(self::DIR.'/*') as $path) if (is_file($path)) $size += (int)@filesize($path);
        return $size;
    }

    private function cleanup(): void
    {
        if (time()<$this->sweep) return;
        $this->sweep = time()+60;
        $active = array_flip($this->db->fetchFirstColumn('SELECT lease FROM export_queue WHERE lease IS NOT NULL'));
        foreach (glob(self::DIR.'/*') as $path) {
            $lease = substr(basename($path),0,36);
            if (preg_match(Editor::REQUEST_ID,$lease) && !isset($active[$lease]) && is_file($path)) @unlink($path);
        }
    }

    public function process(): bool
    {
        $this->cleanup();
        $job = $this->db->fetchAssociative('SELECT * FROM export_queue WHERE due<=now() ORDER BY due LIMIT 1');
        if (!$job) return false;
        $book = $job['book'];
        $member = $job['member'];
        $lease = Database::inBook($this->db,$book,fn()=>$this->db->fetchOne("UPDATE book_exports
            SET lease=gen_random_uuid(),due=now()+interval '15 minutes',progress=0
            WHERE id=? AND due<=now() RETURNING lease",[$job['id']]),true,$member);
        if (!$lease) return true;
        $path = self::DIR.'/'.$lease.'.zip';
        $update = function (int $progress,int $bytes=0,string $issue='') use ($book,$member,$lease) {
            $done = $bytes || $issue!=='';
            return Database::inBook($this->db,$book,fn()=>$this->db->executeStatement("UPDATE book_exports x
                SET progress=?,bytes=?,issue=?,due=CASE WHEN ?::boolean THEN NULL ELSE now()+interval '15 minutes' END,
                    expires=now()+interval '1 day'
                WHERE lease=? AND EXISTS(SELECT FROM export_queue q WHERE q.id=x.id AND q.lease=x.lease)",
                [$progress,$bytes,$issue,(int)$done,$lease]),true,$member);
        };
        try {
            // Progress and revocations use the live connection. All financial data comes from one read-only snapshot.
            Database::inBook(Database::open(),$book,static function (Connection $read) use ($path,$update,$lease) {
                Problem::check((new self($read))->current()['lease']===$lease,self::ERROR);
                self::build($read,$path,$update);
            },false,$member);
            Problem::check((bool)$update(100,filesize($path)),self::ERROR);
        } catch (\Throwable $error) {
            if (is_file($path)) unlink($path);
            $update(0,0,$error instanceof Problem ? $error->getMessage() : self::ERROR);
            if (!$error instanceof Problem) error_log('Book export: '.$error::class.' in '.basename($error->getFile()).':'.$error->getLine());
        }
        return true;
    }

    private static function build(Connection $db, string $path, \Closure $update): void
    {
        $bytes = (int)$db->fetchOne('SELECT coalesce(sum(bytes),0) FROM receipt_files WHERE NOT previous AND payload IS NOT NULL');
        Problem::check(disk_free_space(self::DIR)>2*$bytes+256*1024*1024,self::ERROR);
        $zip = new ZipArchive();
        $parts = [];
        try {
            Problem::check($zip->open($path,ZipArchive::CREATE|ZipArchive::EXCL)===true,self::ERROR);
            $book = (new BookArchive($db))->export(originals:false);
            Problem::check($zip->addFromString('budget.drengi',$book)
                && $zip->setCompressionName('budget.drengi',ZipArchive::CM_STORE),self::ERROR);
            unset($book);
            $media = new ReceiptFiles($db);
            $processed = 0;
            foreach ($media->parts() as $i=>$files) {
                $name = sprintf('receipts-%04d.zip',$i+1);
                $part = $parts[] = $path.'.'.$name;
                $media->pack($files,$part);
                Problem::check($zip->addFile($part,$name) && $zip->setCompressionName($name,ZipArchive::CM_STORE),self::ERROR);
                $processed += array_sum(array_column($files,'bytes'));
                Problem::check((bool)$update((int)floor(90*$processed/$bytes)),self::ERROR);
            }
            Problem::check($processed===$bytes && $zip->close(),self::ERROR);
        } finally {
            unset($zip);
            foreach ($parts as $part) if (is_file($part)) unlink($part);
        }
    }
}

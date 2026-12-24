<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240017 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE book_exports (
                book text NOT NULL DEFAULT current_setting('drengi.book'),
                member text NOT NULL DEFAULT current_setting('drengi.member'),
                id uuid NOT NULL DEFAULT gen_random_uuid(), access_id uuid NOT NULL, generation uuid NOT NULL,
                requested timestamptz NOT NULL DEFAULT now(), expires timestamptz NOT NULL DEFAULT now()+interval '1 day',
                due timestamptz DEFAULT now(), lease uuid, progress int NOT NULL DEFAULT 0,
                bytes bigint NOT NULL DEFAULT 0, issue text NOT NULL DEFAULT '',
                PRIMARY KEY (book,member), FOREIGN KEY (book,member) REFERENCES book_members ON DELETE CASCADE
            )
            SQL);
        $this->addSql('ALTER TABLE book_exports ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE book_exports FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY personal ON book_exports USING (book=current_setting('drengi.book',true)
            AND member=current_setting('drengi.member',true) AND book_admin())");
        $this->addSql('GRANT SELECT, INSERT, UPDATE, DELETE ON book_exports TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW export_queue WITH (security_barrier=true) AS
                SELECT x.book,x.member,x.id,x.lease,x.due FROM public.book_exports x
                JOIN public.book_members m USING(book,member,access_id) JOIN public.books b USING(book)
                WHERE m.active AND m.admin AND b.generation=x.generation AND x.expires>now()
            SQL);
        $this->addSql('GRANT SELECT ON export_queue TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW export_queue');
        $this->addSql('DROP TABLE book_exports');
    }
}

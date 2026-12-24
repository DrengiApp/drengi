<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240011 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE objects ADD COLUMN is_default boolean NOT NULL DEFAULT false,
                ADD CONSTRAINT default_article CHECK (NOT is_default OR
                    (kind IN ('category','source') AND parent IS NULL AND NOT hidden AND NOT debt AND NOT excluded))
            SQL);
        $this->addSql('CREATE UNIQUE INDEX default_article_kind ON objects(book,kind) WHERE is_default');
        // Only a known Drebedengi object can be promoted. Keep all existing references and history.
        $this->addSql(<<<'SQL'
            WITH candidates AS (
                SELECT o.book,min(o.id) AS id FROM objects o
                JOIN book_sources s ON s.book=o.book AND s.section='objects' AND s.key=o.id
                WHERE o.kind='category' AND btrim(o.name)='Без категории' AND o.parent IS NULL
                    AND NOT o.hidden AND NOT o.debt AND NOT o.excluded
                    AND NOT EXISTS (SELECT FROM objects child WHERE child.book=o.book AND child.parent=o.id)
                GROUP BY o.book HAVING count(*)=1
            )
            UPDATE objects o SET is_default=true FROM candidates c WHERE (o.book,o.id)=(c.book,c.id)
            SQL);
        $this->addSql(<<<'SQL'
            WITH RECURSIVE names(book,kind,base,name,n) AS (
                SELECT b.book,d.kind,d.name,d.name,0
                FROM books b CROSS JOIN (VALUES ('category','Без категории'),('source','Без источника')) d(kind,name)
                WHERE NOT EXISTS (SELECT FROM objects o WHERE o.book=b.book AND o.kind=d.kind AND o.is_default)
                UNION
                SELECT c.book,c.kind,c.base,
                    c.base||CASE WHEN c.n=0 THEN ' (по умолчанию)' ELSE ' ('||(c.n+1)||')' END,c.n+1
                FROM names c JOIN objects o ON o.book=c.book AND o.kind=c.kind
                    AND o.parent IS NULL AND lower(o.name)=lower(c.name)
            )
            INSERT INTO objects(book,id,kind,name,is_default)
            SELECT DISTINCT ON (book,kind) book,gen_random_uuid()::text,kind,name,true
            FROM names ORDER BY book,kind,n DESC
            SQL);
        $this->addSql('CREATE POLICY keep_default ON objects AS RESTRICTIVE FOR DELETE TO "www-data" USING (NOT is_default)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP POLICY keep_default ON objects');
        $this->addSql('ALTER TABLE objects DROP COLUMN is_default');
    }
}

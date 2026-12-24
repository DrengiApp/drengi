<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240014 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Keep the previous book's originals until its rollback copy is replaced.
        $this->addSql(<<<'SQL'
            CREATE TABLE receipt_files (
                book text NOT NULL DEFAULT current_setting('drengi.book') REFERENCES books ON DELETE CASCADE,
                id uuid NOT NULL DEFAULT gen_random_uuid(), receipt uuid NOT NULL,
                page integer NOT NULL CHECK (page BETWEEN 1 AND 20),
                mime text NOT NULL CHECK (mime IN ('image/jpeg','image/png','image/webp','application/pdf')),
                bytes integer NOT NULL CHECK (bytes BETWEEN 1 AND 16777216),
                checksum text NOT NULL CHECK (checksum ~ '^[0-9a-f]{64}$'), payload bytea,
                previous boolean NOT NULL DEFAULT false,
                CHECK (payload IS NULL OR (octet_length(payload)=bytes AND encode(sha256(payload),'hex')=checksum)),
                UNIQUE(book,previous,id) DEFERRABLE, UNIQUE(book,previous,receipt,page) DEFERRABLE
            )
            SQL);
        $this->addSql('ALTER TABLE receipt_files ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE receipt_files FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY book_scope ON receipt_files USING (book=current_setting('drengi.book',true))");
        $this->addSql('GRANT SELECT, INSERT, UPDATE, DELETE ON receipt_files TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE receipt_files');
    }
}

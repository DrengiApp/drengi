<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202701010001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE operation_urls (
                book text NOT NULL REFERENCES books ON DELETE CASCADE, op text NOT NULL,
                urls jsonb NOT NULL CHECK (jsonb_typeof(urls)='array' AND jsonb_array_length(urls) BETWEEN 1 AND 32),
                PRIMARY KEY(book,op)
            )
            SQL);
        $this->addSql('ALTER TABLE operation_urls ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE operation_urls FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY current_book ON operation_urls USING (book=current_setting('drengi.book',true))");
        $this->addSql('GRANT SELECT, INSERT, DELETE ON operation_urls TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE operation_urls');
    }
}

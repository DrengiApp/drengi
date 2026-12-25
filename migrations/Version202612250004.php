<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612250004 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE objects ADD COLUMN description text NOT NULL DEFAULT ''
                CHECK (description='' OR (kind IN ('account','folder') AND char_length(description)<=10000))
            SQL);
        $this->addSql('GRANT UPDATE(description) ON objects TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne("SELECT 1 FROM objects WHERE description<>'' LIMIT 1"),
            'Сначала сохрани описания счетов.');
        $this->addSql('ALTER TABLE objects DROP COLUMN description');
    }
}

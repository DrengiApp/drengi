<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230014 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE sessions ADD COLUMN verified_until timestamptz, ADD COLUMN verified_by text,
                ADD CHECK ((verified_until IS NULL) = (verified_by IS NULL) AND verified_by IN ('app','recovery'))
            SQL);
        $this->addSql('GRANT INSERT(verified_until,verified_by) ON sessions TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sessions DROP COLUMN verified_until, DROP COLUMN verified_by');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612300002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Existing members without an explicit choice keep the old behaviour.
        $this->addSql("ALTER TABLE book_members ALTER COLUMN preferences SET DEFAULT '{\"zeros\":true}'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("ALTER TABLE book_members ALTER COLUMN preferences SET DEFAULT '{}'");
    }
}

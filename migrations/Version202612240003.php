<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE books ADD COLUMN exception_tags text[] NOT NULL DEFAULT '{}'");
        $this->addSql('GRANT UPDATE(exception_tags) ON books TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing exception tags would lose book preferences.');
    }
}

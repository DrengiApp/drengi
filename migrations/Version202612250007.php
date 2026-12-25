<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612250007 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('GRANT UPDATE(png) ON icons TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('REVOKE UPDATE(png) ON icons FROM "www-data"');
    }
}

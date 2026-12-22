<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220008 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('GRANT UPDATE(position) ON assets TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('REVOKE UPDATE(position) ON assets FROM "www-data"');
    }
}

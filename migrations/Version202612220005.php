<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220005 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('GRANT UPDATE(name,excluded) ON objects TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('REVOKE UPDATE(name,excluded) ON objects FROM "www-data"');
    }
}

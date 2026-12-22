<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220004 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('GRANT UPDATE(parent,position,icon) ON objects TO "www-data"');
        $this->addSql('GRANT INSERT, DELETE ON icons TO "www-data"');
        $this->addSql('GRANT UPDATE(timezone) ON books TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('REVOKE UPDATE(parent,position,icon) ON objects FROM "www-data"');
        $this->addSql('REVOKE INSERT, DELETE ON icons FROM "www-data"');
        $this->addSql('REVOKE UPDATE(timezone) ON books FROM "www-data"');
    }
}

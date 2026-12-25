<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612250001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('GRANT UPDATE(wall,moment,zone) ON entries TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('REVOKE UPDATE(wall,moment,zone) ON entries FROM "www-data"');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240018 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE entries ADD COLUMN mentions jsonb');
        $this->addSql('GRANT UPDATE(mentions) ON entries TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(true,'Удаление ссылок из комментариев приведёт к потере данных.');
    }
}

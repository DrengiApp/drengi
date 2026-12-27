<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612270002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE app_users ADD COLUMN book_order text[] NOT NULL DEFAULT '{}'");
        $this->addSql('GRANT UPDATE(book_order) ON app_users TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_users DROP COLUMN book_order');
    }
}

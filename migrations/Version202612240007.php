<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240007 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE telegram_attempts ADD COLUMN display_name text, ADD COLUMN username text');
        $this->addSql('GRANT UPDATE(display_name,username) ON telegram_attempts TO "www-data"');
        $this->addSql('ALTER TABLE app_users ADD COLUMN telegram_profile jsonb
            CHECK(telegram_profile IS NULL OR telegram_sub IS NOT NULL)');
        $this->addSql('GRANT UPDATE(telegram_profile) ON app_users TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_users DROP COLUMN telegram_profile');
        $this->addSql('ALTER TABLE telegram_attempts DROP COLUMN display_name, DROP COLUMN username');
    }
}

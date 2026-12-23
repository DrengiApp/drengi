<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230018 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_users ADD COLUMN otp_failures smallint NOT NULL DEFAULT 0
            CHECK (otp_failures BETWEEN 0 AND 29 AND (otp_failures=0 OR otp_secret IS NOT NULL))');
        $this->addSql('GRANT UPDATE(otp_failures) ON app_users TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_users DROP COLUMN otp_failures');
    }
}

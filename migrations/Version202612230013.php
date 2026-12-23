<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230013 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE app_users ADD COLUMN otp_recovery text[] NOT NULL DEFAULT '{}',
                ADD CHECK (cardinality(otp_recovery)<=10 AND (otp_secret IS NOT NULL OR cardinality(otp_recovery)=0))
            SQL);
        $this->addSql('GRANT UPDATE(otp_recovery) ON app_users TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE app_users DROP COLUMN otp_recovery');
    }
}

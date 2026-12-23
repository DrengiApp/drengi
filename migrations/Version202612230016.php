<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230016 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE installation_telegram (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                version uuid NOT NULL DEFAULT gen_random_uuid(), box text
            )
            SQL);
        $this->addSql('INSERT INTO installation_telegram DEFAULT VALUES');
        $this->addSql('ALTER TABLE installation_telegram ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE installation_telegram FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY telegram_owner ON installation_telegram USING (
                EXISTS(SELECT FROM public.installation_owner WHERE confirmed))
            SQL);
        $this->addSql('GRANT SELECT, UPDATE(version,box) ON installation_telegram TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE installation_telegram');
    }
}

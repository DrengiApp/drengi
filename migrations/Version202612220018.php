<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220018 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Local installations never insert a row here.
        $this->addSql(<<<'SQL'
            CREATE TABLE server_setup (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                instance text NOT NULL, origin text NOT NULL,
                owner_id uuid REFERENCES app_users,
                digest text, expires timestamptz, attempts integer NOT NULL DEFAULT 0,
                CHECK (attempts BETWEEN 0 AND 5)
            )
            SQL);
        $this->addSql('GRANT SELECT, UPDATE(attempts,owner_id,digest,expires) ON server_setup TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Server identity must survive an upgrade.');
    }
}

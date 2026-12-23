<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230019 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sessions ADD COLUMN public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid(),
            ADD COLUMN created_at timestamptz NOT NULL DEFAULT now()');
        // Existing sessions were issued for a fixed 30 days.
        $this->addSql("UPDATE sessions SET created_at=expires-interval '30 days'");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sessions DROP COLUMN public_id, DROP COLUMN created_at');
    }
}

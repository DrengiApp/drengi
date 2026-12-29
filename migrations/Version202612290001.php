<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612290001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sessions ADD COLUMN masked boolean NOT NULL DEFAULT false');
        $this->addSql('GRANT INSERT(masked), UPDATE(masked) ON sessions TO "www-data"');
        // If the old budgets disagree, don't expose amounts in an existing session.
        $this->addSql(<<<'SQL'
            UPDATE sessions SET masked=true WHERE expires>now() AND user_id IN (
                SELECT user_id FROM book_members WHERE active AND preferences->>'masked'='true'
            )
            SQL);
        $this->addSql("UPDATE book_members SET preferences=preferences-'masked' WHERE jsonb_exists(preferences,'masked')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            UPDATE book_members SET preferences=preferences||'{"masked":true}'::jsonb
            WHERE active AND user_id IN (SELECT user_id FROM sessions WHERE masked AND expires>now())
            SQL);
        $this->addSql('ALTER TABLE sessions DROP COLUMN masked');
    }
}

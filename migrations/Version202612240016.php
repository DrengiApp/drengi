<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240016 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_albums (
                bot_id bigint NOT NULL, chat_id bigint NOT NULL, album text NOT NULL,
                access_id uuid NOT NULL REFERENCES telegram_access(id) ON DELETE CASCADE,
                event jsonb NOT NULL, updated timestamptz NOT NULL DEFAULT clock_timestamp(),
                PRIMARY KEY(bot_id,chat_id,album)
            )
            SQL);
        $this->addSql('ALTER TABLE telegram_albums ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE telegram_albums FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY bot_only ON telegram_albums USING (bot_id::text=current_setting('drengi.bot',true))");
        $this->addSql('GRANT SELECT, INSERT, UPDATE, DELETE ON telegram_albums TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE telegram_albums');
    }
}

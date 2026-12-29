<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612290003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Only expose the default for new accounts. Creation still checks the signed-in user's rights.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW login_options WITH (security_barrier=true) AS
                SELECT version,registration,login_box,bot_id,chat_name,
                    registration<>'invite' AND (SELECT create_mode='all' FROM public.installation_rights) AS first_book
                FROM public.installation_telegram
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW login_options');
        $this->addSql(<<<'SQL'
            CREATE VIEW login_options WITH (security_barrier=true) AS
                SELECT version,registration,login_box,bot_id,chat_name FROM public.installation_telegram
            SQL);
        $this->addSql('GRANT SELECT ON login_options TO "www-data"');
    }
}

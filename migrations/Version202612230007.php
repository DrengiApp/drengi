<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230007 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Keep the original INSERT policy. An administrator cannot impersonate another person.
        foreach (['SELECT','DELETE'] as $action) {
            $this->addSql("CREATE POLICY admin_key_$action ON api_keys FOR $action
                USING (book=current_setting('drengi.book',true) AND public.book_admin())");
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP POLICY admin_key_delete ON api_keys');
        $this->addSql('DROP POLICY admin_key_select ON api_keys');
    }
}

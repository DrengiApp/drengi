<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612250002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Keep personal preferences private. Only the budget administrator can edit an active service profile.
        $this->addSql(<<<'SQL'
            CREATE VIEW service_timezones WITH (security_barrier=true) AS
                SELECT m.member,m.timezone FROM public.book_members m
                WHERE m.book=current_setting('drengi.book',true) AND m.active
                  AND EXISTS(SELECT FROM public.app_users u WHERE u.id=m.user_id AND u.service)
                  AND EXISTS(SELECT FROM public.my_books a WHERE a.book=m.book AND a.admin
                      AND a.member=current_setting('drengi.member',true))
                WITH CHECK OPTION
            SQL);
        $this->addSql('GRANT SELECT, UPDATE(timezone) ON service_timezones TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW service_timezones');
    }
}

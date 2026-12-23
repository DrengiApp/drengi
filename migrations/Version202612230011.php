<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230011 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE app_users ADD COLUMN otp_secret text, ADD COLUMN otp_step bigint,
                ADD CHECK ((otp_secret IS NULL AND otp_step IS NULL)
                    OR (otp_secret IS NOT NULL AND otp_step IS NOT NULL AND login IS NOT NULL AND NOT service))
            SQL);
        $this->addSql('GRANT UPDATE(otp_secret,otp_step) ON app_users TO "www-data"');
        $this->addSql('ALTER TABLE sessions ADD COLUMN otp_draft text, ADD COLUMN otp_until timestamptz');
        $this->addSql('GRANT UPDATE(otp_draft,otp_until) ON sessions TO "www-data"');

        // Only the installation knows which other budgets an account belongs to.
        $this->addSql(<<<'SQL'
            CREATE VIEW resettable_otp WITH (security_barrier=true) AS
                SELECT m.member,m.user_id FROM public.book_members m JOIN public.app_users u ON u.id=m.user_id
                JOIN public.my_books a ON a.book=m.book AND a.admin AND a.member=current_setting('drengi.member',true)
                WHERE m.book=current_setting('drengi.book',true) AND m.active AND NOT m.admin
                    AND NOT u.service AND NOT u.launcher AND u.otp_secret IS NOT NULL
                    AND NOT EXISTS(SELECT FROM public.server_setup WHERE owner_id=u.id)
                    AND NOT EXISTS(SELECT FROM public.book_members b WHERE b.user_id=u.id AND b.active AND b.book<>m.book)
            SQL);
        $this->addSql('GRANT SELECT ON resettable_otp TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW resettable_otp');
        $this->addSql('ALTER TABLE sessions DROP COLUMN otp_draft, DROP COLUMN otp_until');
        $this->addSql('ALTER TABLE app_users DROP COLUMN otp_secret, DROP COLUMN otp_step');
    }
}

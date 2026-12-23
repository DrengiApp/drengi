<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230012 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // my_books resolves the requester by session, even when their member IDs differ between books.
        $this->view('AND NOT EXISTS(SELECT FROM public.my_books mine WHERE mine.book=b.book AND mine.admin)');
    }

    public function down(Schema $schema): void
    {
        $this->view('');
    }

    private function view(string $unmanaged): void
    {
        $this->addSql(<<<SQL
            CREATE OR REPLACE VIEW resettable_otp WITH (security_barrier=true) AS
                SELECT m.member,m.user_id FROM public.book_members m JOIN public.app_users u ON u.id=m.user_id
                JOIN public.my_books a ON a.book=m.book AND a.admin AND a.member=current_setting('drengi.member',true)
                WHERE m.book=current_setting('drengi.book',true) AND m.active AND NOT m.admin
                    AND NOT u.service AND NOT u.launcher AND u.otp_secret IS NOT NULL
                    AND NOT EXISTS(SELECT FROM public.server_setup WHERE owner_id=u.id)
                    AND NOT EXISTS(SELECT FROM public.book_members b WHERE b.user_id=u.id AND b.active
                        AND b.book<>m.book $unmanaged)
            SQL);
    }
}

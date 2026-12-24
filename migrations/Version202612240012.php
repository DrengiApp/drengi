<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240012 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE VIEW my_book_overview WITH (security_barrier=true) AS
                SELECT b.book,b.name,b.profile,b.admin,coalesce(m.preferences->>'headerColor','') AS header_color
                FROM public.my_books b JOIN public.book_members m USING(book,member)
            SQL);
        $this->addSql('GRANT SELECT ON my_book_overview TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW my_book_overview');
    }
}

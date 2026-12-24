<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // The original address stays reserved by its row, even when selected again in a later slot.
        $this->addSql(<<<'SQL'
            ALTER TABLE book_addresses DROP CONSTRAINT book_addresses_check,
                ADD CONSTRAINT book_addresses_check CHECK (slot BETWEEN 0 AND 4 AND
                    (address=book OR (slot>0 AND address ~ '^[a-z0-9][a-z0-9_-]{0,63}$' AND address !~ '^b[0-9a-f]{24}$')))
            SQL);
        $this->addSql(<<<'SQL'
            ALTER POLICY manage_addresses ON book_addresses
                USING (book=current_setting('drengi.book',true) AND public.book_admin())
                WITH CHECK (book=current_setting('drengi.book',true) AND slot>0 AND public.book_admin())
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW current_book_address WITH (security_invoker=true) AS
                SELECT book,address,slot FROM public.book_addresses
                WHERE book=current_setting('drengi.book',true) ORDER BY slot DESC LIMIT 1
            SQL);
        $this->addSql('GRANT SELECT ON current_book_address TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM book_addresses WHERE address=book AND slot>0'),
            'A budget has already switched back to its original ID.');
        $this->addSql('DROP VIEW current_book_address');
        $this->addSql(<<<'SQL'
            ALTER POLICY manage_addresses ON book_addresses
                USING (book=current_setting('drengi.book',true) AND slot>0 AND public.book_admin())
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE book_addresses DROP CONSTRAINT book_addresses_check,
                ADD CONSTRAINT book_addresses_check CHECK ((slot=0 AND address=book) OR (slot BETWEEN 1 AND 4
                    AND address ~ '^[a-z0-9][a-z0-9_-]{0,63}$' AND address !~ '^b[0-9a-f]{24}$'))
            SQL);
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230006 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // IDs and logins share a namespace. Slot 0 reserves the immutable ID, including old local IDs.
        $this->addSql(<<<'SQL'
            CREATE TABLE book_addresses (
                address text PRIMARY KEY, book text NOT NULL REFERENCES books,
                slot smallint NOT NULL, UNIQUE(book,slot),
                CHECK ((slot=0 AND address=book) OR (slot BETWEEN 1 AND 4
                    AND address ~ '^[a-z0-9][a-z0-9_-]{0,63}$' AND address !~ '^b[0-9a-f]{24}$'))
            )
            SQL);
        $this->addSql('INSERT INTO book_addresses SELECT book,book,0 FROM books');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION reserve_book_id() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO public.book_addresses VALUES (NEW.book,NEW.book,0);
                RETURN NULL;
            END $$
            SQL);
        $this->addSql('CREATE TRIGGER reserve_book_id AFTER INSERT ON books FOR EACH ROW EXECUTE FUNCTION reserve_book_id()');
        $this->addSql('ALTER TABLE book_addresses ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE book_addresses FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY read_addresses ON book_addresses FOR SELECT USING (
                book=current_setting('drengi.book',true) OR book IN (SELECT book FROM public.my_books))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY manage_addresses ON book_addresses USING (
                book=current_setting('drengi.book',true) AND slot>0 AND public.book_admin())
            SQL);
        $this->addSql('GRANT SELECT, INSERT, UPDATE(slot) ON book_addresses TO "www-data"');
        // Resolve before entering book scope. Membership and API key checks still use the permanent ID.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION resolve_book(address text) RETURNS text
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
                SELECT coalesce((SELECT a.book FROM public.book_addresses a WHERE a.address=lower($1)),$1)
            $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION resolve_book(text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION resolve_book(text) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing budget addresses would break existing links.');
    }
}

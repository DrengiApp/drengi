<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220010 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE books ADD COLUMN generation uuid NOT NULL DEFAULT gen_random_uuid()');
        $this->addSql('CREATE TABLE book_copies(book text PRIMARY KEY REFERENCES books, archive bytea NOT NULL)');
        $this->addSql('ALTER TABLE book_copies ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE book_copies FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY own_copy ON book_copies FOR SELECT USING (
                book=current_setting('drengi.book',true) AND current_setting('drengi.member',true)='me'
                AND EXISTS (SELECT FROM book_members WHERE member='me'))
            SQL);
        $this->addSql('GRANT SELECT ON book_copies TO "www-data"');
        $this->addSql('GRANT UPDATE(imported_through,movements,controls) ON books TO "www-data"');
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                EXECUTE format('GRANT TEMPORARY ON DATABASE %I TO "www-data"',current_database());
            END $$
            SQL);
        // Keep DELETE on the audit log unavailable to the normal editor. Never run uploaded SQL.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION begin_book_restore(previous bytea) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target text := current_setting('drengi.book');
            BEGIN
                IF current_setting('drengi.member',true) IS DISTINCT FROM 'me'
                   OR NOT EXISTS(SELECT FROM public.book_members WHERE book=target AND member='me')
                   OR previous IS NULL OR octet_length(previous)<100 THEN
                    RAISE EXCEPTION 'Invalid restore';
                END IF;
                INSERT INTO public.book_copies(book,archive) VALUES (target,previous)
                    ON CONFLICT(book) DO UPDATE SET archive=excluded.archive;
                UPDATE public.books SET fee_category=null,generation=gen_random_uuid() WHERE book=target;
                DELETE FROM public.history WHERE book=target;
                DELETE FROM public.entries WHERE book=target;
                DELETE FROM public.manual_rates WHERE book=target;
                DELETE FROM public.rate_rules WHERE book=target;
                DELETE FROM public.objects WHERE book=target AND id NOT IN
                    (SELECT member FROM public.book_members WHERE book=target);
                DELETE FROM public.assets WHERE book=target;
                DELETE FROM public.icons WHERE book=target;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION begin_book_restore(bytea) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION begin_book_restore(bytea) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a separate copy from a verified backup.');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220012 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE history ADD COLUMN actor_id text');
        $this->addSql(<<<'SQL'
            CREATE TABLE book_sources (
                book text NOT NULL REFERENCES books, section text NOT NULL, key text NOT NULL,
                fields jsonb NOT NULL, PRIMARY KEY (book,section,key)
            )
            SQL);
        $this->addSql('ALTER TABLE book_sources ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE book_sources FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY owner ON book_sources USING (book=current_setting('drengi.book',true)
            AND current_setting('drengi.member',true)='me')");
        $this->addSql('GRANT SELECT, INSERT, DELETE ON book_sources TO "www-data"');

        // Preserve membership metadata without accepting a login grant from an uploaded file.
        $this->addSql('ALTER TABLE book_members ADD COLUMN active boolean NOT NULL DEFAULT true');
        $this->addSql("ALTER TABLE book_copies ADD COLUMN active_members text[] NOT NULL DEFAULT '{}'");
        $this->addSql("ALTER POLICY own_preferences ON book_members USING (active
            AND book=current_setting('drengi.book',true) AND member=current_setting('drengi.member',true))");
        $this->addSql('ALTER TABLE book_members ALTER CONSTRAINT book_members_book_member_fkey DEFERRABLE INITIALLY DEFERRED');
        $this->addSql(<<<'SQL'
            CREATE VIEW archive_users WITH (security_barrier=true) AS
            SELECT o.id,o.name,m.member IS NOT NULL AS member,m.timezone
            FROM public.objects o LEFT JOIN public.book_members m ON (m.book,m.member)=(o.book,o.id)
            WHERE o.kind='author' AND o.book=current_setting('drengi.book',true)
              AND current_setting('drengi.member',true)='me'
              AND EXISTS(SELECT FROM public.book_members WHERE book=o.book AND member='me' AND active)
            SQL);
        $this->addSql('GRANT SELECT ON archive_users TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION begin_full_restore(previous bytea, title text, people jsonb, undo boolean) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target text := current_setting('drengi.book');
                    prior_members text[];
            BEGIN
                -- Only the private undo copy can restore previous local access. Never trust a file for this.
                IF undo THEN
                    SELECT active_members INTO prior_members FROM public.book_copies WHERE book=target;
                END IF;
                UPDATE public.objects SET icon=NULL,preferred=NULL WHERE book=target AND kind='author';
                PERFORM public.begin_book_restore(previous);
                UPDATE public.book_copies SET active_members=ARRAY(
                    SELECT member FROM public.book_members WHERE book=target AND active
                ) WHERE book=target;
                IF people IS NULL THEN RETURN; END IF;
                DELETE FROM public.book_members WHERE book=target;
                DELETE FROM public.objects WHERE book=target;
                UPDATE public.books SET name=title WHERE book=target;
                INSERT INTO public.book_members(book,member,timezone,active)
                    SELECT target,id,timezone,id='me' OR coalesce(id=ANY(prior_members),false)
                    FROM jsonb_to_recordset(people) AS u(id text,member boolean,timezone text) WHERE u.member;
                IF NOT EXISTS(SELECT FROM public.book_members WHERE book=target AND member='me') THEN
                    RAISE EXCEPTION 'Missing owner';
                END IF;
            END $$
            SQL);
        $this->addSql('REVOKE EXECUTE ON FUNCTION begin_book_restore(bytea) FROM "www-data"');
        $this->addSql('REVOKE ALL ON FUNCTION begin_full_restore(bytea,text,jsonb,boolean) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION begin_full_restore(bytea,text,jsonb,boolean) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a separate copy from a verified backup.');
    }
}

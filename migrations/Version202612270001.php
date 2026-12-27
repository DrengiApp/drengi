<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612270001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE debt_links (
                book text NOT NULL DEFAULT current_setting('drengi.book'), account text NOT NULL,
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), UNIQUE(book,account),
                FOREIGN KEY(book,account) REFERENCES objects(book,id) ON DELETE CASCADE,
                notes boolean NOT NULL, issuer boolean NOT NULL, state text NOT NULL,
                ticket text UNIQUE, expires timestamptz,
                partner uuid UNIQUE REFERENCES debt_links(id) ON DELETE CASCADE DEFERRABLE INITIALLY DEFERRED,
                mapping jsonb NOT NULL DEFAULT '{"number":0,"issuer":false,"pairs":[]}',
                origin text, digest text UNIQUE, box text, protocol integer,
                due timestamptz, lease uuid, checked timestamptz, issue text,
                replica jsonb, summary jsonb, etag text, pending_mark jsonb, mark_issue text,
                CHECK (state IN ('invite','local','join','verify','active')),
                CHECK ((state='local')=(partner IS NOT NULL) AND id IS DISTINCT FROM partner),
                CHECK ((state IN ('invite','join','verify'))=(expires IS NOT NULL)),
                CHECK ((state IN ('join','verify','active'))=(origin IS NOT NULL AND digest IS NOT NULL AND box IS NOT NULL))
            )
            SQL);
        $this->addSql('CREATE INDEX debt_pending ON debt_links(due) WHERE due IS NOT NULL');
        // Only our own confirmations survive unlinking. Peer data lives exclusively on the link.
        $this->addSql(<<<'SQL'
            CREATE TABLE debt_marks (
                book text NOT NULL DEFAULT current_setting('drengi.book'), account text NOT NULL,
                FOREIGN KEY(book,account) REFERENCES objects(book,id) ON DELETE CASCADE,
                request uuid NOT NULL DEFAULT gen_random_uuid(), PRIMARY KEY(book,request),
                created timestamptz NOT NULL DEFAULT clock_timestamp(), through timestamptz NOT NULL,
                amounts jsonb NOT NULL CHECK (jsonb_typeof(amounts)='array')
            )
            SQL);
        $this->addSql('CREATE INDEX debt_confirmations ON debt_marks(book,account,created)');
        foreach (['debt_links','debt_marks'] as $table) {
            $this->addSql("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            $this->addSql("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            $this->addSql("CREATE POLICY book_scope ON $table USING (book=current_setting('drengi.book',true))");
            $this->addSql("GRANT SELECT, INSERT ON $table TO \"www-data\"");
        }
        $this->addSql('GRANT UPDATE, DELETE ON debt_links TO "www-data"');
        // No book or account identifiers in shared URLs. Route by a single, typed capability.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION debt_route(secret text, invitation boolean) RETURNS TABLE(book text,id uuid)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
                SELECT d.book,d.id FROM public.debt_links d
                WHERE CASE WHEN invitation THEN d.ticket=secret AND d.expires>now() ELSE d.digest=secret END
            $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION debt_route(text,boolean) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION debt_route(text,boolean) TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW debt_partners WITH (security_barrier=true) AS
                SELECT a.id,b.book FROM public.debt_links a JOIN public.debt_links b ON b.id=a.partner AND b.partner=a.id
                WHERE a.book=current_setting('drengi.book',true) AND b.book<>a.book AND a.notes=b.notes
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW next_debt_sync WITH (security_barrier=true) AS
                SELECT book,id FROM public.debt_links WHERE due<=now() ORDER BY due LIMIT 1
            SQL);
        $this->addSql('GRANT SELECT ON debt_partners,next_debt_sync TO "www-data"');
        // Includes archiving a containing folder and moving a branch under a hidden parent.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION unlink_hidden_debts() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                IF EXISTS(WITH RECURSIVE parents AS (
                    SELECT NEW.parent AS id UNION SELECT o.parent FROM public.objects o JOIN parents p ON o.id=p.id
                    WHERE o.book=NEW.book)
                    SELECT FROM parents p LEFT JOIN public.objects o ON o.id=p.id AND o.book=NEW.book WHERE NEW.hidden OR o.hidden)
                THEN
                    WITH RECURSIVE branch AS (
                        SELECT NEW.id AS id UNION SELECT o.id FROM public.objects o JOIN branch b ON o.parent=b.id WHERE o.book=NEW.book)
                    DELETE FROM public.debt_links WHERE book=NEW.book AND account IN (SELECT id FROM branch);
                END IF;
                RETURN NULL;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER unlink_hidden_debts AFTER UPDATE OF hidden,parent ON objects FOR EACH ROW
                WHEN (NEW.debt AND (NEW.hidden OR NEW.parent IS DISTINCT FROM OLD.parent))
                EXECUTE FUNCTION unlink_hidden_debts()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM debt_links UNION ALL SELECT 1 FROM debt_marks LIMIT 1'),
            'В базе есть взаиморасчёты или подтверждения.');
        $this->addSql('DROP TRIGGER unlink_hidden_debts ON objects');
        $this->addSql('DROP FUNCTION unlink_hidden_debts(),debt_route(text,boolean)');
        $this->addSql('DROP VIEW next_debt_sync,debt_partners');
        $this->addSql('DROP TABLE debt_links,debt_marks');
    }
}

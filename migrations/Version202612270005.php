<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612270005 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // A transaction survives replacement of its lines. A restored budget does not.
        $this->addSql(<<<'SQL'
            CREATE TABLE operation_links (
                book text NOT NULL REFERENCES books ON DELETE CASCADE, op text NOT NULL,
                target_book text NOT NULL DEFAULT current_setting('drengi.book') REFERENCES books ON DELETE CASCADE,
                target_op text NOT NULL, target_generation uuid,
                PRIMARY KEY(book,op,target_book,target_op),
                CHECK (book<>target_book OR op<>target_op),
                CHECK ((book=target_book)=(target_generation IS NULL))
            )
            SQL);
        $this->addSql('CREATE INDEX incoming_links ON operation_links(target_book,target_op)');
        $this->addSql('ALTER TABLE operation_links ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE operation_links FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY outgoing ON operation_links USING (book=current_setting('drengi.book',true)
                AND (target_book=book OR target_book IN (SELECT book FROM public.my_books)))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY incoming ON operation_links FOR SELECT USING (
                target_book=current_setting('drengi.book',true) AND book IN (SELECT book FROM public.my_books))
            SQL);
        $this->addSql('GRANT SELECT, INSERT, DELETE ON operation_links TO "www-data"');
        // Only the requested summary is visible across books. A bearer key has no web session.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION operation_target(b text, o text)
                RETURNS TABLE (book text, generation uuid, address text, title text, kind text, moment timestamptz,
                    account text, article text, note text, minor text, asset json)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
                WITH lines AS (
                    SELECT e.*, max(e.moment) OVER () AS latest,
                        sum(e.minor) OVER () AS total, min(e.asset) OVER ()=max(e.asset) OVER () AS same_asset,
                        min(e.ref) OVER ()=max(e.ref) OVER () AS same_ref,
                        min(e.account) OVER ()=max(e.account) OVER () AS same_account,
                        min(e.note) OVER ()=max(e.note) OVER () AS same_note
                    FROM public.entries e WHERE e.book=b AND e.op=o AND e.kind<>'opening'
                        AND (b=current_setting('drengi.book',true) OR b IN (SELECT book FROM public.my_books))
                )
                SELECT k.book,k.generation,(SELECT a.address FROM public.book_addresses a WHERE a.book=b ORDER BY slot DESC LIMIT 1),
                    k.name,l.kind,l.latest,CASE WHEN l.same_account OR l.kind IN ('transfer','exchange') THEN c.name END,
                    CASE WHEN l.same_ref THEN r.name END,CASE WHEN l.same_note THEN left(l.note,140) END,
                    CASE WHEN l.kind IN ('transfer','exchange') THEN l.minor WHEN l.same_asset THEN l.total END::text,
                    json_build_object('code',u.code,'name',u.name,'scale',u.scale)
                FROM lines l JOIN public.books k ON k.book=l.book
                JOIN public.objects c ON c.book=l.book AND c.id=l.account
                LEFT JOIN public.objects r ON r.book=l.book AND r.id=l.ref
                JOIN public.assets u ON u.book=l.book AND u.id=l.asset
                ORDER BY l.kind IN ('transfer','exchange') DESC,l.minor<0 DESC,l.id LIMIT 1
            $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION operation_target(text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION operation_target(text,text) TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION clear_operation_links() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            BEGIN
                IF TG_TABLE_NAME='books' THEN
                    DELETE FROM public.operation_links WHERE book=NEW.book OR target_book=NEW.book;
                ELSE
                    DELETE FROM public.operation_links WHERE (book,op)=(NEW.book,NEW.op)
                        OR (target_book,target_op)=(NEW.book,NEW.op);
                END IF;
                RETURN NULL;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION clear_operation_links() FROM PUBLIC');
        $this->addSql(<<<'SQL'
            CREATE TRIGGER clear_book_links AFTER UPDATE OF generation ON books
                FOR EACH ROW WHEN (OLD.generation<>NEW.generation) EXECUTE FUNCTION clear_operation_links()
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER clear_void_links AFTER INSERT ON history
                FOR EACH ROW WHEN (NEW.action='void') EXECUTE FUNCTION clear_operation_links()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Operation links belong to the ledger.');
    }
}

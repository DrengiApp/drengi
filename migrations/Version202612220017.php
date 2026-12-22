<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220017 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Freeze the old display default on each membership before the shared setting goes away.
        $this->addSql(<<<'SQL'
            UPDATE book_members m SET timezone=b.timezone FROM books b
            WHERE b.book=m.book AND (m.timezone='book' OR (m.timezone IS NULL AND m.user_id IS NOT NULL))
            SQL);
        $this->addSql("ALTER TABLE book_members ADD CHECK(timezone<>'book')");
        // Old dates were inclusive. Convert the following local midnight before subtracting a second.
        $this->addSql(<<<'SQL'
            ALTER TABLE objects ALTER COLUMN through TYPE timestamptz(0)
                USING (through::timestamp AT TIME ZONE 'UTC')
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE objects o SET through=(((o.through AT TIME ZONE 'UTC')+interval '1 day')
                AT TIME ZONE b.timezone)-interval '1 second'
            FROM books b WHERE b.book=o.book AND o.through IS NOT NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW rate_plan WITH (security_barrier=true) AS
              WITH requested AS (
                SELECT i.series,i.kind,i.bank,a.auto_rate,a.id,a.book,
                  coalesce(r.method,CASE WHEN a.auto_rate THEN 'market' ELSE 'manual' END) AS method
                FROM assets a JOIN instruments i ON i.id=a.instrument
                LEFT JOIN LATERAL (SELECT method FROM rate_rules
                  WHERE book=a.book AND asset=a.id AND day<=timezone('UTC',now())::date ORDER BY day DESC LIMIT 1) r ON true
                WHERE i.series<>'EUR'
              )
              SELECT series,CASE WHEN series='MTL' THEN 'stellar'
                     WHEN kind IN ('native','token') AND series<>'XAU' THEN 'crypto' ELSE 'fiat' END AS source
              FROM requested a WHERE method='market' OR (
                NOT EXISTS (SELECT FROM rate_sync s WHERE s.code=a.series) AND
                (a.auto_rate OR EXISTS (SELECT FROM rate_rules r WHERE r.book=a.book AND r.asset=a.id AND r.method='market')))
              UNION
              SELECT bank||':'||series,'fiat' FROM requested a WHERE method='bank' OR (
                NOT EXISTS (SELECT FROM rate_sync s WHERE s.code=a.bank||':'||a.series)
                AND EXISTS (SELECT FROM rate_rules r WHERE r.book=a.book AND r.asset=a.id AND r.method='bank'))
            SQL);
        $this->addSql('DROP FUNCTION create_import_book(text,text,text,text,jsonb)');
        $this->addSql('DROP FUNCTION create_book(text,text,text)');
        $this->addSql('ALTER TABLE books DROP COLUMN timezone');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION create_book(title text, profile text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target_book text := current_setting('drengi.book');
                    owner_id uuid;
            BEGIN
                SELECT user_id INTO STRICT owner_id FROM public.sessions
                    WHERE digest=current_setting('drengi.session') AND expires>now();
                INSERT INTO public.books(book,name) VALUES (target_book,title);
                INSERT INTO public.objects(book,id,kind,name) VALUES (target_book,'me','author',profile);
                INSERT INTO public.book_members(book,member,user_id,admin) VALUES (target_book,'me',owner_id,true);
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION create_book(text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION create_book(text,text) TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION create_import_book(title text, profile text, creator text, people jsonb)
            RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target text := current_setting('drengi.book');
            BEGIN
                PERFORM public.create_book(title,profile);
                IF creator<>'me' THEN
                    UPDATE public.objects SET id=creator WHERE book=target AND id='me';
                    UPDATE public.book_members SET member=creator WHERE book=target AND member='me';
                END IF;
                INSERT INTO public.book_members(book,member,active)
                    SELECT target,id,false FROM jsonb_to_recordset(people)
                    AS u(id text,member boolean) WHERE u.member AND id<>creator;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION create_import_book(text,text,text,jsonb) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION create_import_book(text,text,text,jsonb) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('A UTC instant cannot be restored to an unambiguous date.');
    }
}

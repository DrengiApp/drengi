<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240010 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Preserve existing deadlines, including the three-minute window for unredeemed codes.
        $this->addSql('ALTER TABLE oauth_grants RENAME COLUMN offline TO duration');
        $this->addSql(<<<'SQL'
            ALTER TABLE oauth_grants ALTER COLUMN duration TYPE text USING CASE WHEN duration THEN '30d' ELSE 'once' END,
                ADD CHECK (duration IN ('once','30d','180d','until_revoked'))
            SQL);
        $this->addSql('GRANT SELECT(duration,access_until) ON oauth_grants TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION oauth_exchange(caller text, target text, ticket text, callback text, proof text,
                want_offline boolean, new_access text, new_refresh text)
            RETURNS TABLE(ttl integer, offline boolean)
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE g public.oauth_grants%ROWTYPE;
                    renewing boolean := callback IS NULL;
            BEGIN
                SELECT * INTO g FROM public.oauth_grants x WHERE x.client=caller AND x.resource=target
                    AND CASE WHEN renewing THEN x.key_id=(SELECT key_id FROM public.oauth_refreshes WHERE digest=ticket)
                        ELSE x.code_digest=ticket AND x.redirect_uri=callback AND x.challenge=proof END
                    FOR UPDATE;
                IF NOT FOUND OR g.expires<=clock_timestamp() OR (want_offline AND g.duration='once') THEN RETURN; END IF;
                IF (renewing AND g.refresh_digest IS DISTINCT FROM ticket)
                    OR (NOT renewing AND g.access_digest IS NOT NULL) THEN
                    DELETE FROM public.api_keys WHERE id=g.key_id;
                    RETURN;
                END IF;
                IF NOT renewing THEN
                    g.expires := CASE g.duration
                        WHEN 'once' THEN clock_timestamp()+interval '15 minutes'
                        WHEN '30d' THEN clock_timestamp()+interval '30 days'
                        WHEN '180d' THEN clock_timestamp()+interval '180 days'
                        WHEN 'until_revoked' THEN 'infinity'::timestamptz END;
                END IF;
                offline := g.duration<>'once';
                IF offline THEN
                    INSERT INTO public.oauth_refreshes VALUES(new_refresh,g.key_id);
                END IF;
                g.access_until := least(g.expires,clock_timestamp()+interval '15 minutes');
                UPDATE public.oauth_grants SET access_digest=new_access,
                    refresh_digest=CASE WHEN offline THEN new_refresh END,
                    access_until=g.access_until,expires=g.expires WHERE key_id=g.key_id;
                RETURN QUERY SELECT least(900,ceil(extract(epoch FROM g.access_until-clock_timestamp()))::integer),offline;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION oauth_extend(grant_id text, previous bigint, period text) RETURNS boolean
            LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
                UPDATE public.oauth_grants g SET duration=period,
                    expires=CASE period WHEN '180d' THEN clock_timestamp()+interval '180 days'
                        WHEN 'until_revoked' THEN 'infinity'::timestamptz END
                FROM public.api_keys k
                WHERE k.id=g.key_id AND k.id::text=grant_id AND k.book=current_setting('drengi.book',true)
                    AND k.member=current_setting('drengi.member',true) AND period IN ('180d','until_revoked')
                    AND g.refresh_digest IS NOT NULL AND g.expires>clock_timestamp()
                    AND floor(extract(epoch FROM g.expires))=previous
                RETURNING true
            $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION oauth_extend(text,bigint,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION oauth_extend(text,bigint,text) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('The old OAuth schema cannot preserve the selected grant durations.');
    }
}

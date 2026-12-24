<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240009 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // One API identity for the whole grant. Existing membership, archive and revocation rules cascade.
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_grants (
                key_id uuid PRIMARY KEY REFERENCES api_keys ON DELETE CASCADE,
                consent text NOT NULL UNIQUE, client text NOT NULL, resource text NOT NULL,
                redirect_uri text NOT NULL, challenge text NOT NULL, offline boolean NOT NULL,
                code_digest text NOT NULL UNIQUE, access_digest text UNIQUE, refresh_digest text,
                access_until timestamptz, expires timestamptz NOT NULL DEFAULT now()+interval '3 minutes'
            )
            SQL);
        $this->addSql('ALTER TABLE oauth_grants ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE oauth_grants FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY grant_owner ON oauth_grants USING (
                key_id IN (SELECT id FROM public.api_keys))
                WITH CHECK (key_id IN (SELECT id FROM public.api_keys WHERE member=current_setting('drengi.member')))
            SQL);
        $this->addSql(<<<'SQL'
            GRANT SELECT(key_id,redirect_uri,expires),
                INSERT(key_id,consent,client,resource,redirect_uri,challenge,offline,code_digest)
                ON oauth_grants TO "www-data"
            SQL);
        // Keep spent digests until the grant expires so a replay can retire the entire family.
        $this->addSql(<<<'SQL'
            CREATE TABLE oauth_refreshes (
                digest text PRIMARY KEY, key_id uuid NOT NULL REFERENCES oauth_grants ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX oauth_refresh_key ON oauth_refreshes(key_id)');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION oauth_exchange(caller text, target text, ticket text, callback text, proof text,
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
                IF NOT FOUND OR g.expires<=clock_timestamp() OR (want_offline AND NOT g.offline) THEN RETURN; END IF;
                IF (renewing AND g.refresh_digest IS DISTINCT FROM ticket)
                    OR (NOT renewing AND g.access_digest IS NOT NULL) THEN
                    DELETE FROM public.api_keys WHERE id=g.key_id;
                    RETURN;
                END IF;
                IF NOT renewing THEN
                    g.expires := clock_timestamp()+CASE WHEN g.offline THEN interval '30 days' ELSE interval '15 minutes' END;
                END IF;
                IF g.offline THEN
                    INSERT INTO public.oauth_refreshes VALUES(new_refresh,g.key_id);
                END IF;
                UPDATE public.oauth_grants SET access_digest=new_access,
                    refresh_digest=CASE WHEN g.offline THEN new_refresh END,
                    access_until=least(g.expires,clock_timestamp()+interval '15 minutes'),expires=g.expires
                    WHERE key_id=g.key_id;
                RETURN QUERY SELECT least(900,ceil(extract(epoch FROM g.expires-clock_timestamp()))::integer),g.offline;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION oauth_revoke(caller text, ticket text) RETURNS void
            LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
                DELETE FROM public.api_keys k USING public.oauth_grants g WHERE k.id=g.key_id AND g.client=caller
                    AND (g.access_digest=ticket OR g.key_id=(SELECT key_id FROM public.oauth_refreshes WHERE digest=ticket))
            $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION oauth_key(ticket text, target text) RETURNS text
            LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
                SELECT k.digest FROM public.oauth_grants g JOIN public.api_keys k ON k.id=g.key_id
                    WHERE g.access_digest=ticket AND g.resource=target AND g.access_until>clock_timestamp()
                        AND k.book=current_setting('drengi.book',true)
            $$
            SQL);
        foreach (['oauth_exchange(text,text,text,text,text,boolean,text,text)','oauth_revoke(text,text)','oauth_key(text,text)'] as $function) {
            $this->addSql("REVOKE ALL ON FUNCTION $function FROM PUBLIC");
            $this->addSql('GRANT EXECUTE ON FUNCTION '.$function.' TO "www-data"');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION oauth_exchange(text,text,text,text,text,boolean,text,text),oauth_revoke(text,text),oauth_key(text,text)');
        $this->addSql('DELETE FROM api_keys WHERE id IN (SELECT key_id FROM oauth_grants)');
        $this->addSql('DROP TABLE oauth_refreshes,oauth_grants');
    }
}

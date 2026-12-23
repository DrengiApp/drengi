<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230010 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // For new keys both defaults use the same transaction timestamp. Older keys may have unrecorded reads.
        $this->addSql('ALTER TABLE api_keys ADD COLUMN last_used_at timestamptz,
            ADD COLUMN tracked_since timestamptz NOT NULL DEFAULT now()');
        $this->addSql(<<<'SQL'
            UPDATE api_keys k SET last_used_at=h.changed
            FROM (SELECT book,api_key_id,max(changed) AS changed FROM history
                WHERE api_key_id IS NOT NULL GROUP BY book,api_key_id) h
            WHERE (k.book,k.id)=(h.book,h.api_key_id)
            SQL);
        $this->addSql('GRANT SELECT(last_used_at,tracked_since) ON api_keys TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION record_api_key_use(key_digest text) RETURNS void
            LANGUAGE sql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
                UPDATE public.api_keys SET last_used_at=statement_timestamp()
                WHERE digest=key_digest AND (last_used_at IS NULL OR last_used_at<date_trunc('second',statement_timestamp()))
            $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION record_api_key_use(text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION record_api_key_use(text) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION record_api_key_use(text)');
        $this->addSql('ALTER TABLE api_keys DROP COLUMN last_used_at, DROP COLUMN tracked_since');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240005 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // NULL book is the installation. A local row without its own key can only restrict shared use.
        $this->addSql(<<<'SQL'
            CREATE TABLE ai_connections (
                book text UNIQUE NULLS NOT DISTINCT REFERENCES books ON DELETE CASCADE,
                version uuid NOT NULL DEFAULT gen_random_uuid(), provider uuid NOT NULL DEFAULT gen_random_uuid(),
                base text, model text, voice text, box text,
                telegram boolean NOT NULL, receipts boolean NOT NULL,
                CHECK ((book IS NOT NULL AND num_nonnulls(base,model,voice,box)=0)
                    OR num_nonnulls(base,model,voice,box)=4)
            )
            SQL);
        $this->addSql('ALTER TABLE ai_connections ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE ai_connections FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY manage_ai ON ai_connections USING (
                (book IS NULL AND EXISTS(SELECT FROM public.installation_owner WHERE confirmed))
                OR (book=current_setting('drengi.book',true) AND EXISTS(
                    SELECT FROM public.my_books m WHERE m.book=ai_connections.book AND m.admin
                        AND m.member=current_setting('drengi.member',true))))
            SQL);
        $this->addSql('GRANT SELECT, INSERT, UPDATE, DELETE ON ai_connections TO "www-data"');
        $this->addSql('ALTER TABLE telegram_access ADD COLUMN ai_version uuid, ADD COLUMN excluded boolean NOT NULL DEFAULT false');
        $this->addSql('GRANT INSERT(ai_version),UPDATE(ai_version) ON telegram_access TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW shared_ai WITH (security_barrier=true) AS
                SELECT base,telegram,receipts FROM public.ai_connections WHERE book IS NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW effective_ai WITH (security_barrier=true) AS
                SELECT c.version,c.provider,c.base,c.book IS NULL AS shared,c.box,c.model,c.voice,
                    c.telegram AND coalesce(b.telegram,true) AS telegram,
                    c.receipts AND coalesce(b.receipts,true) AS receipts
                FROM public.ai_connections c LEFT JOIN public.ai_connections b ON b.book=current_setting('drengi.book',true)
                WHERE c.box IS NOT NULL AND c.book IS NOT DISTINCT FROM CASE WHEN b.box IS NOT NULL THEN b.book END
            SQL);
        $this->addSql('GRANT SELECT ON shared_ai TO "www-data"');
        $this->addSql('GRANT SELECT(provider,base,shared,telegram,receipts) ON effective_ai TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW telegram_ai WITH (security_barrier=true) AS
                SELECT c.version,c.base,c.model,c.voice,c.box,c.shared FROM public.effective_ai c
                JOIN public.telegram_access a ON a.ai_version=c.provider AND a.permission IS NOT NULL AND NOT a.excluded
                JOIN public.telegram_links l USING(user_id)
                JOIN public.installation_telegram i ON i.bot_id=l.bot_id AND i.chat_box IS NOT NULL
                WHERE c.telegram AND a.book=current_setting('drengi.book',true) AND a.member=current_setting('drengi.member',true)
                    AND l.bot_id::text=current_setting('drengi.bot',true) AND l.chat_id::text=current_setting('drengi.chat',true)
            SQL);
        $this->addSql('GRANT SELECT ON telegram_ai TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW telegram_ai,effective_ai,shared_ai');
        $this->addSql('ALTER TABLE telegram_access DROP COLUMN ai_version, DROP COLUMN excluded');
        $this->addSql('DROP TABLE ai_connections');
    }
}

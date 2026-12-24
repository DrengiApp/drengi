<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240015 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ai_connections ADD COLUMN receipt_items boolean NOT NULL DEFAULT false');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW shared_ai WITH (security_barrier=true) AS
                SELECT base,telegram,receipts,receipt_items AS "receiptItems" FROM public.ai_connections WHERE book IS NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW effective_ai WITH (security_barrier=true) AS
                SELECT c.version,c.provider,c.base,c.book IS NULL AS shared,c.box,c.model,c.voice,
                    c.telegram AND coalesce(b.telegram,true) AS telegram,
                    c.receipts AND coalesce(b.receipts,true) AS receipts,
                    c.receipt_items AND coalesce(b.receipt_items,true) AS "receiptItems"
                FROM public.ai_connections c LEFT JOIN public.ai_connections b ON b.book=current_setting('drengi.book',true)
                WHERE c.box IS NOT NULL AND c.book IS NOT DISTINCT FROM CASE WHEN b.box IS NOT NULL THEN b.book END
            SQL);
        $this->addSql('GRANT SELECT("receiptItems") ON effective_ai TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW receipt_ai WITH (security_barrier=true) AS
                SELECT c.version,c.base,c.model,c.voice,c.box,c.shared,c.receipts,c."receiptItems" FROM public.effective_ai c
                WHERE (c.receipts OR c."receiptItems") AND EXISTS (
                    SELECT FROM public.receipts r JOIN public.book_members m ON m.book=r.book AND m.member=r.queued_by
                    WHERE r.book=current_setting('drengi.book',true) AND r.queued_by=current_setting('drengi.member',true)
                        AND m.active AND r.lease::text=current_setting('drengi.receipt_lease',true) AND NOT r.completed)
            SQL);
        $this->addSql('GRANT SELECT ON receipt_ai TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing receipt analysis permissions would discard budget decisions.');
    }
}

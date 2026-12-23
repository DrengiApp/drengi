<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // A connection check issued before this migration must never start returning financial data.
        $this->addSql("ALTER TABLE api_keys ADD COLUMN scope text NOT NULL DEFAULT 'identity'
            CHECK (scope IN ('identity','balances','ledger'))");
        $this->addSql('GRANT SELECT(scope), INSERT(scope) ON api_keys TO "www-data"');
        // Only discovery has an empty route budget. The unique digest still selects one active membership.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW api_identity WITH (security_barrier=true) AS
                SELECT k.id,k.name,k.member,b.name AS budget,o.name AS profile,u.service,
                    k.book,k.scope,m.admin,m.timezone
                FROM public.api_keys k JOIN public.books b USING(book)
                JOIN public.book_members m USING(book,member) JOIN public.app_users u ON u.id=m.user_id
                JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
                WHERE k.digest=current_setting('drengi.api_key',true)
                    AND current_setting('drengi.book',true) IN ('',k.book)
                    AND m.active AND o.kind='author'
            SQL);
        $this->addSql('CREATE INDEX history_by_book ON history(book,version)');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('A downgrade would discard key permissions.');
    }
}

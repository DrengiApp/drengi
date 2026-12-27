<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612270003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE api_keys ADD COLUMN settlements boolean NOT NULL DEFAULT false
            CHECK (NOT settlements OR scope='ledger')");
        $this->addSql('GRANT SELECT(settlements), INSERT(settlements) ON api_keys TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW api_identity WITH (security_barrier=true) AS
                SELECT k.id,k.name,k.member,b.name AS budget,o.name AS profile,u.service,
                    k.book,k.scope,m.admin,m.timezone,array_to_json(k.writes) AS writes,
                    array_to_json(k.catalog_writes) AS "catalogWrites",k.settlements
                FROM public.api_keys k JOIN public.books b USING(book)
                JOIN public.book_members m USING(book,member) JOIN public.app_users u ON u.id=m.user_id
                JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
                WHERE k.digest=current_setting('drengi.api_key',true)
                    AND current_setting('drengi.book',true) IN ('',k.book)
                    AND m.active AND o.kind='author'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Downgrade would expose peer data to existing credentials.');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE api_keys DROP CONSTRAINT api_keys_scope_check,
                ADD CHECK (scope IN ('identity','catalog','balances','ledger')),
                ADD COLUMN writes text[] NOT NULL DEFAULT '{}',
                ADD CHECK (writes <@ ARRAY['create','update','void'] AND
                    (scope='ledger' OR (scope<>'identity' AND writes <@ ARRAY['create']) OR cardinality(writes)=0))
            SQL);
        $this->addSql('GRANT SELECT(writes), INSERT(writes) ON api_keys TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW api_identity WITH (security_barrier=true) AS
                SELECT k.id,k.name,k.member,b.name AS budget,o.name AS profile,u.service,
                    k.book,k.scope,m.admin,m.timezone,array_to_json(k.writes) AS writes
                FROM public.api_keys k JOIN public.books b USING(book)
                JOIN public.book_members m USING(book,member) JOIN public.app_users u ON u.id=m.user_id
                JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
                WHERE k.digest=current_setting('drengi.api_key',true)
                    AND current_setting('drengi.book',true) IN ('',k.book)
                    AND m.active AND o.kind='author'
            SQL);
        // Retain attribution after revocation. A restored archive cannot replay an old request.
        $this->addSql('ALTER TABLE history ADD COLUMN api_key_id uuid');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('A downgrade would discard API permissions and attribution.');
    }
}

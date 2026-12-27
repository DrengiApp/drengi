<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612270004 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // A v1 ticket or remote credential cannot negotiate the new protocol. Local links stay in place.
        $this->addSql("DELETE FROM debt_links WHERE state<>'local'");
        $this->addSql('DROP VIEW debt_partners');
        $this->addSql('ALTER TABLE debt_links ADD COLUMN scope text, ADD COLUMN created_by text');
        $this->addSql(<<<'SQL'
            UPDATE debt_links d SET scope=CASE WHEN notes THEN 'notes' ELSE 'history' END,
                mapping=CASE WHEN issuer=(mapping->>'issuer')::boolean THEN coalesce((
                    SELECT jsonb_agg(jsonb_build_object('own',p->>(CASE WHEN issuer THEN 0 ELSE 1 END),
                        'peer',p->>(CASE WHEN issuer THEN 1 ELSE 0 END)))
                    FROM jsonb_array_elements(d.mapping->'pairs') p
                ),'[]') ELSE '[]' END
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE debt_links DROP COLUMN notes,
                ALTER COLUMN created_by SET DEFAULT current_setting('drengi.member'),
                ALTER COLUMN scope SET NOT NULL, ADD CHECK (scope IN ('history','notes','balances')),
                ALTER COLUMN mapping SET DEFAULT '[]', ADD CHECK (jsonb_typeof(mapping)='array')
            SQL);
        $this->addSql('ALTER TABLE debt_links RENAME COLUMN etag TO revision');
        $this->addSql(<<<'SQL'
            CREATE VIEW debt_partners WITH (security_barrier=true) AS
                SELECT a.id,b.book FROM public.debt_links a JOIN public.debt_links b ON b.id=a.partner AND b.partner=a.id
                WHERE a.book=current_setting('drengi.book',true) AND b.book<>a.book AND a.scope=b.scope
            SQL);
        $this->addSql('GRANT SELECT ON debt_partners TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE POLICY admin_links ON debt_links AS RESTRICTIVE FOR INSERT TO "www-data"
                WITH CHECK (public.book_admin() AND created_by=current_setting('drengi.member',true))
            SQL);
        // This local identifier stays out of portable archives and never crosses the wire.
        $this->addSql('ALTER TABLE debt_marks ADD COLUMN link_id uuid');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('An older version cannot enforce the agreed sharing scope.');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240013 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE receipts (
                book text NOT NULL DEFAULT current_setting('drengi.book') REFERENCES books ON DELETE CASCADE,
                id uuid NOT NULL, created timestamptz NOT NULL DEFAULT now(), buyer text NOT NULL,
                source text NOT NULL, fiscal text, digest text, evidence jsonb, data jsonb NOT NULL,
                op text, op_version bigint, revision integer NOT NULL DEFAULT 1,
                completed boolean NOT NULL DEFAULT false, issue text NOT NULL DEFAULT '',
                due timestamptz, queued_by text, lease uuid, attempts integer NOT NULL DEFAULT 0,
                PRIMARY KEY(book,id), UNIQUE(book,fiscal), UNIQUE(book,op), UNIQUE(book,digest),
                CHECK (due IS NULL OR queued_by IS NOT NULL),
                CHECK (revision>0 AND isfinite(created) AND length(source)<=32000 AND length(issue)<=2000),
                CHECK (jsonb_typeof(data)='object' AND jsonb_typeof(data->'items')='array')
            )
            SQL);
        $this->addSql('CREATE INDEX receipt_inbox ON receipts(book,completed,created DESC)');
        $this->addSql('CREATE INDEX receipt_pending ON receipts(due) WHERE due IS NOT NULL');
        $this->addSql(<<<'SQL'
            CREATE TABLE receipt_rules (
                book text NOT NULL DEFAULT current_setting('drengi.book') REFERENCES books ON DELETE CASCADE,
                id text NOT NULL, shop text NOT NULL, name text NOT NULL, unit text NOT NULL,
                ref text NOT NULL, template text NOT NULL, PRIMARY KEY(book,id),
                CHECK (length(id)=64 AND length(shop)<=500 AND length(name)<=500
                    AND length(unit)<=50 AND length(ref)<=160 AND length(template)<=1500)
            )
            SQL);
        $this->addSql('CREATE INDEX rules_by_shop ON receipt_rules(book,shop)');
        foreach (['receipts','receipt_rules'] as $table) {
            $this->addSql("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            $this->addSql("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            $this->addSql("CREATE POLICY book_scope ON $table USING (book=current_setting('drengi.book',true))");
            $this->addSql("GRANT SELECT, INSERT, UPDATE, DELETE ON $table TO \"www-data\"");
        }
        // Workers discover one pending ID. Reading the source and changing the ledger require the usual book context.
        $this->addSql(<<<'SQL'
            CREATE VIEW next_receipt WITH (security_barrier=true) AS
                SELECT book,id,queued_by FROM public.receipts WHERE due<=now() ORDER BY due LIMIT 1
            SQL);
        $this->addSql('GRANT SELECT ON next_receipt TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW next_receipt');
        $this->addSql('DROP TABLE receipt_rules,receipts');
    }
}

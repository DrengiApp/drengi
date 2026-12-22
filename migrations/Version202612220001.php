<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            DO $$ BEGIN
                IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname='www-data') THEN
                    CREATE ROLE "www-data" LOGIN;
                END IF;
                EXECUTE format('REVOKE ALL ON DATABASE %I FROM PUBLIC', current_database());
                EXECUTE format('GRANT CONNECT ON DATABASE %I TO "www-data"', current_database());
            END $$
            SQL);
        $this->addSql('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
        $this->addSql('GRANT USAGE ON SCHEMA public TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE TABLE books (
                book text PRIMARY KEY, name text NOT NULL, timezone text NOT NULL,
                imported_through date, movements integer NOT NULL DEFAULT 0, controls integer NOT NULL DEFAULT 0
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE assets (
                book text NOT NULL REFERENCES books, id text NOT NULL, name text NOT NULL, code text NOT NULL,
                scale smallint NOT NULL CHECK (scale BETWEEN 0 AND 18), crypto boolean NOT NULL,
                hidden boolean NOT NULL, main boolean NOT NULL DEFAULT false, position integer NOT NULL,
                PRIMARY KEY (book,id)
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX base_asset ON assets(book) WHERE main');
        $this->addSql(<<<'SQL'
            CREATE TABLE icons (
                book text NOT NULL REFERENCES books, id text NOT NULL, png text NOT NULL, PRIMARY KEY(book,id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE objects (
                book text NOT NULL REFERENCES books, id text NOT NULL, kind text NOT NULL
                    CHECK (kind IN ('account','folder','source','category','tag','author')),
                name text NOT NULL, parent text, position integer NOT NULL DEFAULT 0, hidden boolean NOT NULL DEFAULT false,
                debt boolean NOT NULL DEFAULT false, excluded boolean NOT NULL DEFAULT false, icon text,
                preferred text, allowed text[] NOT NULL DEFAULT '{}', through date,
                PRIMARY KEY (book,id),
                FOREIGN KEY (book,parent) REFERENCES objects (book,id) DEFERRABLE INITIALLY DEFERRED,
                FOREIGN KEY (book,icon) REFERENCES icons (book,id),
                FOREIGN KEY (book,preferred) REFERENCES assets (book,id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE entries (
                id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, book text NOT NULL REFERENCES books,
                op text NOT NULL, original text, wall timestamp(0) NOT NULL, moment timestamptz(0) NOT NULL,
                zone text NOT NULL, kind text NOT NULL CHECK(kind IN ('opening','expense','income','transfer','exchange')),
                account text NOT NULL, ref text, asset text NOT NULL, minor bigint NOT NULL,
                note text NOT NULL, tags text[] NOT NULL, author text,
                UNIQUE(book,original),
                CHECK ((kind='expense' AND minor<0 AND ref IS NOT NULL)
                    OR (kind='income' AND minor>0 AND ref IS NOT NULL)
                    OR (kind IN ('exchange','transfer') AND minor<>0 AND ref IS NULL)
                    OR (kind='opening' AND ref IS NULL)),
                FOREIGN KEY(book,account) REFERENCES objects(book,id),
                FOREIGN KEY(book,ref) REFERENCES objects(book,id),
                FOREIGN KEY(book,author) REFERENCES objects(book,id),
                FOREIGN KEY(book,asset) REFERENCES assets(book,id)
            )
            SQL);
        $this->addSql('CREATE INDEX by_op ON entries(book,op)');
        $this->addSql('CREATE INDEX by_wall ON entries(book,wall,id)');
        $this->addSql('CREATE INDEX by_moment ON entries(book,moment,id)');
        $this->addSql('CREATE INDEX by_account ON entries(book,account,asset,wall)');
        $this->addSql('CREATE INDEX by_ref ON entries(book,ref,wall)');
        $this->addSql('CREATE INDEX by_asset ON entries(book,asset,wall)');
        $this->addSql(<<<'SQL'
            CREATE TABLE history (
                version bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY, book text NOT NULL REFERENCES books,
                op text NOT NULL, action text NOT NULL, actor text NOT NULL, changed timestamptz NOT NULL DEFAULT now(),
                reason text NOT NULL, prior jsonb, result jsonb,
                request uuid NOT NULL, fingerprint text NOT NULL, UNIQUE(book,request)
            )
            SQL);
        $this->addSql('CREATE INDEX by_version ON history(book,op,version)');
        $this->addSql('CREATE TABLE sessions (digest text PRIMARY KEY, expires timestamptz NOT NULL)');
        $this->addSql('GRANT SELECT ON books,assets,icons,objects,entries,history,sessions TO "www-data"');
        $this->addSql('GRANT INSERT ON history,objects,assets,entries,sessions TO "www-data"');
        $this->addSql('GRANT DELETE ON entries,sessions TO "www-data"');
        $this->addSql('GRANT UPDATE(preferred,allowed,through) ON objects TO "www-data"');
        foreach (['books','assets','icons','objects','entries','history'] as $table) {
            $this->addSql("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            $this->addSql("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            $this->addSql("CREATE POLICY book_scope ON $table USING (book=current_setting('drengi.book',true))");
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a separate copy from a verified backup.');
    }
}

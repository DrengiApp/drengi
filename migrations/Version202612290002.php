<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612290002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Set defaults separately so an upgrade cannot turn old accounts and books into new ones.
        $this->addSql('ALTER TABLE app_users ADD COLUMN created_at timestamptz');
        $this->addSql('ALTER TABLE app_users ALTER COLUMN created_at SET DEFAULT statement_timestamp()');
        $this->addSql('ALTER TABLE books ADD COLUMN created_at timestamptz,
            ADD COLUMN first_operation_at timestamptz, ADD COLUMN last_operation_at timestamptz');
        $this->addSql('ALTER TABLE books ALTER COLUMN created_at SET DEFAULT statement_timestamp()');
        // -infinity means already started before tracking, even if every operation was later voided.
        $this->addSql(<<<'SQL'
            UPDATE books b SET first_operation_at='-infinity'
            WHERE EXISTS (SELECT FROM entries e WHERE e.book=b.book AND e.kind<>'opening')
               OR EXISTS (SELECT FROM history h WHERE h.book=b.book AND h.action='create'
                          AND h.result->0->>'kind'<>'opening')
            SQL);
        $this->addSql('GRANT UPDATE(first_operation_at,last_operation_at) ON books TO "www-data"');

        // One timestamp per successful import. No book, user, filename or financial data.
        $this->addSql(<<<'SQL'
            CREATE TABLE installation_events (
                kind text NOT NULL CHECK (kind IN ('start','import')),
                recorded_at timestamptz NOT NULL DEFAULT statement_timestamp()
            )
            SQL);
        $this->addSql("INSERT INTO installation_events(kind) VALUES ('start')");
        $this->addSql('ALTER TABLE installation_events ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE installation_events FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY record_import ON installation_events FOR INSERT WITH CHECK (kind='import')");
        $this->addSql('GRANT INSERT(kind) ON installation_events TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW installation_activity WITH (security_barrier=true) AS
            WITH limits AS (
                SELECT statement_timestamp()-interval '24 hours' AS day_start,
                       statement_timestamp()-interval '168 hours' AS week_start
            )
            SELECT u.*,b.*,i.* FROM (
                SELECT count(*) FILTER (WHERE created_at>=day_start) AS "newUsersDay",
                       count(*) FILTER (WHERE created_at>=week_start) AS "newUsersWeek"
                FROM public.app_users CROSS JOIN limits WHERE NOT service
            ) u CROSS JOIN (
                SELECT count(*) FILTER (WHERE created_at>=day_start) AS "newBooksDay",
                       count(*) FILTER (WHERE created_at>=week_start) AS "newBooksWeek",
                       count(*) FILTER (WHERE last_operation_at>=day_start) AS "activeBooksDay",
                       count(*) FILTER (WHERE last_operation_at>=week_start) AS "activeBooksWeek",
                       count(*) FILTER (WHERE first_operation_at>=day_start) AS "startedBooksDay",
                       count(*) FILTER (WHERE first_operation_at>=week_start) AS "startedBooksWeek"
                FROM public.books CROSS JOIN limits
            ) b CROSS JOIN (
                SELECT count(*) FILTER (WHERE kind='import' AND recorded_at>=day_start) AS "importsDay",
                       count(*) FILTER (WHERE kind='import' AND recorded_at>=week_start) AS "importsWeek",
                       floor(extract(epoch FROM min(recorded_at) FILTER (WHERE kind='start')))::bigint AS "trackedSince"
                FROM public.installation_events CROSS JOIN limits
            ) i
            WHERE EXISTS (SELECT FROM public.installation_owner WHERE confirmed)
            SQL);
        $this->addSql('GRANT SELECT ON installation_activity TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW installation_activity');
        $this->addSql('DROP TABLE installation_events');
        $this->addSql('ALTER TABLE books DROP COLUMN created_at, DROP COLUMN first_operation_at, DROP COLUMN last_operation_at');
        $this->addSql('ALTER TABLE app_users DROP COLUMN created_at');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230015 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // A server has exactly one setup row. On a local installation only the launcher owns it.
        $this->addSql(<<<'SQL'
            CREATE VIEW installation_owner WITH (security_barrier=true) AS
                SELECT least(s.expires,s.verified_until) AS deadline, u.otp_secret IS NOT NULL AND s.verified_by='app'
                    AND s.verified_until>clock_timestamp() AS confirmed
                FROM public.sessions s JOIN public.app_users u ON u.id=s.user_id
                LEFT JOIN public.server_setup i ON i.singleton
                WHERE s.digest=current_setting('drengi.session',true) AND s.expires>clock_timestamp() AND NOT u.service
                    AND CASE WHEN i.singleton IS NULL THEN u.launcher ELSE i.owner_id=u.id END
            SQL);
        // Only installation-wide totals cross book boundaries. No book, person or transaction identifiers.
        $this->addSql(<<<'SQL'
            CREATE VIEW installation_stats WITH (security_barrier=true) AS
                SELECT
                    (SELECT count(*) FROM public.app_users WHERE NOT service) AS users,
                    (SELECT count(*) FROM public.app_users WHERE NOT service AND otp_secret IS NOT NULL) AS "protectedUsers",
                    (SELECT count(*) FROM public.book_members m JOIN public.app_users u ON u.id=m.user_id
                        WHERE m.active AND u.service) AS services,
                    (SELECT count(*) FROM public.sessions WHERE expires>now()) AS sessions,
                    (SELECT count(*) FROM public.api_keys) AS keys,
                    (SELECT count(*) FROM public.book_invitations WHERE expires>now()) AS invites,
                    (SELECT count(*) FROM public.books) AS books,
                    (SELECT count(*) FROM public.objects WHERE kind='account') AS accounts,
                    (SELECT count(*) FROM (SELECT book,op FROM public.entries WHERE kind<>'opening' GROUP BY book,op) ops) AS operations,
                    pg_database_size(current_database()) AS bytes,
                    pg_total_relation_size('public.entries') AS journal,
                    pg_total_relation_size('public.history') AS history,
                    pg_total_relation_size('public.book_sources')+pg_total_relation_size('public.book_copies') AS archives,
                    pg_total_relation_size('public.market_rates')+pg_total_relation_size('public.live_rates')
                        +pg_total_relation_size('public.manual_rates')+pg_total_relation_size('public.rate_corrections') AS rates
                WHERE EXISTS(SELECT FROM public.installation_owner WHERE confirmed)
            SQL);
        $this->addSql('GRANT SELECT ON installation_owner,installation_stats TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW installation_stats,installation_owner');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612250003 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE books ADD COLUMN default_timezone text');
        $this->addSql('GRANT UPDATE(default_timezone) ON books TO "www-data"');
        $this->telegram('coalesce(m.timezone,b.default_timezone)');
    }

    private function telegram(string $zone): void
    {
        $this->addSql(<<<SQL
            CREATE OR REPLACE VIEW telegram_books WITH (security_barrier=true) AS
                SELECT a.id,a.permission,floor(extract(epoch FROM a.enabled_at))::bigint AS enabled,a.book,a.member,b.name,o.name AS profile,b.fee_category,a.excluded,
                    (l.main=a.id) IS TRUE AS favorite,a.default_account,a.default_asset,m.preferences->>'defaultAccount' AS web_account,
                    CASE WHEN a.recent_at>now()-interval '1 hour' THEN a.recent_asset END AS recent,
                    coalesce(nullif($zone,'device'),a.zone) AS zone
                FROM public.telegram_actor l JOIN public.telegram_access a USING(user_id)
                JOIN public.book_members m USING(book,member,user_id) JOIN public.books b USING(book)
                JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
                WHERE a.permission IS NOT NULL AND m.active AND o.kind='author'
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->telegram('m.timezone');
        $this->addSql('ALTER TABLE books DROP COLUMN default_timezone');
    }
}

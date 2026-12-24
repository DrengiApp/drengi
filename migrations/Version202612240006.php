<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240006 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE telegram_links ADD COLUMN main uuid, ADD COLUMN linked_at timestamptz NOT NULL DEFAULT now()');
        $this->addSql('ALTER TABLE telegram_access ADD COLUMN default_account text, ADD COLUMN default_asset text,
            ADD COLUMN recent_asset text, ADD COLUMN recent_at timestamptz, ADD COLUMN enabled_at timestamptz NOT NULL DEFAULT now()');
        $this->addSql('GRANT UPDATE(main) ON telegram_links TO "www-data"');
        $this->addSql('GRANT UPDATE(enabled_at,excluded,default_account,default_asset,recent_asset,recent_at) ON telegram_access TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW telegram_bot WITH (security_barrier=true) AS
                SELECT bot_id,version,chat_box FROM public.installation_telegram WHERE chat_box IS NOT NULL
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW telegram_actor WITH (security_barrier=true) AS
                SELECT l.user_id,l.main,floor(extract(epoch FROM l.linked_at))::bigint AS linked FROM public.telegram_links l JOIN public.telegram_bot i USING(bot_id)
                JOIN public.app_users u ON u.id=l.user_id
                WHERE l.bot_id=nullif(current_setting('drengi.bot',true),'')::bigint
                    AND l.chat_id=nullif(current_setting('drengi.chat',true),'')::bigint
                    AND NOT u.service AND u.telegram_sub IS NOT NULL AND u.password_hash IS DISTINCT FROM '!'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW telegram_books WITH (security_barrier=true) AS
                SELECT a.id,a.permission,floor(extract(epoch FROM a.enabled_at))::bigint AS enabled,a.book,a.member,b.name,o.name AS profile,b.fee_category,a.excluded,
                    (l.main=a.id) IS TRUE AS favorite,a.default_account,a.default_asset,m.preferences->>'defaultAccount' AS web_account,
                    CASE WHEN a.recent_at>now()-interval '1 hour' THEN a.recent_asset END AS recent,
                    coalesce(nullif(m.timezone,'device'),a.zone) AS zone
                FROM public.telegram_actor l JOIN public.telegram_access a USING(user_id)
                JOIN public.book_members m USING(book,member,user_id) JOIN public.books b USING(book)
                JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
                WHERE a.permission IS NOT NULL AND m.active AND o.kind='author'
            SQL);
        $this->addSql('GRANT SELECT ON telegram_bot,telegram_actor,telegram_books TO "www-data"');
        $this->addSql('CREATE POLICY actor_self ON telegram_links FOR SELECT USING (user_id IN (SELECT user_id FROM public.telegram_actor))');
        $this->addSql('CREATE POLICY actor_main ON telegram_links FOR UPDATE USING (user_id IN (SELECT user_id FROM public.telegram_actor))');
        foreach (['SELECT','UPDATE'] as $action) {
            $this->addSql("CREATE POLICY chat_$action ON telegram_access FOR $action USING (id IN (SELECT id FROM public.telegram_books))");
        }

        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_contacts (
                bot_id bigint NOT NULL, chat_id bigint NOT NULL, last_message bigint, blocked boolean NOT NULL,
                first_at timestamptz NOT NULL DEFAULT now(), last_at timestamptz NOT NULL DEFAULT now(),
                PRIMARY KEY(bot_id,chat_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_dialogs (
                user_id uuid PRIMARY KEY REFERENCES telegram_links ON DELETE CASCADE,
                state jsonb NOT NULL, updated timestamptz NOT NULL DEFAULT now()
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_receipts (
                user_id uuid NOT NULL REFERENCES telegram_links ON DELETE CASCADE,
                message_id bigint NOT NULL, access_id uuid NOT NULL REFERENCES telegram_access(id) ON DELETE CASCADE,
                op text NOT NULL, version bigint NOT NULL,
                PRIMARY KEY(user_id,message_id)
            )
            SQL);
        $this->addSql('CREATE INDEX receipt_access ON telegram_receipts(access_id,op)');
        // Persist the update position with the posting. Pending UI delivery is disposable on backup/restore.
        $this->addSql('CREATE TABLE telegram_offsets (bot_id bigint PRIMARY KEY, next_update bigint NOT NULL, updated timestamptz NOT NULL)');
        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_outbox (
                bot_id bigint PRIMARY KEY, chat_id bigint NOT NULL, user_id uuid NOT NULL REFERENCES telegram_links ON DELETE CASCADE,
                created timestamptz NOT NULL DEFAULT now(), stamp text NOT NULL, items jsonb NOT NULL
            )
            SQL);
        foreach (['contacts','dialogs','receipts','offsets','outbox'] as $name) {
            $table = "telegram_$name";
            $this->addSql("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            $this->addSql("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
            $this->addSql("GRANT SELECT, INSERT, UPDATE ON $table TO \"www-data\"");
        }
        $this->addSql('GRANT DELETE ON telegram_dialogs,telegram_outbox TO "www-data"');
        foreach (['dialogs','receipts'] as $name) {
            $this->addSql("CREATE POLICY actor_only ON telegram_$name USING (user_id IN (SELECT user_id FROM public.telegram_actor))");
        }
        foreach (['offsets','outbox'] as $name) {
            $this->addSql("CREATE POLICY bot_only ON telegram_$name USING (bot_id::text=current_setting('drengi.bot',true))");
        }
        $this->addSql(<<<'SQL'
            CREATE POLICY chat_only ON telegram_contacts USING (
                bot_id::text=current_setting('drengi.bot',true) AND chat_id::text=current_setting('drengi.chat',true))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY own_contact ON telegram_contacts FOR SELECT USING (
                (bot_id,chat_id) IN (SELECT bot_id,chat_id FROM public.telegram_links))
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing chat history would lose links to posted transactions.');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240004 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Old installations must opt in again before the first getUpdates call.
        $this->addSql(<<<'SQL'
            ALTER TABLE installation_telegram ADD COLUMN bot_id bigint, ADD COLUMN chat_name text, ADD COLUMN chat_box text,
                ADD CHECK ((chat_name IS NULL)=(chat_box IS NULL) AND
                    (chat_box IS NULL OR (login_box IS NOT NULL AND bot_id IS NOT NULL)))
            SQL);
        $this->addSql('GRANT UPDATE(bot_id,chat_name,chat_box) ON installation_telegram TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW login_options WITH (security_barrier=true) AS
                SELECT version,registration,login_box,bot_id,chat_name FROM public.installation_telegram
            SQL);
        $this->addSql('ALTER TABLE telegram_attempts ADD COLUMN chat_id bigint');
        $this->addSql('GRANT UPDATE(chat_id) ON telegram_attempts TO "www-data"');
        // The verified OIDC subject is not a Bot API user ID. Never derive one from the other.
        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_links (
                user_id uuid PRIMARY KEY REFERENCES app_users ON DELETE CASCADE,
                bot_id bigint NOT NULL, chat_id bigint NOT NULL CHECK(chat_id>0),
                UNIQUE(bot_id,chat_id)
            )
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_access (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), user_id uuid NOT NULL REFERENCES telegram_links ON DELETE CASCADE,
                book text NOT NULL, member text NOT NULL, permission uuid DEFAULT gen_random_uuid(), zone text NOT NULL,
                UNIQUE(book,member), FOREIGN KEY(book,member) REFERENCES book_members ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE INDEX telegram_user_books ON telegram_access(user_id)');
        foreach (['telegram_links','telegram_access'] as $table) {
            $this->addSql("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
            $this->addSql("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
        }
        $this->addSql(<<<'SQL'
            CREATE POLICY telegram_session ON telegram_links USING (
                user_id IN (SELECT user_id FROM public.sessions
                    WHERE digest=current_setting('drengi.session',true) AND expires>clock_timestamp()))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY telegram_member ON telegram_access USING (
                user_id IN (SELECT user_id FROM public.telegram_links) AND book=current_setting('drengi.book',true)
                AND member=current_setting('drengi.member',true)
                AND EXISTS(SELECT FROM public.book_members m WHERE m.user_id=telegram_access.user_id
                    AND m.book=telegram_access.book AND m.member=telegram_access.member AND m.active))
            SQL);
        $this->addSql('GRANT SELECT, INSERT, DELETE ON telegram_links TO "www-data"');
        $this->addSql('GRANT SELECT, INSERT(user_id,book,member,zone), UPDATE(permission,zone) ON telegram_access TO "www-data"');
        // A new membership, account, bot or restored book cannot inherit a prior consent.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION retire_telegram_access() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            BEGIN
                CASE TG_TABLE_NAME
                    WHEN 'app_users' THEN DELETE FROM public.telegram_links WHERE user_id=OLD.id;
                    WHEN 'installation_telegram' THEN
                        IF OLD.bot_id IS DISTINCT FROM NEW.bot_id THEN
                            DELETE FROM public.telegram_links WHERE bot_id=OLD.bot_id;
                        ELSIF NEW.chat_box IS NULL THEN
                            UPDATE public.telegram_access SET permission=NULL;
                        END IF;
                    WHEN 'books' THEN DELETE FROM public.telegram_access WHERE book=OLD.book;
                    WHEN 'book_members' THEN DELETE FROM public.telegram_access WHERE book=OLD.book AND member=OLD.member;
                END CASE;
                RETURN NULL;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION retire_telegram_access() FROM PUBLIC');
        $this->addSql(<<<'SQL'
            CREATE TRIGGER telegram_unlink AFTER UPDATE OF telegram_sub ON app_users
                FOR EACH ROW WHEN (OLD.telegram_sub IS DISTINCT FROM NEW.telegram_sub)
                EXECUTE FUNCTION retire_telegram_access()
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER telegram_replace AFTER UPDATE OF bot_id,chat_box ON installation_telegram
                FOR EACH ROW EXECUTE FUNCTION retire_telegram_access()
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER telegram_restore AFTER UPDATE OF generation ON books
                FOR EACH ROW WHEN (OLD.generation<>NEW.generation) EXECUTE FUNCTION retire_telegram_access()
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER telegram_leave AFTER UPDATE OF active,access_id,user_id ON book_members
                FOR EACH ROW WHEN (NOT NEW.active OR OLD.access_id<>NEW.access_id OR OLD.user_id IS DISTINCT FROM NEW.user_id)
                EXECUTE FUNCTION retire_telegram_access()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing Telegram would lose users’ login and consent records.');
    }
}

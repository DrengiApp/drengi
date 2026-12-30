<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612300001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE installation_telegram ADD COLUMN passkeys text NOT NULL DEFAULT 'signup'
                CHECK(passkeys IN ('off','login','signup'))
            SQL);
        $this->addSql('GRANT UPDATE(passkeys) ON installation_telegram TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW login_options WITH (security_barrier=true) AS
                SELECT version,registration,login_box,bot_id,chat_name,
                    registration<>'invite' AND (SELECT create_mode='all' FROM public.installation_rights) AS first_book,passkeys
                FROM public.installation_telegram
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE app_users ADD COLUMN passkey_handle uuid UNIQUE,
                DROP CONSTRAINT app_users_check, DROP CONSTRAINT app_users_check1,
                ADD CONSTRAINT app_users_check CHECK (
                    CASE WHEN service THEN NOT launcher AND login IS NULL AND password_hash IS NULL
                        AND telegram_sub IS NULL AND passkey_handle IS NULL
                    ELSE (login IS NOT NULL AND password_hash IS NOT NULL)
                        OR (login IS NULL AND password_hash IS NULL AND
                            ((launcher AND telegram_sub IS NULL AND passkey_handle IS NULL) OR
                             (NOT launcher AND (telegram_sub IS NOT NULL OR passkey_handle IS NOT NULL)))) END),
                ADD CONSTRAINT app_users_check1 CHECK ((otp_secret IS NULL AND otp_step IS NULL)
                    OR (otp_secret IS NOT NULL AND otp_step IS NOT NULL AND NOT service
                        AND (login IS NOT NULL OR telegram_sub IS NOT NULL OR passkey_handle IS NOT NULL)))
            SQL);
        $this->addSql('GRANT INSERT(passkey_handle),UPDATE(passkey_handle) ON app_users TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE TABLE passkeys (
                credential text PRIMARY KEY CHECK(length(credential) BETWEEN 1 AND 1364),
                id uuid UNIQUE NOT NULL DEFAULT gen_random_uuid(),
                handle uuid NOT NULL REFERENCES app_users(passkey_handle) ON DELETE CASCADE,
                name text NOT NULL CHECK(length(name) BETWEEN 1 AND 80), record jsonb NOT NULL,
                created timestamptz NOT NULL DEFAULT now(), used timestamptz)
            SQL);
        $this->addSql('CREATE INDEX passkeys_owner ON passkeys(handle)');
        $this->addSql('GRANT SELECT,INSERT(credential,handle,name,record),UPDATE(record,used),DELETE ON passkeys TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE TABLE passkey_attempts (
                digest text PRIMARY KEY, version uuid NOT NULL, session_digest text,
                intent text NOT NULL CHECK(intent IN ('login','signup','add','reauth')),
                invitation text, options jsonb NOT NULL, name text,
                expires timestamptz NOT NULL DEFAULT now()+interval '5 minutes',
                CHECK((intent IN ('add','reauth'))=(session_digest IS NOT NULL)),
                CHECK(intent='signup' OR invitation IS NULL))
            SQL);
        $this->addSql('CREATE INDEX passkey_expiry ON passkey_attempts(expires)');
        $this->addSql('GRANT SELECT,INSERT,DELETE ON passkey_attempts TO "www-data"');
        $this->addSql('DROP FUNCTION register_invited_user(text,text,text,text)');
        $this->registration(true);
        $this->verification(true);
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM passkeys'),
            'Перед откатом настрой другой способ входа и отзови ключи доступа.');
        $this->addSql("UPDATE sessions SET verified_until=NULL,verified_by=NULL WHERE verified_by='passkey'");
        $this->verification(false);
        $this->addSql('DROP FUNCTION register_invited_user(text,text,text,text,uuid)');
        $this->registration(false);
        $this->addSql('DROP TABLE passkey_attempts,passkeys');
        $this->addSql(<<<'SQL'
            ALTER TABLE app_users DROP CONSTRAINT app_users_check, DROP CONSTRAINT app_users_check1,
                DROP COLUMN passkey_handle,
                ADD CONSTRAINT app_users_check CHECK (
                    CASE WHEN service THEN NOT launcher AND login IS NULL AND password_hash IS NULL AND telegram_sub IS NULL
                    ELSE (login IS NOT NULL AND password_hash IS NOT NULL)
                         OR (login IS NULL AND password_hash IS NULL AND
                             ((launcher AND telegram_sub IS NULL) OR (NOT launcher AND telegram_sub IS NOT NULL))) END),
                ADD CONSTRAINT app_users_check1 CHECK ((otp_secret IS NULL AND otp_step IS NULL)
                    OR (otp_secret IS NOT NULL AND otp_step IS NOT NULL AND NOT service
                        AND (login IS NOT NULL OR telegram_sub IS NOT NULL)))
            SQL);
        $this->addSql('DROP VIEW login_options');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW login_options WITH (security_barrier=true) AS
                SELECT version,registration,login_box,bot_id,chat_name,
                    registration<>'invite' AND (SELECT create_mode='all' FROM public.installation_rights) AS first_book
                FROM public.installation_telegram
            SQL);
        $this->addSql('GRANT SELECT ON login_options TO "www-data"');
        $this->addSql('ALTER TABLE installation_telegram DROP COLUMN passkeys');
    }

    private function verification(bool $keys): void
    {
        $kind = $keys ? ",'passkey'" : '';
        $strong = $keys ? "OR (s.verified_by='passkey' AND u.passkey_handle IS NOT NULL
                    AND (SELECT passkeys<>'off' FROM public.login_options))" : '';
        $this->addSql(<<<SQL
            ALTER TABLE sessions DROP CONSTRAINT sessions_check,
                ADD CONSTRAINT sessions_check CHECK ((verified_until IS NULL) = (verified_by IS NULL)
                    AND verified_by IN ('app','recovery','password','telegram'{$kind}))
            SQL);
        $this->addSql(<<<SQL
            CREATE OR REPLACE VIEW installation_owner WITH (security_barrier=true) AS
                SELECT least(s.expires,s.verified_until) AS deadline,
                    ((u.otp_secret IS NOT NULL AND s.verified_by='app') {$strong})
                    AND s.verified_until>clock_timestamp() AS confirmed
                FROM public.sessions s JOIN public.app_users u ON u.id=s.user_id
                LEFT JOIN public.server_setup i ON i.singleton
                WHERE s.digest=current_setting('drengi.session',true) AND s.expires>clock_timestamp() AND NOT u.service
                    AND CASE WHEN i.singleton IS NULL THEN u.launcher ELSE i.owner_id=u.id END
            SQL);
        $this->deleteBook(<<<SQL
            (CASE WHEN u.otp_secret IS NOT NULL THEN s.verified_by='app'
                  WHEN s.verified_by='telegram' THEN u.telegram_sub IS NOT NULL
                  ELSE s.verified_by='password' AND u.password_hash IS NOT NULL END) {$strong}
            SQL);
    }

    private function registration(bool $keys): void
    {
        $argument = $keys ? ', handle uuid DEFAULT NULL' : '';
        $column = $keys ? ',passkey_handle' : '';
        $value = $keys ? ',handle' : '';
        $types = $keys ? 'text,text,text,text,uuid' : 'text,text,text,text';
        // Claim the link, create a new identity and grant its rights in the same transaction.
        $this->addSql(<<<SQL
            CREATE FUNCTION register_invited_user(ticket text, username text, pass_hash text, telegram_subject text DEFAULT NULL{$argument}) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE invitation public.installation_invites%ROWTYPE;
                    person uuid;
            BEGIN
                LOCK TABLE public.installation_rights IN ROW EXCLUSIVE MODE;
                DELETE FROM public.installation_invites
                    WHERE digest=ticket AND expires>clock_timestamp() RETURNING * INTO invitation;
                IF NOT FOUND THEN RETURN NULL; END IF;
                INSERT INTO public.app_users(login,password_hash,telegram_sub{$column})
                    VALUES(username,pass_hash,telegram_subject{$value}) RETURNING id INTO person;

                -- In 'all' the list denies, in 'selected' it grants. A first grant opens only this account.
                UPDATE public.installation_rights SET
                    creators=CASE WHEN invitation.create_book<>(create_mode='all')
                        THEN array_append(creators,person) ELSE creators END,
                    create_mode=CASE WHEN invitation.create_book AND create_mode='owner' THEN 'selected' ELSE create_mode END,
                    inviters=CASE WHEN invitation.invite_user<>(invite_mode='all')
                        THEN array_append(inviters,person) ELSE inviters END,
                    invite_mode=CASE WHEN invitation.invite_user AND invite_mode='owner' THEN 'selected' ELSE invite_mode END,
                    version=gen_random_uuid();
                IF NOT FOUND THEN RAISE insufficient_privilege; END IF;
                RETURN person;
            END $$
            SQL);
        $this->addSql("REVOKE ALL ON FUNCTION register_invited_user($types) FROM PUBLIC");
        $this->addSql("GRANT EXECUTE ON FUNCTION register_invited_user($types) TO \"www-data\"");
    }

    // Preserve the independent database check and the small-budget exception.
    private function deleteBook(string $verified): void
    {
        $this->addSql(<<<SQL
            CREATE OR REPLACE FUNCTION delete_book() RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target_book text := current_setting('drengi.book');
                    services uuid[];
            BEGIN
                IF NOT EXISTS (
                    SELECT FROM public.my_books m JOIN public.sessions s ON s.digest=current_setting('drengi.session')
                    JOIN public.app_users u ON u.id=s.user_id
                    WHERE m.book=target_book AND m.member=current_setting('drengi.member') AND m.admin
                        AND s.expires>clock_timestamp() AND (
                            (s.verified_until>clock_timestamp() AND ({$verified}))
                            OR NOT EXISTS (SELECT FROM public.entries WHERE book=target_book AND kind<>'opening' OFFSET 20))
                ) THEN RETURN false; END IF;

                SELECT array_agg(u.id) INTO services FROM public.book_members m
                    JOIN public.app_users u ON u.id=m.user_id WHERE m.book=target_book AND u.service;
                UPDATE public.books SET fee_category=NULL WHERE book=target_book;
                DELETE FROM public.book_invitations WHERE book=target_book;
                DELETE FROM public.book_members WHERE book=target_book; -- cascades to API keys
                DELETE FROM public.app_users u WHERE u.service AND u.id=ANY(services)
                    AND NOT EXISTS(SELECT FROM public.book_members WHERE user_id=u.id);
                DELETE FROM public.book_copies WHERE book=target_book;
                DELETE FROM public.book_sources WHERE book=target_book;
                DELETE FROM public.history WHERE book=target_book;
                DELETE FROM public.entries WHERE book=target_book;
                DELETE FROM public.manual_rates WHERE book=target_book;
                DELETE FROM public.rate_rules WHERE book=target_book;
                DELETE FROM public.objects WHERE book=target_book;
                DELETE FROM public.assets WHERE book=target_book;
                DELETE FROM public.icons WHERE book=target_book;
                DELETE FROM public.book_addresses WHERE book=target_book;
                DELETE FROM public.books WHERE book=target_book;
                RETURN FOUND;
            END $$
            SQL);
    }
}

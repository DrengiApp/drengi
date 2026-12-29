<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612290004 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE telegram_attempts DROP CONSTRAINT telegram_attempts_intent_check,
                ADD CHECK(intent IN ('login','link','recover','reauth')),
                ADD CONSTRAINT reauth_session CHECK(intent<>'reauth' OR (session_digest IS NOT NULL AND invitation IS NULL))
            SQL);
        $this->addSql(<<<'SQL'
            ALTER TABLE sessions DROP CONSTRAINT sessions_check,
                ADD CONSTRAINT sessions_check CHECK ((verified_until IS NULL) = (verified_by IS NULL)
                    AND verified_by IN ('app','recovery','password','telegram'))
            SQL);
        $this->deleteBook(<<<'SQL'
            CASE WHEN u.otp_secret IS NOT NULL THEN s.verified_by='app'
                 WHEN s.verified_by='telegram' THEN u.telegram_sub IS NOT NULL
                 ELSE s.verified_by='password' AND u.password_hash IS NOT NULL END
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->deleteBook("u.password_hash IS NOT NULL AND s.verified_by=CASE WHEN u.otp_secret IS NULL THEN 'password' ELSE 'app' END");
        $this->addSql("DELETE FROM telegram_attempts WHERE intent='reauth'");
        $this->addSql(<<<'SQL'
            ALTER TABLE telegram_attempts DROP CONSTRAINT reauth_session, DROP CONSTRAINT telegram_attempts_intent_check,
                ADD CHECK(intent IN ('login','link','recover'))
            SQL);
        $this->addSql("UPDATE sessions SET verified_until=NULL,verified_by=NULL WHERE verified_by='telegram'");
        $this->addSql(<<<'SQL'
            ALTER TABLE sessions DROP CONSTRAINT sessions_check,
                ADD CONSTRAINT sessions_check CHECK ((verified_until IS NULL) = (verified_by IS NULL)
                    AND verified_by IN ('app','recovery','password'))
            SQL);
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

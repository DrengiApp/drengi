<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // A selected list grants access. In all mode it lists the exceptions to the grant.
        $this->addSql(<<<'SQL'
            CREATE TABLE installation_rights (
                singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
                version uuid NOT NULL DEFAULT gen_random_uuid(),
                create_mode text NOT NULL CHECK (create_mode IN ('owner','selected','all')),
                invite_mode text NOT NULL CHECK (invite_mode IN ('owner','selected','all')),
                creators uuid[] NOT NULL DEFAULT '{}', inviters uuid[] NOT NULL DEFAULT '{}',
                CHECK (create_mode<>'owner' OR cardinality(creators)=0),
                CHECK (invite_mode<>'owner' OR cardinality(inviters)=0)
            )
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO installation_rights(create_mode,invite_mode)
            SELECT mode,mode FROM (SELECT CASE WHEN registration='invite' THEN 'owner' ELSE 'all' END AS mode
                FROM installation_telegram) initial
            SQL);
        $this->addSql('ALTER TABLE installation_rights ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE installation_rights FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY rights_owner ON installation_rights USING (
                EXISTS(SELECT FROM public.installation_owner WHERE confirmed))
            SQL);
        $this->addSql('GRANT SELECT,UPDATE ON installation_rights TO "www-data"');
        // Keep the full set private. A session can see only its own rights.
        $this->addSql(<<<'SQL'
            CREATE VIEW account_rights AS
                SELECT u.id, owner,
                    owner OR CASE p.create_mode WHEN 'all' THEN NOT u.id=ANY(p.creators)
                        WHEN 'selected' THEN u.id=ANY(p.creators) ELSE false END AS create_book,
                    owner OR CASE p.invite_mode WHEN 'all' THEN NOT u.id=ANY(p.inviters)
                        WHEN 'selected' THEN u.id=ANY(p.inviters) ELSE false END AS invite_user
                FROM (SELECT a.id,CASE WHEN s.singleton IS NULL THEN a.launcher ELSE a.id=s.owner_id END AS owner
                    FROM public.app_users a LEFT JOIN public.server_setup s ON s.singleton WHERE NOT a.service) u
                CROSS JOIN public.installation_rights p
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW my_rights WITH (security_barrier=true) AS
                SELECT r.owner AS "installationOwner",r.create_book AS "canCreateBook",r.invite_user AS "canInviteUser"
                FROM public.sessions s JOIN public.account_rights r ON r.id=s.user_id
                WHERE s.digest=current_setting('drengi.session',true) AND s.expires>clock_timestamp()
            SQL);
        $this->addSql('GRANT SELECT ON my_rights TO "www-data"');

        // Both normal creation and create_import_book call this function.
        $this->addSql('ALTER FUNCTION create_book(text,text) RENAME TO create_book_unchecked');
        $this->addSql('REVOKE EXECUTE ON FUNCTION create_book_unchecked(text,text) FROM "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION create_book(title text, profile text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            BEGIN
                IF NOT EXISTS(SELECT FROM public.my_rights WHERE "canCreateBook") THEN
                    RAISE insufficient_privilege;
                END IF;
                PERFORM public.create_book_unchecked(title,profile);
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION create_book(text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION create_book(text,text) TO "www-data"');

        // An existing-account-only link must never turn into a registration link after a grant.
        $this->addSql('ALTER TABLE book_invitations ADD COLUMN registration boolean NOT NULL DEFAULT false');
        $this->addSql(<<<'SQL'
            UPDATE book_invitations i SET registration=true
                FROM book_members m JOIN account_rights r ON r.id=m.user_id
                WHERE (m.book,m.member)=(i.book,i.issuer) AND r.invite_user
            SQL);
        $this->addSql('GRANT INSERT(registration) ON book_invitations TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW registration_invites WITH (security_barrier=true) AS
                SELECT i.id,i.digest=current_setting('drengi.invite',true) AS requested
                FROM public.book_invitations i
                JOIN public.book_members m ON (m.book,m.member)=(i.book,i.issuer)
                JOIN public.account_rights r ON r.id=m.user_id
                WHERE i.registration AND r.invite_user AND m.active AND m.admin AND i.expires>clock_timestamp()
                    AND (i.digest=current_setting('drengi.invite',true) OR
                        (i.book=current_setting('drengi.book',true) AND EXISTS(
                            SELECT FROM public.my_books b WHERE b.book=i.book AND b.admin)))
            SQL);
        $this->addSql('GRANT SELECT ON registration_invites TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP VIEW registration_invites');
        $this->addSql('ALTER TABLE book_invitations DROP COLUMN registration');
        $this->addSql('DROP FUNCTION create_book(text,text)');
        $this->addSql('ALTER FUNCTION create_book_unchecked(text,text) RENAME TO create_book');
        $this->addSql('GRANT EXECUTE ON FUNCTION create_book(text,text) TO "www-data"');
        $this->addSql('DROP VIEW my_rights,account_rights');
        $this->addSql('DROP TABLE installation_rights');
    }
}

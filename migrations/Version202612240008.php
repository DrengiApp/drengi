<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612240008 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE installation_invites (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), digest text UNIQUE NOT NULL,
                name text, create_book boolean NOT NULL, invite_user boolean NOT NULL,
                expires timestamptz NOT NULL
            )
            SQL);
        $this->addSql('ALTER TABLE installation_invites ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE installation_invites FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY manage_invites ON installation_invites USING (
                EXISTS(SELECT FROM public.installation_owner WHERE confirmed))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY preview_invite ON installation_invites FOR SELECT USING (
                digest=current_setting('drengi.invite',true) AND expires>clock_timestamp())
            SQL);
        $this->addSql('GRANT SELECT, INSERT(digest,name,create_book,invite_user,expires), DELETE ON installation_invites TO "www-data"');

        // Only a freshly inserted account can receive the rights. No caller-supplied user ID or flags.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION register_invited_user(ticket text, username text, pass_hash text) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE invitation public.installation_invites%ROWTYPE;
                    person uuid;
            BEGIN
                LOCK TABLE public.installation_rights IN ROW EXCLUSIVE MODE;
                DELETE FROM public.installation_invites
                    WHERE digest=ticket AND expires>clock_timestamp() RETURNING * INTO invitation;
                IF NOT FOUND THEN RETURN NULL; END IF;
                INSERT INTO public.app_users(login,password_hash) VALUES(username,pass_hash) RETURNING id INTO person;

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
        $this->addSql('REVOKE ALL ON FUNCTION register_invited_user(text,text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION register_invited_user(text,text,text) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION register_invited_user(text,text,text)');
        $this->addSql('DROP TABLE installation_invites');
    }
}

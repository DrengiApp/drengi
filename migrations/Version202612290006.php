<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612290006 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION register_invited_user(text,text,text)');
        $this->registration(true);
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION register_invited_user(text,text,text,text)');
        $this->registration(false);
    }

    private function registration(bool $telegram): void
    {
        $argument = $telegram ? ', telegram_subject text DEFAULT NULL' : '';
        $subject = $telegram ? 'telegram_subject' : 'NULL';
        $types = $telegram ? 'text,text,text,text' : 'text,text,text';
        // Claim the link, create a new identity and grant its rights in the same transaction.
        $this->addSql(<<<SQL
            CREATE FUNCTION register_invited_user(ticket text, username text, pass_hash text{$argument}) RETURNS uuid
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE invitation public.installation_invites%ROWTYPE;
                    person uuid;
            BEGIN
                LOCK TABLE public.installation_rights IN ROW EXCLUSIVE MODE;
                DELETE FROM public.installation_invites
                    WHERE digest=ticket AND expires>clock_timestamp() RETURNING * INTO invitation;
                IF NOT FOUND THEN RETURN NULL; END IF;
                INSERT INTO public.app_users(login,password_hash,telegram_sub)
                    VALUES(username,pass_hash,{$subject}) RETURNING id INTO person;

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
}

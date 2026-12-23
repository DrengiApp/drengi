<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230020 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE installation_telegram
                ADD COLUMN registration text NOT NULL DEFAULT 'invite' CHECK(registration IN ('invite','telegram','open')),
                ADD COLUMN login_box text
            SQL);
        $this->addSql('GRANT UPDATE(registration,login_box) ON installation_telegram TO "www-data"');
        // The login handler can obtain the sealed OIDC client, never the owner's Bot API settings.
        $this->addSql(<<<'SQL'
            CREATE VIEW login_options WITH (security_barrier=true) AS
                SELECT version,registration,login_box FROM public.installation_telegram
            SQL);
        $this->addSql('GRANT SELECT ON login_options TO "www-data"');
        $this->addSql('ALTER TABLE app_users ADD COLUMN auth_version uuid NOT NULL DEFAULT gen_random_uuid(), ADD COLUMN telegram_sub text UNIQUE
            CHECK(telegram_sub IS NULL OR (NOT service AND login IS NOT NULL))');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION rotate_auth_version() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                NEW.auth_version := gen_random_uuid();
                RETURN NEW;
            END $$
            SQL);
        $this->addSql('CREATE TRIGGER rotate_auth BEFORE UPDATE OF telegram_sub,password_hash,otp_secret ON app_users
            FOR EACH ROW EXECUTE FUNCTION rotate_auth_version()');
        $this->addSql('GRANT UPDATE(telegram_sub) ON app_users TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE TABLE telegram_attempts (
                digest text PRIMARY KEY, version uuid NOT NULL, session_digest text,
                intent text NOT NULL CHECK(intent IN ('login','link','recover')),
                invitation text, subject text, auth_version uuid, expires timestamptz NOT NULL DEFAULT now()+interval '10 minutes'
            )
            SQL);
        $this->addSql('CREATE INDEX telegram_expiry ON telegram_attempts(expires)');
        $this->addSql('GRANT SELECT, INSERT, UPDATE(subject,auth_version), DELETE ON telegram_attempts TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE telegram_attempts');
        $this->addSql('DROP TRIGGER rotate_auth ON app_users');
        $this->addSql('DROP FUNCTION rotate_auth_version()');
        $this->addSql('ALTER TABLE app_users DROP COLUMN telegram_sub,DROP COLUMN auth_version');
        $this->addSql('DROP VIEW login_options');
        $this->addSql('ALTER TABLE installation_telegram DROP COLUMN registration, DROP COLUMN login_box');
    }
}

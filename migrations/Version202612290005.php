<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612290005 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // The personal account keeps its UUID when it adds a second way to sign in.
        $this->addSql(<<<'SQL'
            ALTER TABLE app_users DROP CONSTRAINT app_users_check, DROP CONSTRAINT app_users_check1,
                DROP CONSTRAINT app_users_check4,
                ADD CONSTRAINT app_users_check CHECK (
                    CASE WHEN service THEN NOT launcher AND login IS NULL AND password_hash IS NULL AND telegram_sub IS NULL
                    ELSE (login IS NOT NULL AND password_hash IS NOT NULL)
                         OR (login IS NULL AND password_hash IS NULL AND
                             ((launcher AND telegram_sub IS NULL) OR (NOT launcher AND telegram_sub IS NOT NULL))) END),
                ADD CONSTRAINT app_users_check1 CHECK ((otp_secret IS NULL AND otp_step IS NULL)
                    OR (otp_secret IS NOT NULL AND otp_step IS NOT NULL AND NOT service
                        AND (login IS NOT NULL OR telegram_sub IS NOT NULL)))
            SQL);
        $this->addSql('GRANT INSERT(telegram_sub) ON app_users TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne('SELECT 1 FROM app_users WHERE login IS NULL AND telegram_sub IS NOT NULL'),
            'Перед возвратом к прежней схеме пользователям с одним Telegram нужно добавить логин и пароль.');
        $this->addSql('REVOKE INSERT(telegram_sub) ON app_users FROM "www-data"');
        $this->addSql(<<<'SQL'
            ALTER TABLE app_users DROP CONSTRAINT app_users_check, DROP CONSTRAINT app_users_check1,
                ADD CONSTRAINT app_users_check CHECK (CASE WHEN service THEN NOT launcher AND login IS NULL AND password_hash IS NULL
                    ELSE (login IS NOT NULL AND password_hash IS NOT NULL)
                        OR (launcher AND login IS NULL AND password_hash IS NULL) END),
                ADD CONSTRAINT app_users_check1 CHECK ((otp_secret IS NULL AND otp_step IS NULL)
                    OR (otp_secret IS NOT NULL AND otp_step IS NOT NULL AND login IS NOT NULL AND NOT service)),
                ADD CONSTRAINT app_users_check4 CHECK (telegram_sub IS NULL OR (NOT service AND login IS NOT NULL))
            SQL);
    }
}

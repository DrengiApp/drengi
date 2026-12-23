<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230008 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE books ADD COLUMN fee_account text,
            ADD FOREIGN KEY (book,fee_account) REFERENCES objects(book,id) DEFERRABLE');
        $this->addSql('GRANT UPDATE(fee_account) ON books TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE books DROP COLUMN fee_account');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220007 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE books ADD COLUMN fee_category text,
            ADD FOREIGN KEY (book,fee_category) REFERENCES objects(book,id)');
        $this->addSql('GRANT UPDATE(fee_category) ON books TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing the fee category would lose book preferences.');
    }
}

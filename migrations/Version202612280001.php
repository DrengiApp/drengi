<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612280001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // The response to an authenticated retry survives deletion of the uploaded document.
        $this->addSql('ALTER TABLE history ADD COLUMN receipt_id uuid');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE history DROP COLUMN receipt_id');
    }
}

<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612260001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("INSERT INTO instruments(id,code,kind,name,scale,series,legacy)
            VALUES ('native:monero','XMR','native','Monero',12,'XMR','XMR')");
    }

    public function down(Schema $schema): void
    {
        $this->abortIf((bool)$this->connection->fetchOne("SELECT 1 FROM assets WHERE instrument='native:monero' LIMIT 1"),
            'Monero используется в бюджете.');
        $this->addSql("DELETE FROM instruments WHERE id='native:monero'");
    }
}

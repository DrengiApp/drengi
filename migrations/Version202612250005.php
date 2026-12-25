<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612250005 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Imported images have no upload event. Do not report the migration date as their creation date.
        $this->addSql('ALTER TABLE icons ADD COLUMN created_at timestamptz');
        $this->addSql(<<<'SQL'
            UPDATE icons i SET created_at=h.changed FROM (
                SELECT book,op,min(changed) AS changed FROM history
                WHERE action='icon' AND result->>'icon'=op AND prior IS NULL
                GROUP BY book,op
            ) h WHERE (i.book,i.id)=(h.book,h.op)
            SQL);
        $this->addSql('ALTER TABLE icons ALTER COLUMN created_at SET DEFAULT now()');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE icons DROP COLUMN created_at');
    }
}

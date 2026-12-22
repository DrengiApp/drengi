<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220011 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE POLICY catalog_delete ON objects AS RESTRICTIVE FOR DELETE TO "www-data"
                USING (kind <> 'author' AND (kind <> 'tag' OR NOT EXISTS
                    (SELECT FROM entries WHERE objects.id=ANY(tags))))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE POLICY catalog_delete ON assets AS RESTRICTIVE FOR DELETE TO "www-data"
                USING (NOT main AND NOT EXISTS (SELECT FROM objects WHERE assets.id=ANY(allowed)))
            SQL);
        $this->addSql('GRANT DELETE ON objects,assets TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('REVOKE DELETE ON objects,assets FROM "www-data"');
        $this->addSql('DROP POLICY catalog_delete ON assets');
        $this->addSql('DROP POLICY catalog_delete ON objects');
    }
}

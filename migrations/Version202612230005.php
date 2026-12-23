<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230005 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Only widen the constraint. Existing keys keep their exact grants.
        $this->addSql(<<<'SQL'
            ALTER TABLE api_keys DROP CONSTRAINT api_keys_check1,
                ADD CONSTRAINT api_keys_catalog_writes_check CHECK (
                    catalog_writes <@ ARRAY['create','update','delete']
                    AND (scope<>'identity' OR cardinality(catalog_writes)=0))
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('A downgrade would discard catalog permissions.');
    }
}

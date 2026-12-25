<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612250006 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // A public link belongs to one installation. Imports get fresh links, even with identical IDs.
        $this->addSql('ALTER TABLE icons ADD COLUMN public_id uuid NOT NULL UNIQUE DEFAULT gen_random_uuid()');
        $this->addSql('GRANT UPDATE(public_id) ON icons TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION public.icon_png(uuid) RETURNS text
            LANGUAGE sql STABLE STRICT SECURITY DEFINER SET search_path=pg_catalog,pg_temp AS $$
                SELECT png FROM public.icons WHERE public_id=$1
            $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION public.icon_png(uuid) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION public.icon_png(uuid) TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP FUNCTION public.icon_png(uuid)');
        $this->addSql('ALTER TABLE icons DROP COLUMN public_id');
    }
}

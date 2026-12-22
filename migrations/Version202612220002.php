<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220002 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // One whole unit is n/d EUR. Keep both sides of a quote to avoid rounding an inverse.
        $this->addSql(<<<'SQL'
            CREATE TABLE market_rates (
                code text NOT NULL, day date NOT NULL, n numeric(50,24) NOT NULL CHECK (n>0),
                d numeric(50,24) NOT NULL CHECK (d>0), source text NOT NULL,
                PRIMARY KEY(code,day)
            )
            SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO market_rates VALUES
              ('EUR','1900-01-01',1,1,'base'),('EURMTL','1900-01-01',1,1,'peg'),
              ('BGN','2026-01-01',1,1.95583,'fixed')
            SQL);
        $this->addSql('ALTER TABLE assets ADD COLUMN auto_rate boolean NOT NULL DEFAULT true');
        $this->addSql(<<<'SQL'
            CREATE TABLE manual_rates (
                book text NOT NULL, asset text NOT NULL, day date NOT NULL, eur numeric(38,18) NOT NULL CHECK (eur>0),
                PRIMARY KEY(book,asset,day), FOREIGN KEY(book,asset) REFERENCES assets(book,id)
            )
            SQL);
        $this->addSql('ALTER TABLE manual_rates ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE manual_rates FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY book_scope ON manual_rates USING (book=current_setting('drengi.book',true))");
        $this->addSql('GRANT SELECT ON market_rates TO "www-data"');
        $this->addSql('GRANT SELECT,INSERT,UPDATE,DELETE ON manual_rates TO "www-data"');
        $this->addSql('GRANT UPDATE(name,code,crypto,scale,hidden,main,auto_rate) ON assets TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a separate copy from a verified backup.');
    }
}

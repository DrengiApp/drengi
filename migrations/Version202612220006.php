<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220006 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE sessions ADD COLUMN member text NOT NULL DEFAULT 'me'");
        $this->addSql('REVOKE INSERT ON sessions FROM "www-data"');
        $this->addSql('GRANT INSERT(digest,expires) ON sessions TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE TABLE book_members (
                book text NOT NULL, member text NOT NULL, timezone text,
                PRIMARY KEY (book,member),
                FOREIGN KEY (book,member) REFERENCES objects(book,id)
            )
            SQL);
        // Only the local owner has a login. Imported authors are not memberships.
        $this->addSql("INSERT INTO book_members (book,member) SELECT book,id FROM objects
            WHERE book='personal' AND id='me' AND kind='author'");
        $this->addSql('ALTER TABLE book_members ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE book_members FORCE ROW LEVEL SECURITY');
        $this->addSql("CREATE POLICY own_preferences ON book_members USING (
            book=current_setting('drengi.book',true) AND member=current_setting('drengi.member',true))");
        $this->addSql('GRANT SELECT, UPDATE(timezone) ON book_members TO "www-data"');
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Removing memberships would lose personal preferences.');
    }
}

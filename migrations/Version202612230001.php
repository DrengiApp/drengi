<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612230001 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            ALTER TABLE app_users DROP CONSTRAINT app_users_check,
                ADD COLUMN service boolean NOT NULL DEFAULT false,
                ADD CHECK (CASE WHEN service THEN NOT launcher AND login IS NULL AND password_hash IS NULL
                    ELSE (login IS NOT NULL AND password_hash IS NOT NULL)
                        OR (launcher AND login IS NULL AND password_hash IS NULL) END)
            SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW book_people WITH (security_barrier=true) AS
                SELECT o.id,o.name,o.icon,coalesce(m.active,false) AS active,coalesce(m.admin,false) AS admin,
                    m.user_id IS NOT NULL AS linked,o.assigned_to,coalesce(u.service,false) AS service
                FROM public.objects o LEFT JOIN public.book_members m ON (m.book,m.member)=(o.book,o.id)
                LEFT JOIN public.app_users u ON u.id=m.user_id
                WHERE o.kind='author' AND o.book=current_setting('drengi.book',true)
                    AND EXISTS(SELECT FROM public.book_members a WHERE a.book=o.book AND a.active
                        AND a.member=current_setting('drengi.member',true))
            SQL);
        $this->addSql(<<<'SQL'
            CREATE FUNCTION create_service_account(profile text, new_member text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target text := current_setting('drengi.book');
                    account_id uuid;
            BEGIN
                IF NOT EXISTS(SELECT FROM public.my_books WHERE book=target
                    AND member=current_setting('drengi.member') AND admin) THEN
                    RAISE EXCEPTION 'Administrator required';
                END IF;
                INSERT INTO public.app_users(service) VALUES(true) RETURNING id INTO account_id;
                INSERT INTO public.objects(book,id,kind,name) VALUES(target,new_member,'author',profile);
                INSERT INTO public.book_members(book,member,user_id) VALUES(target,new_member,account_id);
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION create_service_account(text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION create_service_account(text,text) TO "www-data"');

        $this->addSql(<<<'SQL'
            CREATE TABLE api_keys (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), digest text NOT NULL UNIQUE,
                book text NOT NULL, member text NOT NULL, name text NOT NULL, created_at timestamptz NOT NULL DEFAULT now(),
                FOREIGN KEY (book,member) REFERENCES book_members ON DELETE CASCADE
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX api_key_names ON api_keys(book,member,lower(name))');
        $this->addSql('ALTER TABLE api_keys ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE api_keys FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY key_owner ON api_keys USING (
                book=current_setting('drengi.book',true) AND EXISTS (
                    SELECT FROM public.book_people p WHERE p.id=api_keys.member AND p.active
                        AND (p.id=current_setting('drengi.member',true) OR (p.service AND public.book_admin()))))
            SQL);
        $this->addSql(<<<'SQL'
            GRANT SELECT(id,book,member,name,created_at), INSERT(book,member,name,digest), DELETE ON api_keys TO "www-data"
            SQL);
        // A key can establish a member only inside the budget selected by the URL.
        $this->addSql(<<<'SQL'
            CREATE VIEW api_identity WITH (security_barrier=true) AS
                SELECT k.id,k.name,k.member,b.name AS budget,o.name AS profile,u.service
                FROM public.api_keys k JOIN public.books b USING(book)
                JOIN public.book_members m USING(book,member) JOIN public.app_users u ON u.id=m.user_id
                JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
                WHERE k.digest=current_setting('drengi.api_key',true) AND k.book=current_setting('drengi.book',true)
                    AND m.active AND o.kind='author'
            SQL);
        // Bind an archive confirmation to the set of keys it would revoke, including other members' keys.
        $this->addSql(<<<'SQL'
            CREATE VIEW book_key_ids WITH (security_barrier=true) AS
                SELECT id FROM public.api_keys WHERE book=current_setting('drengi.book',true) AND public.book_admin()
            SQL);
        $this->addSql('GRANT SELECT ON api_identity,book_key_ids TO "www-data"');
        // Retire credentials even when the same membership or a previous archive is restored later.
        $this->addSql(<<<'SQL'
            CREATE FUNCTION retire_api_keys() RETURNS trigger
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            BEGIN
                IF TG_TABLE_NAME='books' THEN
                    DELETE FROM public.api_keys WHERE book=OLD.book;
                ELSE
                    DELETE FROM public.api_keys WHERE book=OLD.book AND member=OLD.member;
                END IF;
                RETURN NULL;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION retire_api_keys() FROM PUBLIC');
        $this->addSql(<<<'SQL'
            CREATE TRIGGER retire_member_keys AFTER UPDATE OF active,access_id,user_id ON book_members
                FOR EACH ROW WHEN (OLD.access_id<>NEW.access_id OR NOT NEW.active OR OLD.user_id IS DISTINCT FROM NEW.user_id)
                EXECUTE FUNCTION retire_api_keys()
            SQL);
        $this->addSql(<<<'SQL'
            CREATE TRIGGER retire_book_keys AFTER UPDATE OF generation ON books
                FOR EACH ROW WHEN (OLD.generation<>NEW.generation) EXECUTE FUNCTION retire_api_keys()
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restoring the old schema would lose service accounts.');
    }
}

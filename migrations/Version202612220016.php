<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220016 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        // Unlike generation, this identifier survives a restore. Even two "personal" books are distinct.
        $this->addSql('ALTER TABLE books ADD COLUMN archive_id uuid NOT NULL DEFAULT gen_random_uuid()');
        $this->addSql(<<<'SQL'
            ALTER TABLE objects ADD COLUMN assigned_to text,
                ADD CHECK (assigned_to IS NULL OR (kind='author' AND assigned_to<>id)),
                ADD FOREIGN KEY (book,assigned_to) REFERENCES objects(book,id) DEFERRABLE INITIALLY DEFERRED
            SQL);
        $this->addSql('GRANT UPDATE(assigned_to) ON objects TO "www-data"');
        // Create the local owner from the authenticated session. A historical creator
        // in an archive may be a different person even though both have the key "me".
        $this->addSql(<<<'SQL'
            CREATE FUNCTION create_import_book(title text, zone text, profile text, creator text, people jsonb)
            RETURNS void LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target text := current_setting('drengi.book');
            BEGIN
                PERFORM public.create_book(title,zone,profile);
                IF creator<>'me' THEN
                    UPDATE public.objects SET id=creator WHERE book=target AND id='me';
                    UPDATE public.book_members SET member=creator WHERE book=target AND member='me';
                END IF;
                INSERT INTO public.book_members(book,member,timezone,active)
                    SELECT target,id,timezone,false FROM jsonb_to_recordset(people)
                    AS u(id text,member boolean,timezone text) WHERE u.member AND id<>creator;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION create_import_book(text,text,text,text,jsonb) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION create_import_book(text,text,text,text,jsonb) TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW book_people WITH (security_barrier=true) AS
                SELECT o.id,o.name,o.icon,coalesce(m.active,false) AS active,coalesce(m.admin,false) AS admin,
                    m.user_id IS NOT NULL AS linked,o.assigned_to
                FROM public.objects o LEFT JOIN public.book_members m ON (m.book,m.member)=(o.book,o.id)
                WHERE o.kind='author' AND o.book=current_setting('drengi.book',true)
                    AND EXISTS(SELECT FROM public.book_members a WHERE a.book=o.book AND a.active
                        AND a.member=current_setting('drengi.member',true))
            SQL);
        // Both invitation previews and accept_invitation consult this view.
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW invitation_info WITH (security_barrier=true) AS
                SELECT i.book,b.name,i.target,coalesce(o.name,former.name,i.suggested_name) AS profile,i.expires,
                    t.user_id IS NOT NULL OR former.id IS NOT NULL AS returning_member
                FROM public.book_invitations i JOIN public.books b USING(book)
                    JOIN public.book_members a ON (a.book,a.member)=(i.book,i.issuer)
                    LEFT JOIN public.objects o ON (o.book,o.id)=(i.book,i.target)
                    LEFT JOIN public.book_members t ON (t.book,t.member)=(i.book,i.target)
                    LEFT JOIN public.sessions s ON s.digest=current_setting('drengi.session',true) AND s.expires>now()
                    LEFT JOIN public.book_members m ON m.user_id=s.user_id AND m.book=i.book AND NOT m.active AND i.target IS NULL
                    LEFT JOIN public.objects former ON (former.book,former.id)=(m.book,m.member)
                WHERE i.digest=current_setting('drengi.invite',true) AND i.expires>clock_timestamp()
                    AND a.active AND a.admin AND (i.target IS NULL OR (o.kind='author' AND t.active IS NOT TRUE))
                    AND o.assigned_to IS NULL AND former.assigned_to IS NULL
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restoring the old schema would lose author assignments.');
    }
}

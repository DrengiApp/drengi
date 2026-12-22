<?php
declare(strict_types=1);

namespace Drengi\Migrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version202612220015 extends AbstractMigration
{
    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE app_users (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
                launcher boolean NOT NULL DEFAULT false,
                login text UNIQUE, password_hash text, theme text CHECK(theme IN ('dark','light')),
                CHECK ((login IS NOT NULL AND password_hash IS NOT NULL)
                    OR (launcher AND login IS NULL AND password_hash IS NULL))
            )
            SQL);
        $this->addSql('CREATE UNIQUE INDEX single_launcher ON app_users(launcher) WHERE launcher');
        $this->addSql('INSERT INTO app_users(launcher) VALUES(true)');
        $this->addSql('GRANT SELECT, INSERT(login,password_hash), UPDATE(login,password_hash,theme) ON app_users TO "www-data"');
        $this->addSql('CREATE TABLE login_limits (bucket text PRIMARY KEY, attempts integer NOT NULL, until_at timestamptz NOT NULL)');
        $this->addSql('GRANT SELECT, INSERT, UPDATE, DELETE ON login_limits TO "www-data"');
        $this->addSql('ALTER TABLE sessions ADD COLUMN user_id uuid REFERENCES app_users');
        $this->addSql('DELETE FROM sessions WHERE member<>\'me\'');
        $this->addSql('UPDATE sessions SET user_id=(SELECT id FROM app_users WHERE launcher)');
        $this->addSql('ALTER TABLE sessions DROP COLUMN member, ALTER COLUMN user_id SET NOT NULL');
        $this->addSql('CREATE INDEX user_sessions ON sessions(user_id)');
        $this->addSql('GRANT INSERT(user_id) ON sessions TO "www-data"');
        // An existing profile queues a deferred author FK check. Finish it before the next ALTER TABLE.
        $this->addSql('SET CONSTRAINTS book_members_book_member_fkey IMMEDIATE');
        $this->addSql(<<<'SQL'
            ALTER TABLE book_members
                ADD COLUMN user_id uuid REFERENCES app_users,
                ADD COLUMN admin boolean NOT NULL DEFAULT false,
                ADD COLUMN access_id uuid NOT NULL DEFAULT gen_random_uuid(),
                ADD COLUMN preferences jsonb NOT NULL DEFAULT '{}',
                ADD UNIQUE (user_id,book)
            SQL);
        $this->addSql(<<<'SQL'
            UPDATE book_members SET user_id=(SELECT id FROM app_users WHERE launcher),admin=true
                WHERE book='personal' AND member='me' AND active
            SQL);
        $this->addSql('UPDATE book_members SET active=false WHERE user_id IS NULL');
        $this->addSql(<<<'SQL'
            ALTER TABLE book_members ADD CHECK(NOT active OR user_id IS NOT NULL),
                ADD CHECK(NOT admin OR active)
            SQL);
        $this->addSql('GRANT UPDATE(preferences) ON book_members TO "www-data"');
        $this->addSql('GRANT UPDATE(name) ON books TO "www-data"');
        $this->addSql(<<<'SQL'
            -- The browser never selects a user or a member. Only the digest of its cookie
            -- can resolve an active membership before establishing the usual RLS scope.
            CREATE VIEW my_books WITH (security_barrier=true) AS
                SELECT m.book,b.name,m.member,o.name AS profile,m.admin,m.access_id
                FROM public.sessions s JOIN public.book_members m USING(user_id)
                JOIN public.books b USING(book) JOIN public.objects o ON (o.book,o.id)=(m.book,m.member)
                WHERE s.digest=current_setting('drengi.session',true) AND s.expires>now()
                    AND m.active AND o.kind='author'
            SQL);
        $this->addSql(<<<'SQL'
            CREATE VIEW book_people WITH (security_barrier=true) AS
                SELECT o.id,o.name,o.icon,coalesce(m.active,false) AS active,coalesce(m.admin,false) AS admin,
                    m.user_id IS NOT NULL AS linked
                FROM public.objects o LEFT JOIN public.book_members m ON (m.book,m.member)=(o.book,o.id)
                WHERE o.kind='author' AND o.book=current_setting('drengi.book',true)
                    AND EXISTS(SELECT FROM public.book_members a WHERE a.book=o.book AND a.active
                        AND a.member=current_setting('drengi.member',true))
            SQL);
        $this->addSql('GRANT SELECT ON my_books,book_people TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION book_admin() RETURNS boolean
            LANGUAGE sql STABLE SET search_path=pg_catalog,public,pg_temp AS $$
                SELECT EXISTS(SELECT FROM public.book_members WHERE active AND admin
                    AND book=current_setting('drengi.book',true) AND member=current_setting('drengi.member',true))
            $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION book_admin() FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION book_admin() TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE TABLE book_invitations (
                id uuid PRIMARY KEY DEFAULT gen_random_uuid(), digest text UNIQUE NOT NULL,
                book text NOT NULL REFERENCES books, issuer text NOT NULL, target text,
                suggested_name text, expires timestamptz NOT NULL DEFAULT now()+interval '1 hour',
                CHECK(target IS NULL OR suggested_name IS NULL),
                FOREIGN KEY (book,issuer) REFERENCES book_members,
                FOREIGN KEY (book,target) REFERENCES objects(book,id),
                UNIQUE(book,target)
            )
            SQL);
        $this->addSql('ALTER TABLE book_invitations ENABLE ROW LEVEL SECURITY');
        $this->addSql('ALTER TABLE book_invitations FORCE ROW LEVEL SECURITY');
        $this->addSql(<<<'SQL'
            CREATE POLICY invite_admin ON book_invitations USING (
                book=current_setting('drengi.book',true) AND public.book_admin())
            SQL);
        $this->addSql('GRANT SELECT, INSERT(book,digest,issuer,target,suggested_name,expires), DELETE ON book_invitations TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE VIEW invitation_info WITH (security_barrier=true) AS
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
            SQL);
        $this->addSql('GRANT SELECT ON invitation_info TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION create_book(title text, zone text, profile text) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target_book text := current_setting('drengi.book');
                    owner_id uuid;
            BEGIN
                SELECT user_id INTO STRICT owner_id FROM public.sessions
                    WHERE digest=current_setting('drengi.session') AND expires>now();
                INSERT INTO public.books(book,name,timezone) VALUES (target_book,title,zone);
                INSERT INTO public.objects(book,id,kind,name) VALUES (target_book,'me','author',profile);
                INSERT INTO public.book_members(book,member,user_id,admin) VALUES (target_book,'me',owner_id,true);
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION create_book(text,text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION create_book(text,text,text) TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION accept_invitation(profile_name text, new_member text) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target_book text := current_setting('drengi.book');
                    person uuid;
                    claim text;
                    previous public.book_members%ROWTYPE;
            BEGIN
                SELECT user_id INTO STRICT person FROM public.sessions
                    WHERE digest=current_setting('drengi.session') AND expires>now();
                SELECT target INTO claim FROM public.invitation_info WHERE book=target_book;
                IF NOT FOUND THEN RETURN false; END IF;
                SELECT * INTO previous FROM public.book_members WHERE book=target_book AND user_id=person;
                IF previous.active OR (claim IS NOT NULL AND previous.member IS NOT NULL AND claim<>previous.member)
                    THEN RETURN false; END IF;
                IF previous.member IS NOT NULL THEN
                    UPDATE public.book_members SET active=true,access_id=gen_random_uuid()
                        WHERE book=target_book AND member=previous.member;
                ELSIF claim IS NOT NULL THEN
                    INSERT INTO public.book_members(book,member,user_id) VALUES(target_book,claim,person)
                        ON CONFLICT(book,member) DO UPDATE SET active=true,user_id=person,timezone=NULL,
                            preferences='{}',access_id=gen_random_uuid()
                        WHERE book_members.user_id IS NULL;
                    IF NOT FOUND THEN RETURN false; END IF;
                ELSE
                    INSERT INTO public.objects(book,id,kind,name) VALUES(target_book,new_member,'author',profile_name);
                    INSERT INTO public.book_members(book,member,user_id) VALUES(target_book,new_member,person);
                END IF;
                DELETE FROM public.book_invitations WHERE book=target_book AND digest=current_setting('drengi.invite')
                    AND expires>clock_timestamp();
                IF NOT FOUND THEN RETURN false; END IF;
                IF previous.member IS NOT NULL THEN
                    DELETE FROM public.book_invitations WHERE book=target_book AND target=previous.member;
                END IF;
                RETURN true;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION accept_invitation(text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION accept_invitation(text,text) TO "www-data"');
        $this->addSql(<<<'SQL'
            CREATE FUNCTION change_access(person text, role_name text) RETURNS boolean
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target_book text := current_setting('drengi.book');
            BEGIN
                IF (NOT public.book_admin() AND (person<>current_setting('drengi.member') OR role_name<>'leave'))
                    OR role_name NOT IN ('admin','member','leave') THEN RETURN false; END IF;
                UPDATE public.book_members SET admin=role_name='admin',active=role_name<>'leave',
                    access_id=CASE WHEN role_name='leave' THEN gen_random_uuid() ELSE access_id END
                    WHERE book=target_book AND member=person AND active
                      AND (NOT admin OR role_name='admin' OR EXISTS(SELECT FROM public.book_members
                          WHERE book=target_book AND member<>person AND active AND admin));
                IF NOT FOUND THEN RETURN false; END IF;
                IF role_name<>'admin' THEN
                    DELETE FROM public.book_invitations WHERE book=target_book AND issuer=person;
                END IF;
                RETURN true;
            END $$
            SQL);
        $this->addSql('REVOKE ALL ON FUNCTION change_access(text,text) FROM PUBLIC');
        $this->addSql('GRANT EXECUTE ON FUNCTION change_access(text,text) TO "www-data"');
        // A book archive is portable accounting data. It cannot grant, revoke or reset a local login.
        $this->addSql('ALTER POLICY own_copy ON book_copies USING (book=current_setting(\'drengi.book\',true) AND public.book_admin())');
        $this->addSql('ALTER POLICY owner ON book_sources USING (book=current_setting(\'drengi.book\',true) AND public.book_admin())');
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE VIEW archive_users WITH (security_barrier=true) AS
                SELECT o.id,o.name,m.member IS NOT NULL AS member,
                    CASE WHEN m.user_id IS NULL THEN m.timezone END AS timezone
                FROM public.objects o LEFT JOIN public.book_members m ON (m.book,m.member)=(o.book,o.id)
                WHERE o.kind='author' AND o.book=current_setting('drengi.book',true) AND public.book_admin()
            SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION begin_book_restore(previous bytea) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target_book text := current_setting('drengi.book');
            BEGIN
                IF NOT public.book_admin() OR previous IS NULL OR octet_length(previous)<100 THEN
                    RAISE EXCEPTION 'Invalid restore';
                END IF;
                INSERT INTO public.book_copies(book,archive) VALUES (target_book,previous)
                    ON CONFLICT(book) DO UPDATE SET archive=excluded.archive;
                UPDATE public.books SET fee_category=null,generation=gen_random_uuid() WHERE book=target_book;
                DELETE FROM public.book_invitations WHERE book=target_book;
                DELETE FROM public.book_members WHERE book=target_book AND user_id IS NULL;
                DELETE FROM public.history WHERE book=target_book;
                DELETE FROM public.entries WHERE book=target_book;
                DELETE FROM public.manual_rates WHERE book=target_book;
                DELETE FROM public.rate_rules WHERE book=target_book;
                DELETE FROM public.objects WHERE book=target_book;
                DELETE FROM public.assets WHERE book=target_book;
                DELETE FROM public.icons WHERE book=target_book;
            END $$
            SQL);
        $this->addSql(<<<'SQL'
            CREATE OR REPLACE FUNCTION begin_full_restore(previous bytea, title text, people jsonb, undo boolean) RETURNS void
            LANGUAGE plpgsql SECURITY DEFINER SET search_path=pg_catalog,public,pg_temp AS $$
            DECLARE target_book text := current_setting('drengi.book');
            BEGIN
                PERFORM public.begin_book_restore(previous);
                IF people IS NULL THEN RETURN; END IF;
                UPDATE public.books SET name=title WHERE book=target_book;
                INSERT INTO public.book_members(book,member,timezone,active)
                    SELECT target_book,id,timezone,false FROM jsonb_to_recordset(people) AS u(id text,member boolean,timezone text)
                    WHERE u.member ON CONFLICT (book,member) DO NOTHING;
            END $$
            SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Restore a separate copy from a verified backup.');
    }
}

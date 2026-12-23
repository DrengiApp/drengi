<?php
declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Drengi\{Accounts,Database};
use PHPUnit\Framework\TestCase;

final class InstallationTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $this->db = Database::open();
        self::assertSame('drengi_test',$this->db->fetchOne('SELECT current_database()'));
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->isTransactionActive()) $this->db->rollBack();
    }

    public function testOnlyOwnersCurrentAppVerificationUnlocksAggregates(): void
    {
        $db = $this->db;
        $db->executeStatement("UPDATE app_users SET login='owner',password_hash='fixture' WHERE launcher");
        $db->executeStatement(<<<'SQL'
            INSERT INTO sessions(digest,user_id,expires,verified_until,verified_by)
            SELECT s.digest,u.id,now()+interval '1 day',now()+s.ttl,s.method
            FROM app_users u JOIN (VALUES
                ('owner',true,'app',interval '10 minutes'),
                ('other',false,'app',interval '10 minutes'),
                ('backup',true,'recovery',interval '10 minutes'),
                ('expired',true,'app',interval '-1 second')
            ) s(digest,launcher,method,ttl) ON u.launcher=s.launcher
            SQL);
        $owner = new Accounts($db,'owner');
        self::assertTrue($owner->overview()['user']['installationOwner']);
        self::assertFalse($db->fetchOne('SELECT 1 FROM installation_stats'));
        $db->executeStatement("UPDATE app_users SET otp_secret='fixture',otp_step=1");
        $stats = $db->fetchAssociative('SELECT * FROM installation_stats');
        self::assertSame(2,$stats['users']);
        self::assertSame(2,$stats['books']);
        self::assertSame(391,$stats['operations']); // Neither openings nor the second line of a transfer count.
        self::assertGreaterThan(0,$stats['bytes']);
        self::assertSame([],array_filter($stats,static fn($value)=>!is_int($value)));
        self::assertSame(0,$db->fetchOne('SELECT count(*) FROM books'));
        self::assertCount(1,$owner->overview()['books']);
        foreach (['other','backup','expired'] as $digest) {
            $user = (new Accounts($db,$digest))->overview()['user'];
            self::assertSame($digest!=='other',$user['installationOwner']);
            self::assertFalse($db->fetchOne('SELECT 1 FROM installation_stats'));
        }
    }
}

<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;

final class Database
{
    public static function open(bool $maintenance = false, bool $rates = false): Connection
    {
        // PostgreSQL authenticates the Unix user. No TCP, shared password or URL.
        return DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => '/var/run/postgresql',
            'dbname' => getenv('DRENGI_DATABASE') ?: 'drengi',
            'user' => $rates ? 'nobody' : ($maintenance ? 'postgres' : 'www-data'),
        ]);
    }

    public static function inBook(Connection $db, string $book, callable $action, bool $write = false, string $member = ''): mixed
    {
        return $db->transactional(static function () use ($db, $book, $action, $write, $member) {
            if (!$write) {
                $db->executeStatement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            }
            // Every address of a budget must take the same lock, including retired logins.
            // Compiling the tag search and exchange-rate subqueries can cost more than the entire scan.
            $book = $db->fetchOne("SELECT set_config('drengi.book',public.resolve_book(?),true),
                set_config('drengi.member',?,true), set_config('jit','off',true)", [$book,$member]);
            if ($write) {
                // Serialize changes to the same book, including the reconciliation boundary.
                $db->fetchOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$book]);
            }
            return $action($db);
        });
    }
}

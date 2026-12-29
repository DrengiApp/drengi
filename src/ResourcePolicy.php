<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;

/** Optional installation code. A policy can refuse an action with Problem, never grant access. */
abstract class ResourcePolicy
{
    public static function installed(): ?self
    {
        static $policy;
        return class_exists(LocalResourcePolicy::class) ? ($policy ??= new LocalResourcePolicy()) : null;
    }

    // These run inside the same write transaction and book lock as the change.
    abstract public function created(Connection $db): void;
    abstract public function joined(Connection $db): void;
    abstract public function changeAccess(Connection $db, string $member, string $role): void;
    abstract public function operations(Connection $db, int $count, bool $replace=false): void;
    abstract public function addIcon(Connection $db): void;
    abstract public function originals(Connection $db, int $additionalBytes): void;

    // Read-only. The staged archive is in pg_temp, the current book in public.
    abstract public function checkArchive(Connection $db, int $operations, bool $new, bool $undo): void;

    /** @return array{label:string,used:int,limit:int,owned:list<string>} */
    abstract public function account(Connection $db): array;

    /** @return list<array{label:string,used:int,limit:int,unit?:string}> */
    abstract public function usage(Connection $db): array;
}

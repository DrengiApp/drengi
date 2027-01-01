<?php
declare(strict_types=1);

namespace Drengi;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpFoundation\Request;

/** Optional installation code. A policy can refuse an action with Problem, never grant access. */
abstract class ResourcePolicy
{
    public static function installed(): ?self
    {
        static $policy;
        return class_exists(LocalResourcePolicy::class) ? ($policy ??= new LocalResourcePolicy()) : null;
    }

    public static function required(): self
    {
        return self::installed() ?? throw new Problem('Раздел недоступен в этой сборке.',404);
    }

    // Require Telegram for registration and forbid self-service unlinking.
    public function requiresTelegram(): bool { return false; }

    // Optional exception for password signup with a one-time invitation from the installation owner.
    public function allowsInstallationInvitePassword(): bool { return false; }

    // Use the installation's normal new-account permissions for invitations without a budget.
    public function usesDefaultInviteRights(): bool { return false; }

    // Installation owner with fresh verification, current member, or an independent signed notification.
    public function manage(Connection $db, #[\SensitiveParameter] array $p): array { throw new Problem('Раздел недоступен.',404); }
    public function book(Connection $db, array $viewer, array $p, bool $write): array|\Closure { throw new Problem('Раздел недоступен.',404); }
    public function callback(Connection $db, Request $request): void { throw new Problem('Обработчик недоступен.',404); }

    // Optional responsibility for a hosted budget. Only active admins see or change it.
    public function transferInfo(Connection $db): ?array { return null; }

    // These run inside the same write transaction and book lock as the change.
    public function transfer(Connection $db, array $viewer, array $p): void { throw new Problem('Передача бюджета недоступна.',404); }
    public function writable(Connection $db): void {}
    public function deleting(Connection $db): void {}
    abstract public function created(Connection $db): void;
    abstract public function joined(Connection $db): void;
    abstract public function changeAccess(Connection $db, string $member, string $role): void;
    abstract public function operations(Connection $db, int $count, bool $replace=false): void;
    abstract public function addIcon(Connection $db): void;
    abstract public function originals(Connection $db, int $additionalBytes): void;

    // Read-only. The staged archive is in pg_temp, the current book in public.
    abstract public function checkArchive(Connection $db, int $operations, bool $new, bool $undo): void;

    /** @return array{label:string,used:int,limit:int,owned:list<string>,counted?:list<string>,help?:string} */
    abstract public function account(Connection $db): array;

    /** @return list<array{label:string,used:int,limit:int,unit?:string}> */
    abstract public function usage(Connection $db): array;
}

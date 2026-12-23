<?php
declare(strict_types=1);

namespace Drengi;

// Only a rejected second factor after a valid password may commit a failed attempt.
final class OtpFailure extends \RuntimeException
{
    public function __construct(public readonly string $userId, public readonly Problem $reason)
    {
        parent::__construct($reason->getMessage(), $reason->getCode(), $reason);
    }
}

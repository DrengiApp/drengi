<?php
declare(strict_types=1);

namespace Drengi;

/** One CLI worker per process. Let the current job finish before claiming another. */
final class WorkerStop
{
    private static bool $requested = false;

    public static function listen(): void
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static function () { self::$requested = true; });
    }

    public static function requested(): bool
    {
        return self::$requested;
    }

    /** Only for repeatable reads, never for a message being delivered. */
    public static function interruptible(\CurlHandle $curl): void
    {
        curl_setopt_array($curl,[
            CURLOPT_NOPROGRESS=>false,
            CURLOPT_XFERINFOFUNCTION=>static fn(): int => (int)self::$requested,
        ]);
    }
}

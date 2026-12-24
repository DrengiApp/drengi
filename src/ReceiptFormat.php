<?php
declare(strict_types=1);

namespace Drengi;

/** A trusted list shared by uploads, scanned pages and Telegram. Never dispatch to a class from user input. */
abstract class ReceiptFormat
{
    private const FORMATS = [ReceiptME::class];

    final public static function recognize(string $text): ?array
    {
        foreach (self::FORMATS as $format) {
            $qr = $format::read($text);
            if ($qr!==null) return ['format'=>$format]+$qr;
        }
        return null;
    }

    abstract public static function read(string $text): ?array;

    /** A QR without a remote service can return an empty response and use only its own fields. */
    public static function fetch(array $qr): array
    {
        return [];
    }

    abstract public static function document(array $qr, array $response, bool $original=false): array;
}

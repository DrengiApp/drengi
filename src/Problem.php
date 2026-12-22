<?php
declare(strict_types=1);

namespace Drengi;

final class Problem extends \RuntimeException
{
    public function __construct(string $message, int $status = 422, public array $fields = [])
    {
        parent::__construct($message, $status);
    }

    public static function check(bool $ok, string $error = 'Проверь данные операции.', int $status = 422): void
    {
        if (!$ok) {
            throw new self($error, $status);
        }
    }
}

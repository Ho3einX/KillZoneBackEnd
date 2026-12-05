<?php

declare(strict_types=1);

namespace App\Core\Support;

final class RequestId
{
    private static ?string $current = null;

    public static function generate(): string
    {
        $id = bin2hex(random_bytes(8)) . '-' . bin2hex(random_bytes(4));
        self::$current = $id;
        return $id;
    }

    public static function set(string $id): void
    {
        self::$current = $id;
    }

    public static function current(): ?string
    {
        return self::$current;
    }
}

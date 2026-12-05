<?php

declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use DateTimeZone;

/** UTC clock that tests can freeze/advance. */
final class Clock
{
    private static ?DateTimeImmutable $frozen = null;

    public static function now(): DateTimeImmutable
    {
        return self::$frozen ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    public static function freeze(?DateTimeImmutable $at = null): void
    {
        self::$frozen = ($at ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'));
    }

    public static function advance(string $modifier): void
    {
        self::$frozen = self::now()->modify($modifier);
    }

    public static function unfreeze(): void
    {
        self::$frozen = null;
    }

    /** Database DATETIME(6) representation in UTC. */
    public static function db(?DateTimeImmutable $at = null): string
    {
        return ($at ?? self::now())->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    public static function dbOffset(string $modifier): string
    {
        return self::db(self::now()->modify($modifier));
    }

    /** Convert DB value (UTC) to ISO 8601. */
    public static function iso(?string $dbValue): ?string
    {
        if ($dbValue === null || $dbValue === '') {
            return null;
        }
        $dt = new DateTimeImmutable($dbValue, new DateTimeZone('UTC'));
        return $dt->format('Y-m-d\TH:i:s\Z');
    }

    /** Parse ISO 8601 input from a client into UTC DB format (or null when invalid). */
    public static function parseToDb(string $value): ?string
    {
        try {
            $dt = new DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
        return self::db($dt->setTimezone(new DateTimeZone('UTC')));
    }

    public static function ts(string $dbValue): int
    {
        return (new DateTimeImmutable($dbValue, new DateTimeZone('UTC')))->getTimestamp();
    }
}

<?php

declare(strict_types=1);

namespace App\Core;

/** Minimal .env loader (KEY=VALUE lines, # comments, optional quotes). */
final class Env
{
    private static array $values = [];

    public static function load(string $file): void
    {
        if (!is_file($file) || !is_readable($file)) {
            return;
        }
        foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                continue;
            }
            [$k, $v] = explode('=', $line, 2);
            $k = trim($k);
            $v = trim($v);
            if (strlen($v) >= 2 && (($v[0] === '"' && str_ends_with($v, '"')) || ($v[0] === "'" && str_ends_with($v, "'")))) {
                $v = substr($v, 1, -1);
            }
            self::$values[$k] = $v;
        }
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, self::$values)) {
            $v = self::$values[$key];
        } else {
            $v = getenv($key);
            if ($v === false) {
                return $default;
            }
        }
        return match (strtolower((string) $v)) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => $v,
        };
    }
}

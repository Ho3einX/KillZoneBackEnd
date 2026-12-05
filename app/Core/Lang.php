<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Central Persian message catalog access. All user-facing text is looked up
 * here by key (app/Lang/fa.php). Controllers and services never embed Persian
 * literals directly.
 */
final class Lang
{
    private static ?array $catalog = null;
    private static bool $persianDigits = false;

    private static function catalog(): array
    {
        if (self::$catalog === null) {
            self::$catalog = require dirname(__DIR__) . '/Lang/fa.php';
        }
        return self::$catalog;
    }

    public static function has(string $key): bool
    {
        return self::lookup($key) !== null;
    }

    private static function lookup(string $key): mixed
    {
        $node = self::catalog();
        foreach (explode('.', $key) as $seg) {
            if (!is_array($node) || !array_key_exists($seg, $node)) {
                return null;
            }
            $node = $node[$seg];
        }
        return $node;
    }

    public static function get(string $key, array $params = []): string
    {
        $text = self::lookup($key);
        if (!is_string($text)) {
            $text = self::lookup('errors.generic');
        }
        foreach ($params as $name => $value) {
            if (is_scalar($value) || $value === null) {
                $text = str_replace(':' . $name, (string) $value, $text);
            }
        }
        return self::$persianDigits ? self::toPersianDigits($text) : $text;
    }

    /** Persian label of an API field name. */
    public static function field(string $field): string
    {
        $base = preg_replace('/\.\d+(\.|$)/', '$1', $field) ?? $field;
        $label = self::lookup('fields.' . $base);
        if (!is_string($label)) {
            $parts = explode('.', $base);
            $label = self::lookup('fields.' . end($parts));
        }
        return is_string($label) ? $label : $field;
    }

    /** Persian label for an internal enum value, e.g. label('room_status', 'open'). */
    public static function label(string $group, ?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $l = self::lookup('labels.' . $group . '.' . $value);
        return is_string($l) ? $l : $value;
    }

    public static function usePersianDigits(bool $on): void
    {
        self::$persianDigits = $on;
    }

    public static function toPersianDigits(string $s): string
    {
        return strtr($s, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    /** Normalize Persian/Arabic-Indic digits in client input to ASCII digits. */
    public static function normalizeDigits(string $s): string
    {
        return strtr($s, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
    }
}

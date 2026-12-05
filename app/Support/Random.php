<?php

declare(strict_types=1);

namespace App\Support;

/** Cryptographically secure random helpers. */
final class Random
{
    public static function digits(int $len): string
    {
        $s = '';
        for ($i = 0; $i < $len; $i++) {
            $s .= (string) random_int(0, 9);
        }
        return $s;
    }

    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    public static function string(int $len, string $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789'): string
    {
        $max = strlen($alphabet) - 1;
        $s = '';
        for ($i = 0; $i < $len; $i++) {
            $s .= $alphabet[random_int(0, $max)];
        }
        return $s;
    }

    /** Strong temporary password: mixed classes, 16 chars. */
    public static function password(int $len = 16): string
    {
        $sets = ['ABCDEFGHJKLMNPQRSTUVWXYZ', 'abcdefghijkmnopqrstuvwxyz', '23456789', '!@#$%*-_=+'];
        $chars = [];
        foreach ($sets as $set) {
            $chars[] = $set[random_int(0, strlen($set) - 1)];
        }
        $all = implode('', $sets);
        while (count($chars) < $len) {
            $chars[] = $all[random_int(0, strlen($all) - 1)];
        }
        for ($i = count($chars) - 1; $i > 0; $i--) {
            $j = random_int(0, $i);
            [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
        }
        return implode('', $chars);
    }
}

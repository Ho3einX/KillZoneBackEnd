<?php

declare(strict_types=1);

namespace App\Support;

use App\Core\Lang;

/** Iranian mobile number normalization to 09XXXXXXXXX. */
final class Phone
{
    public static function normalize(string $raw): ?string
    {
        $p = preg_replace('/[\s\-()]/', '', Lang::normalizeDigits(trim($raw))) ?? '';
        if (str_starts_with($p, '+98')) {
            $p = '0' . substr($p, 3);
        } elseif (str_starts_with($p, '0098')) {
            $p = '0' . substr($p, 4);
        } elseif (str_starts_with($p, '98') && strlen($p) === 12) {
            $p = '0' . substr($p, 2);
        } elseif (str_starts_with($p, '9') && strlen($p) === 10) {
            $p = '0' . $p;
        }
        return preg_match('/^09\d{9}$/', $p) ? $p : null;
    }
}

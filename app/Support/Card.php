<?php

declare(strict_types=1);

namespace App\Support;

/** Bank card helpers: Luhn validation and masking. Full numbers never leave the server unmasked. */
final class Card
{
    public static function isValid(string $digits): bool
    {
        if (!preg_match('/^\d{16}$/', $digits)) {
            return false;
        }
        $sum = 0;
        for ($i = 0; $i < 16; $i++) {
            $d = (int) $digits[15 - $i];
            if ($i % 2 === 1) {
                $d *= 2;
                if ($d > 9) {
                    $d -= 9;
                }
            }
            $sum += $d;
        }
        return $sum % 10 === 0;
    }

    public static function mask(?string $digits): ?string
    {
        if ($digits === null || strlen($digits) < 10) {
            return null;
        }
        return substr($digits, 0, 6) . '******' . substr($digits, -4);
    }
}

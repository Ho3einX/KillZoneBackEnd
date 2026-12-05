<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Exact gmail.com policy. Only addresses whose domain is exactly "gmail.com"
 * are accepted (case-insensitive). googlemail.com, gmail.co, subdomains such as
 * mail.gmail.com, IDN lookalikes and trailing dots are rejected.
 *
 * Normalization: trim, lowercase. Gmail dots/plus tags are intentionally NOT
 * stripped by default (see docs/UNRESOLVED_DECISIONS.md), so the stored
 * address is the literal lowercased address.
 */
final class EmailRules
{
    public static function normalizeGmail(string $email, bool $canonicalizeGmail = false): ?string
    {
        $email = trim($email);
        if ($email === '' || strlen($email) > 254) {
            return null;
        }
        // Reject anything non-ASCII (homoglyph / IDN lookalikes) and whitespace.
        if (!preg_match('/^[\x21-\x7E]+$/', $email)) {
            return null;
        }
        $email = strtolower($email);
        if (substr_count($email, '@') !== 1) {
            return null;
        }
        [$local, $domain] = explode('@', $email);
        if ($domain !== 'gmail.com') {
            return null;
        }
        // Gmail local parts: letters, digits, dots, plus (for tags). 1..64 chars.
        if (!preg_match('/^[a-z0-9](?:[a-z0-9.+]{0,62}[a-z0-9])?$/', $local) || str_contains($local, '..')) {
            return null;
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if ($canonicalizeGmail) {
            $local = explode('+', $local)[0];
            $local = str_replace('.', '', $local);
            if ($local === '') {
                return null;
            }
        }
        return $local . '@gmail.com';
    }
}

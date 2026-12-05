<?php

declare(strict_types=1);

namespace App\Support;

/** URL safety checks (allowed schemes, no credentials, no javascript:/data:). */
final class UrlRules
{
    public static function isSafeUrl(string $url, array $schemes = ['https', 'http']): bool
    {
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return false;
        }
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }
        if (!in_array(strtolower($parts['scheme']), $schemes, true)) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        return (bool) filter_var($url, FILTER_VALIDATE_URL);
    }

    /** Host allowlist check for external banner links (empty list = any https host). */
    public static function hostAllowed(string $url, array $allowedHosts): bool
    {
        if (!$allowedHosts) {
            return true;
        }
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        foreach ($allowedHosts as $h) {
            $h = strtolower($h);
            if ($host === $h || str_ends_with($host, '.' . $h)) {
                return true;
            }
        }
        return false;
    }
}

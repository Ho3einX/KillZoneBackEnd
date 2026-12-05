<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Resolves the client IP. X-Forwarded-For / CF-Connecting-IP are honoured ONLY
 * when REMOTE_ADDR is inside an explicitly configured trusted proxy range.
 */
final class TrustedProxies
{
    public function __construct(private readonly array $trusted, private readonly string $header = 'x-forwarded-for')
    {
    }

    public function clientIp(Request $r): string
    {
        $remote = (string) ($r->server['REMOTE_ADDR'] ?? '0.0.0.0');
        if (!filter_var($remote, FILTER_VALIDATE_IP)) {
            $remote = '0.0.0.0';
        }
        if (!$this->trusted || !self::inAny($remote, $this->trusted)) {
            return $remote;
        }
        $raw = $r->header($this->header);
        if (!$raw) {
            return $remote;
        }
        // Walk right-to-left, skipping trusted proxies; first untrusted is the client.
        $chain = array_reverse(array_map('trim', explode(',', $raw)));
        foreach ($chain as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                return $remote;
            }
            if (!self::inAny($ip, $this->trusted)) {
                return $ip;
            }
        }
        return $remote;
    }

    public static function inAny(string $ip, array $ranges): bool
    {
        foreach ($ranges as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    public static function inRange(string $ip, string $range): bool
    {
        if (!str_contains($range, '/')) {
            return $ip === $range;
        }
        [$subnet, $bits] = explode('/', $range, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        $bits = (int) $bits;
        $bytes = intdiv($bits, 8);
        $rem = $bits % 8;
        if (substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        if ($rem === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rem)) & 0xFF);
        return (ord($ipBin[$bytes]) & ord($mask)) === (ord($subBin[$bytes]) & ord($mask));
    }
}

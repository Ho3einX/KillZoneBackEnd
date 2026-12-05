<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;

/**
 * Fixed-window rate limiter persisted in MySQL (shared-hosting friendly: no Redis).
 * Each hit is a single atomic upsert, safe under concurrency.
 */
final class RateLimiter
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return array{allowed: bool, hits: int, retry_after: int} */
    public function hit(string $bucket, int $max, int $windowSeconds): array
    {
        $bucket = substr(hash('sha256', $bucket), 0, 64);
        $now = Clock::db();
        $exp = Clock::dbOffset("+{$windowSeconds} seconds");
        $this->db->run(
            'INSERT INTO rate_limits (bucket, hits, window_start, expires_at) VALUES (?, 1, ?, ?)
             ON DUPLICATE KEY UPDATE
               hits = IF(expires_at <= ?, 1, hits + 1),
               window_start = IF(expires_at <= ?, ?, window_start),
               expires_at = IF(expires_at <= ?, ?, expires_at)',
            [$bucket, $now, $exp, $now, $now, $now, $now, $exp]
        );
        $row = $this->db->one('SELECT hits, expires_at FROM rate_limits WHERE bucket = ?', [$bucket]);
        $hits = (int) ($row['hits'] ?? 1);
        $retry = max(1, Clock::ts($row['expires_at']) - Clock::now()->getTimestamp());
        return ['allowed' => $hits <= $max, 'hits' => $hits, 'retry_after' => $retry];
    }

    /** Count without incrementing. */
    public function peek(string $bucket): int
    {
        $bucket = substr(hash('sha256', $bucket), 0, 64);
        $row = $this->db->one('SELECT hits, expires_at FROM rate_limits WHERE bucket = ?', [$bucket]);
        if (!$row || Clock::ts($row['expires_at']) <= Clock::now()->getTimestamp()) {
            return 0;
        }
        return (int) $row['hits'];
    }

    public function clear(string $bucket): void
    {
        $this->db->run('DELETE FROM rate_limits WHERE bucket = ?', [substr(hash('sha256', $bucket), 0, 64)]);
    }

    public function prune(): int
    {
        return $this->db->run('DELETE FROM rate_limits WHERE expires_at < ?', [Clock::dbOffset('-1 hour')])->rowCount();
    }
}

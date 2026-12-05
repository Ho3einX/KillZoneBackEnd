<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Clock;
use App\Core\Database;

/**
 * Database lease lock preventing duplicate concurrent cron execution
 * (e.g. overlapping cPanel cron runs or a manual HTTP trigger).
 */
final class CronLock
{
    public function __construct(private readonly Database $db)
    {
    }

    public function acquire(string $name, int $ttlSeconds = 300): ?string
    {
        $token = bin2hex(random_bytes(16));
        $now = Clock::db();
        $until = Clock::dbOffset("+{$ttlSeconds} seconds");
        $this->db->run('INSERT IGNORE INTO cron_locks (name, token, locked_until, locked_at) VALUES (?, NULL, ?, NULL)', [$name, $now]);
        $n = $this->db->run(
            'UPDATE cron_locks SET token = ?, locked_until = ?, locked_at = ? WHERE name = ? AND (token IS NULL OR locked_until <= ?)',
            [$token, $until, $now, $name, $now]
        )->rowCount();
        return $n === 1 ? $token : null;
    }

    public function release(string $name, string $token): void
    {
        $this->db->run('UPDATE cron_locks SET token = NULL, last_finished_at = ? WHERE name = ? AND token = ?', [Clock::db(), $name, $token]);
    }
}

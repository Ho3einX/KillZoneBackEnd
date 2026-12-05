<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Clock;
use App\Core\Database;

/**
 * Forward/rollback SQL migrations. Each file in database/migrations returns
 * ['up' => [sql, ...], 'down' => [sql, ...]]. Applied migrations are tracked in
 * schema_migrations with a batch number; rollback reverts the latest batch.
 * Note: MySQL DDL is not transactional; each statement is applied in order.
 */
final class Migrator
{
    public const T = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';

    public function __construct(private readonly Database $db, private readonly string $dir)
    {
    }

    private function ensureTable(): void
    {
        $this->db->run('CREATE TABLE IF NOT EXISTS schema_migrations (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            migration VARCHAR(191) NOT NULL UNIQUE,
            batch INT UNSIGNED NOT NULL,
            applied_at DATETIME(6) NOT NULL
        )' . self::T);
    }

    public function files(): array
    {
        $files = glob($this->dir . '/*.php') ?: [];
        sort($files, SORT_STRING);
        return $files;
    }

    /** @return string[] applied migration names */
    public function migrate(?callable $out = null): array
    {
        $this->ensureTable();
        $done = $this->db->column('SELECT migration FROM schema_migrations');
        $batch = (int) $this->db->value('SELECT COALESCE(MAX(batch), 0) FROM schema_migrations') + 1;
        $applied = [];
        foreach ($this->files() as $file) {
            $name = basename($file, '.php');
            if (in_array($name, $done, true)) {
                continue;
            }
            $def = require $file;
            foreach ($def['up'] as $sql) {
                $this->db->pdo()->exec($sql);
            }
            $this->db->insert('schema_migrations', ['migration' => $name, 'batch' => $batch, 'applied_at' => Clock::db()]);
            $applied[] = $name;
            if ($out) {
                $out("migrated: $name");
            }
        }
        return $applied;
    }

    public function rollback(?callable $out = null): array
    {
        $this->ensureTable();
        $batch = (int) $this->db->value('SELECT COALESCE(MAX(batch), 0) FROM schema_migrations');
        if ($batch === 0) {
            return [];
        }
        $names = $this->db->column('SELECT migration FROM schema_migrations WHERE batch = ? ORDER BY id DESC', [$batch]);
        foreach ($names as $name) {
            $def = require $this->dir . '/' . $name . '.php';
            $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($def['down'] as $sql) {
                $this->db->pdo()->exec($sql);
            }
            $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
            $this->db->run('DELETE FROM schema_migrations WHERE migration = ?', [$name]);
            if ($out) {
                $out("rolled back: $name");
            }
        }
        return $names;
    }

    /** Drop every table (testing / fresh development installs only). */
    public function dropAll(): void
    {
        $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->column('SHOW TABLES') as $t) {
            $this->db->pdo()->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
    }
}

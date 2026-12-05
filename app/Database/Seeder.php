<?php

declare(strict_types=1);

namespace App\Database;

use App\Core\Database;

/**
 * Runs database/seeds/*.php in order. Each seed returns callable(Database $db, bool $demo)
 * and must be idempotent (INSERT IGNORE / existence checks). Seeds contain only
 * safe catalog data and non-production examples; never credentials.
 */
final class Seeder
{
    public function __construct(private readonly Database $db, private readonly ?string $dir = null)
    {
    }

    public function run(?callable $out = null, bool $demo = false): void
    {
        $dir = $this->dir ?? KZ_ROOT . '/database/seeds';
        $files = glob($dir . '/*.php') ?: [];
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $fn = require $file;
            $fn($this->db, $demo);
            if ($out) {
                $out('seeded: ' . basename($file, '.php'));
            }
        }
    }
}

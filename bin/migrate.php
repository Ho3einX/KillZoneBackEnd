<?php

declare(strict_types=1);

/**
 * Usage: php bin/migrate.php [migrate|rollback|status|seed]
 * CLI only.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require dirname(__DIR__) . '/app/bootstrap.php';

$config = \App\Core\Config::fromFile(KZ_ROOT . '/config.php');
$app = new \App\Core\App($config);
$db = $app->get(\App\Core\Database::class);
$migrator = new \App\Database\Migrator($db, KZ_ROOT . '/database/migrations');
$out = static fn (string $l) => fwrite(STDOUT, $l . PHP_EOL);

$cmd = $argv[1] ?? 'migrate';
switch ($cmd) {
    case 'migrate':
        $done = $migrator->migrate($out);
        $out(count($done) . ' migration(s) applied.');
        break;
    case 'rollback':
        $done = $migrator->rollback($out);
        $out(count($done) . ' migration(s) rolled back.');
        break;
    case 'status':
        foreach ($migrator->files() as $f) {
            $name = basename($f, '.php');
            $applied = (bool) $db->value('SELECT 1 FROM schema_migrations WHERE migration = ?', [$name]);
            $out(($applied ? '[x] ' : '[ ] ') . $name);
        }
        break;
    case 'seed':
        (new \App\Database\Seeder($db))->run($out, in_array('--demo', $argv, true));
        break;
    default:
        $out('Unknown command');
        exit(1);
}

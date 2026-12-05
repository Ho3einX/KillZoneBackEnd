<?php

declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';
require dirname(__DIR__) . '/app/bootstrap.php';

// Build schema once per test run.
$config = new \App\Core\Config(require __DIR__ . '/config.testing.php');
$app = new \App\Core\App($config);
$db = $app->get(\App\Core\Database::class);
$migrator = new \App\Database\Migrator($db, KZ_ROOT . '/database/migrations');
$migrator->dropAll();
$migrator->migrate();
// Exercise rollback of the full schema once, then re-apply, to keep down() migrations honest.
if (getenv('KZ_TEST_ROLLBACK') === '1') {
    while ($migrator->rollback()) {
    }
    $migrator->migrate();
}
foreach (['logs', 'uploads', 'private'] as $p) {
    @mkdir($config->get('paths.' . $p), 0777, true);
}

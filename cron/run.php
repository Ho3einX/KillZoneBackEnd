<?php

declare(strict_types=1);

/**
 * KILLZONE cron entry point (CLI only).
 *
 *   php /home/ACCOUNT/killzone/cron/run.php            # all tasks
 *   php /home/ACCOUNT/killzone/cron/run.php rooms push # selected tasks
 *
 * Suggested cPanel cron: every minute -> rooms, push ; every 5 min -> restrictions, suspensions, seasons ; daily -> cleanup.
 * Each task holds a database lease lock, so overlapping runs never execute a task twice.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Forbidden\n");
}

require dirname(__DIR__) . '/app/bootstrap.php';

set_time_limit(240);
$config = \App\Core\Config::fromFile(KZ_ROOT . '/config.php');
$app = new \App\Core\App($config);
$runner = $app->get(\App\Services\CronRunner::class);
$tasks = array_slice($argv, 1) ?: $runner->available();
$result = $runner->run($tasks);
fwrite(STDOUT, json_encode(['ran_at' => gmdate('c'), 'result' => $result], JSON_UNESCAPED_SLASHES) . PHP_EOL);

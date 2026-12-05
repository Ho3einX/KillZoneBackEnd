<?php

declare(strict_types=1);

/**
 * Concurrency test worker: runs ONE service call in its own process with its
 * own DB connection, waits on a start barrier file so all workers hit the
 * database at the same moment, and prints a JSON result.
 * Usage: php worker.php <action> <json-args> <barrier-file>
 */

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/app/bootstrap.php';

[$script, $action, $json, $barrier] = $argv + [null, null, '{}', ''];
$args = json_decode($json, true) ?: [];

$config = new \App\Core\Config(require dirname(__DIR__) . '/config.testing.php');
$app = new \App\Core\App($config);
$db = $app->get(\App\Core\Database::class);
$db->pdo();

// Barrier: spin until the parent creates the file.
$deadline = microtime(true) + 10;
while ($barrier && !file_exists($barrier) && microtime(true) < $deadline) {
    usleep(2000);
}

try {
    $result = match ($action) {
        'register' => $app->get(\App\Modules\Rooms\RoomRegistrationService::class)->registerSolo((int) $args['user_id'], $args['room'], $args['slot'] ?? null, $args['seat'] ?? null),
        'move' => $app->get(\App\Modules\Rooms\RoomRegistrationService::class)->move((int) $args['user_id'], $args['room'], (int) $args['slot'], (int) $args['seat']),
        'accept' => $app->get(\App\Modules\Rooms\RoomInvitationService::class)->accept((int) $args['user_id'], $args['invitation']),
        'deposit_approve' => $app->get(\App\Modules\Deposits\DepositService::class)->approve(new \App\Core\AuthContext('owner', (int) $args['admin_id'], 'cli', []), $args['deposit']),
        'withdraw' => $app->get(\App\Modules\Withdrawals\WithdrawalService::class)->request((int) $args['user_id'], (int) $args['amount'], null),
        'ticket' => $app->get(\App\Modules\Tickets\TicketService::class)->create((int) $args['user_id'], (int) $args['category_id'], $args['title'], $args['body'], []),
        'rollover' => $app->get(\App\Modules\Seasons\SeasonService::class)->rollover($args['trigger'] ?? 'manual', null),
        'settle' => $app->get(\App\Modules\Results\SettlementService::class)->finalize(new \App\Core\AuthContext('owner', (int) $args['admin_id'], 'cli', []), $args['room'], $args['preview_hash'], $args['key']),
        default => throw new RuntimeException('unknown action'),
    };
    echo json_encode(['ok' => true, 'result' => $result], JSON_UNESCAPED_UNICODE);
} catch (\App\Core\ApiException $e) {
    echo json_encode(['ok' => false, 'code' => $e->code(), 'status' => $e->status]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'code' => 'exception', 'message' => get_class($e) . ': ' . $e->getMessage()]);
}

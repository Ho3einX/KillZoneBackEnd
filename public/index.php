<?php

declare(strict_types=1);

/**
 * KILLZONE API front controller. Point the domain's document root at public/.
 * If that is impossible, see README "Deploying without changing the document root".
 */

require dirname(__DIR__) . '/app/bootstrap.php';

ini_set('display_errors', '0');
ini_set('expose_php', '0');
set_time_limit(30);

try {
    $config = \App\Core\Config::fromFile(KZ_ROOT . '/config.php');
    $app = new \App\Core\App($config);
    $request = \App\Core\Request::fromGlobals((string) $config->get('app.base_path', ''));
    $app->handle($request)->send();
} catch (\Throwable $e) {
    error_log('KILLZONE bootstrap failure: ' . get_class($e));
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => 'خطای داخلی سرور رخ داد. لطفاً کمی بعد دوباره تلاش کنید.',
        'data' => null,
        'errors' => null,
        'request_id' => null,
    ], JSON_UNESCAPED_UNICODE);
}

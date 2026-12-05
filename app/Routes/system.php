<?php

declare(strict_types=1);

/** @var \App\Core\Router $router */

use App\Modules\System\SystemController;

$router->get('/api/v1/system/health', [SystemController::class, 'health'], ['rate:public']);
$router->get('/api/v1/system/info', [SystemController::class, 'info'], ['rate:public']);

if (is_file(KZ_ROOT . '/app/Routes/system_extra.php')) {
    require KZ_ROOT . '/app/Routes/system_extra.php';
}

<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Home\HomeController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/home', 'middleware' => ['auth:user', 'maintenance', 'rate:public']], function (Router $r) {
        $r->get('', [HomeController::class, 'dashboard']);
        $r->get('/latest-deposits', [HomeController::class, 'latestDeposits']);
        $r->get('/top-players', [HomeController::class, 'topPlayers']);
        $r->get('/rooms', [HomeController::class, 'rooms']);
    });
    $r->get('/api/v1/owner/dashboard', [HomeController::class, 'ownerDashboard'], ['auth:owner', 'owner']);
};

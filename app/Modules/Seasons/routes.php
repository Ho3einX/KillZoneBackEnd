<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Seasons\SeasonController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/seasons', 'middleware' => ['auth:user,admin,owner', 'maintenance', 'rate:public']], function (Router $r) {
        $r->get('/current', [SeasonController::class, 'current']);
        $r->get('', [SeasonController::class, 'archive']);
        $r->get('/{id}/leaderboard', [SeasonController::class, 'leaderboard']);
    });
    $r->group(['prefix' => '/api/v1/owner/seasons', 'middleware' => ['auth:owner', 'owner']], function (Router $r) {
        $r->post('/rollover', [SeasonController::class, 'rollover'], ['idem']);
        $r->get('/config', [SeasonController::class, 'config']);
        $r->put('/config', [SeasonController::class, 'updateConfig']);
    });
};

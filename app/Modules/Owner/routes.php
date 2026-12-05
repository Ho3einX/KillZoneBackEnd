<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Owner\OwnerController;

return static function (Router $r): void {
    // Settings: Owner sees/edits everything; admins with settings.manage only non-sensitive groups (enforced in service).
    $r->group(['prefix' => '/api/v1/owner', 'middleware' => ['auth:owner', 'owner']], function (Router $r) {
        $r->get('/modules', [OwnerController::class, 'modules']);
        $r->put('/modules', [OwnerController::class, 'updateModules']);
        $r->post('/smtp/test', [OwnerController::class, 'testSmtp']);
        $r->get('/settings', [OwnerController::class, 'index']);
        $r->get('/settings/{group}', [OwnerController::class, 'show']);
        $r->put('/settings/{group}', [OwnerController::class, 'update']);
    });
    $r->group(['prefix' => '/api/v1/admin/settings', 'middleware' => ['auth:admin,owner', 'perm:settings.manage']], function (Router $r) {
        $r->get('', [OwnerController::class, 'index']);
        $r->get('/{group}', [OwnerController::class, 'show']);
        $r->put('/{group}', [OwnerController::class, 'update']);
    });
    $r->post('/api/v1/install', [OwnerController::class, 'install'], ['rate:admin_login']);
    $r->post('/api/v1/cron/run', [OwnerController::class, 'cron'], ['rate:admin_login']);
};

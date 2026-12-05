<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Admins\AdminController;

return static function (Router $r): void {
    $r->get('/api/v1/admin/me', [AdminController::class, 'me'], ['auth:admin,owner,pw']);

    $r->group(['prefix' => '/api/v1/owner', 'middleware' => ['auth:owner', 'owner']], function (Router $r) {
        $r->get('/admins', [AdminController::class, 'index']);
        $r->post('/admins', [AdminController::class, 'store']);
        $r->get('/admins/{id}', [AdminController::class, 'show']);
        $r->patch('/admins/{id}', [AdminController::class, 'update']);
        $r->post('/admins/{id}/disable', [AdminController::class, 'disable']);
        $r->post('/admins/{id}/enable', [AdminController::class, 'enable']);
        $r->post('/admins/{id}/reset-password', [AdminController::class, 'resetPassword']);
        $r->get('/permissions', [AdminController::class, 'permissions']);
        $r->get('/roles', [AdminController::class, 'roles']);
        $r->post('/roles', [AdminController::class, 'storeRole']);
        $r->patch('/roles/{id}', [AdminController::class, 'updateRole']);
        $r->delete('/roles/{id}', [AdminController::class, 'deleteRole']);
    });
};

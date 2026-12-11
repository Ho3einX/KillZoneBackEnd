<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\AppUpdates\AppUpdateController;

return static function (Router $r): void {
    // Public and outside maintenance: an outdated client must always be able to
    // learn that it has to update, even before sign-in or during maintenance.
    $r->get('/api/v1/app/update', [AppUpdateController::class, 'check'], ['rate:public']);
    $r->group(['prefix' => '/api/v1/admin/app-releases', 'middleware' => ['auth:admin,owner', 'perm:app_releases.manage']], function (Router $r) {
        $r->get('', [AppUpdateController::class, 'adminIndex']);
        $r->post('', [AppUpdateController::class, 'store']);
        $r->patch('/{id}', [AppUpdateController::class, 'update']);
        $r->delete('/{id}', [AppUpdateController::class, 'destroy']);
    });
};

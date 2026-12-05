<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Sessions\SessionController;

return static function (Router $r): void {
    foreach (['/api/v1/sessions' => 'auth:user,admin,owner', '/api/v1/admin/sessions' => 'auth:admin,owner'] as $prefix => $auth) {
        $r->group(['prefix' => $prefix, 'middleware' => [$auth, 'rate:public']], function (Router $r) {
            $r->get('', [SessionController::class, 'index']);
            $r->post('/revoke-others', [SessionController::class, 'revokeOthers']);
            $r->put('/current/push-token', [SessionController::class, 'pushToken']);
            $r->delete('/{id}', [SessionController::class, 'revoke']);
        });
    }
    $r->post('/api/v1/auth/logout-all', [SessionController::class, 'logoutAll'], ['auth:user,admin,owner']);
    $r->post('/api/v1/admin/auth/logout-all', [SessionController::class, 'logoutAll'], ['auth:admin,owner']);

    $r->group(['prefix' => '/api/v1/owner/sessions', 'middleware' => ['auth:owner', 'owner']], function (Router $r) {
        $r->get('', [SessionController::class, 'ownerIndex']);
        $r->post('/revoke-account', [SessionController::class, 'ownerRevokeAccount']);
        $r->delete('/{id}', [SessionController::class, 'ownerRevoke']);
    });
};

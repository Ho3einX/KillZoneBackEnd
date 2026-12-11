<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Users\UserController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1', 'middleware' => ['auth:user', 'maintenance', 'rate:public']], function (Router $r) {
        $r->get('/me', [UserController::class, 'me']);
        $r->patch('/me', [UserController::class, 'updateMe']);
        $r->put('/me/privacy', [UserController::class, 'privacy']);
        $r->put('/me/avatar', [UserController::class, 'avatar']);
        $r->get('/me/frames', [UserController::class, 'frames']);
        $r->put('/me/frame', [UserController::class, 'frame']);
        $r->get('/me/restrictions', [UserController::class, 'myRestrictions']);
    });
    $r->get('/api/v1/users/{id}/profile', [UserController::class, 'publicProfile'], ['auth:user,admin,owner', 'maintenance', 'rate:public']);

    $r->group(['prefix' => '/api/v1/admin', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('/users', [UserController::class, 'adminIndex'], ['perm:users.view', 'rate:search']);
        $r->get('/users/{id}', [UserController::class, 'adminShow'], ['perm:users.view']);
        $r->post('/users/{id}/status', [UserController::class, 'adminStatus'], ['perm:users.status']);
        $r->get('/users/{id}/restrictions', [UserController::class, 'adminRestrictions'], ['perm:users.view']);
        $r->post('/users/{id}/restrictions', [UserController::class, 'adminAddRestriction'], ['perm:users.restrict']);
        $r->post('/restrictions/{id}/lift', [UserController::class, 'adminLiftRestriction'], ['perm:users.restrict']);
        $r->get('/restriction-types', [UserController::class, 'restrictionTypes'], ['perm:users.view']);
    });
};

<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Rewards\BadgeController;

return static function (Router $r): void {
    $r->get('/api/v1/badges', [BadgeController::class, 'catalog'], ['auth:user,admin,owner', 'maintenance', 'module:badges', 'rate:public']);
    $r->get('/api/v1/me/badges', [BadgeController::class, 'mine'], ['auth:user', 'maintenance', 'rate:public']);
    $r->group(['prefix' => '/api/v1/admin', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('/badges', [BadgeController::class, 'adminCatalog'], ['perm:badges.manage|badges.grant']);
        $r->post('/badges', [BadgeController::class, 'store'], ['perm:badges.manage']);
        $r->patch('/badges/{id}', [BadgeController::class, 'update'], ['perm:badges.manage']);
        $r->post('/users/{id}/badges', [BadgeController::class, 'grant'], ['perm:badges.grant']);
        $r->get('/users/{id}/badges', [BadgeController::class, 'userHistory'], ['perm:badges.grant|users.view']);
        $r->post('/user-badges/{id}/revoke', [BadgeController::class, 'revoke'], ['perm:badges.grant']);
    });
};

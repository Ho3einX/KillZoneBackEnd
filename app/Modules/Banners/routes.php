<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Banners\BannerController;

return static function (Router $r): void {
    $r->get('/api/v1/banners', [BannerController::class, 'index'], ['auth:user,admin,owner', 'maintenance', 'module:banners', 'rate:public']);
    $r->group(['prefix' => '/api/v1/admin/banners', 'middleware' => ['auth:admin,owner', 'perm:banners.manage']], function (Router $r) {
        $r->get('', [BannerController::class, 'adminIndex']);
        $r->post('', [BannerController::class, 'store']);
        $r->patch('/{id}', [BannerController::class, 'update']);
        $r->delete('/{id}', [BannerController::class, 'destroy']);
    });
};

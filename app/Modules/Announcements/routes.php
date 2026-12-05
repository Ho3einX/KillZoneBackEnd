<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Announcements\AnnouncementController;

return static function (Router $r): void {
    $r->get('/api/v1/announcements', [AnnouncementController::class, 'index'], ['auth:user', 'maintenance', 'module:announcements', 'rate:public']);
    $r->group(['prefix' => '/api/v1/admin/announcements', 'middleware' => ['auth:admin,owner', 'perm:announcements.manage']], function (Router $r) {
        $r->get('', [AnnouncementController::class, 'adminIndex']);
        $r->post('', [AnnouncementController::class, 'store']);
        $r->patch('/{id}', [AnnouncementController::class, 'update']);
        $r->delete('/{id}', [AnnouncementController::class, 'destroy']);
    });
};

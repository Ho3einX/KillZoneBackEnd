<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Notifications\NotificationController;

return static function (Router $r): void {
    foreach (['/api/v1/notifications' => ['auth:user', 'maintenance'], '/api/v1/admin/notifications' => ['auth:admin,owner']] as $prefix => $mw) {
        $r->group(['prefix' => $prefix, 'middleware' => array_merge($mw, ['rate:public'])], function (Router $r) {
            $r->get('', [NotificationController::class, 'index']);
            $r->get('/unread-count', [NotificationController::class, 'unreadCount']);
            $r->post('/read-all', [NotificationController::class, 'readAll']);
            $r->post('/{id}/read', [NotificationController::class, 'read']);
        });
    }
    $r->post('/api/v1/owner/push/test', [NotificationController::class, 'testPush'], ['auth:owner', 'owner']);
};

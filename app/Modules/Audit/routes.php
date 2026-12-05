<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Audit\AuditController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/admin', 'middleware' => ['auth:admin,owner', 'rate:search']], function (Router $r) {
        $r->get('/audit-logs', [AuditController::class, 'logs'], ['perm:audit.view']);
        $r->get('/security-events', [AuditController::class, 'securityEvents'], ['perm:security.view']);
        $r->post('/security-events/{id}/acknowledge', [AuditController::class, 'acknowledge'], ['perm:security.view']);
        $r->get('/login-attempts', [AuditController::class, 'loginAttempts'], ['perm:security.view']);
    });
};

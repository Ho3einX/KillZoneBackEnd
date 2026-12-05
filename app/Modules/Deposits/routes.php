<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Deposits\DepositController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/deposits', 'middleware' => ['auth:user', 'maintenance']], function (Router $r) {
        $r->get('/info', [DepositController::class, 'info'], ['rate:public']);
        $r->get('', [DepositController::class, 'mine'], ['rate:public']);
        $r->post('', [DepositController::class, 'store'], ['module:deposits', 'rate:financial', 'idem']);
        $r->get('/{id}', [DepositController::class, 'show'], ['rate:public']);
    });
    // Staff review keeps working when the module is disabled so pending requests can be resolved.
    $r->group(['prefix' => '/api/v1/admin/deposits', 'middleware' => ['auth:admin,owner', 'perm:deposits.review']], function (Router $r) {
        $r->get('', [DepositController::class, 'adminIndex']);
        $r->get('/{id}', [DepositController::class, 'adminShow']);
        $r->post('/{id}/approve', [DepositController::class, 'approve'], ['rate:financial', 'idem']);
        $r->post('/{id}/reject', [DepositController::class, 'reject'], ['rate:financial', 'idem']);
    });
};

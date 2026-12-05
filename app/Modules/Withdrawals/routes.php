<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Withdrawals\WithdrawalController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/withdrawals', 'middleware' => ['auth:user', 'maintenance']], function (Router $r) {
        $r->get('', [WithdrawalController::class, 'mine'], ['rate:public']);
        $r->post('', [WithdrawalController::class, 'store'], ['module:withdrawals', 'rate:financial', 'idem']);
        $r->post('/{id}/cancel', [WithdrawalController::class, 'cancel'], ['rate:financial', 'idem']);
    });
    $r->group(['prefix' => '/api/v1/admin/withdrawals', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('', [WithdrawalController::class, 'adminIndex'], ['perm:withdrawals.review|withdrawals.process']);
        $r->get('/{id}', [WithdrawalController::class, 'adminShow'], ['perm:withdrawals.review|withdrawals.process']);
        $r->get('/{id}/destination', [WithdrawalController::class, 'destination'], ['perm:withdrawals.process']);
        $r->post('/{id}/approve', [WithdrawalController::class, 'approve'], ['perm:withdrawals.review', 'rate:financial', 'idem']);
        $r->post('/{id}/reject', [WithdrawalController::class, 'reject'], ['perm:withdrawals.review', 'rate:financial', 'idem']);
        $r->post('/{id}/processing', [WithdrawalController::class, 'processing'], ['perm:withdrawals.process', 'rate:financial', 'idem']);
        $r->post('/{id}/complete', [WithdrawalController::class, 'complete'], ['perm:withdrawals.process', 'rate:financial', 'idem']);
    });
};

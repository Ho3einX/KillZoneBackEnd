<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Wallet\WalletController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/wallet', 'middleware' => ['auth:user', 'maintenance']], function (Router $r) {
        $r->get('', [WalletController::class, 'balance'], ['rate:public']);
        $r->get('/transactions', [WalletController::class, 'transactions'], ['rate:public']);
        $r->get('/card', [WalletController::class, 'card'], ['rate:public']);
        $r->post('/card', [WalletController::class, 'submitCard'], ['rate:financial']);
    });
    $r->group(['prefix' => '/api/v1/admin', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('/users/{id}/wallet', [WalletController::class, 'adminUserWallet'], ['perm:finance.reports|wallet.adjust']);
        $r->post('/users/{id}/wallet/adjust', [WalletController::class, 'adjust'], ['perm:wallet.adjust', 'rate:financial', 'idem']);
        $r->get('/card-requests', [WalletController::class, 'cardRequests'], ['perm:cards.review']);
        $r->post('/card-requests/{id}/approve', [WalletController::class, 'approveCard'], ['perm:cards.review']);
        $r->post('/card-requests/{id}/reject', [WalletController::class, 'rejectCard'], ['perm:cards.review']);
        $r->get('/finance/report', [WalletController::class, 'report'], ['perm:finance.reports']);
        $r->get('/finance/reconcile', [WalletController::class, 'reconcile'], ['perm:finance.reports']);
    });
};

<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Tickets\TicketController;

return static function (Router $r): void {
    $r->get('/api/v1/ticket-categories', [TicketController::class, 'categories'], ['auth:user,admin,owner', 'rate:public']);
    $r->group(['prefix' => '/api/v1/tickets', 'middleware' => ['auth:user', 'maintenance']], function (Router $r) {
        $r->get('', [TicketController::class, 'mine'], ['rate:public']);
        $r->post('', [TicketController::class, 'store'], ['module:tickets', 'rate:messages', 'idem:optional']);
        $r->get('/{id}', [TicketController::class, 'show'], ['rate:public']);
        $r->post('/{id}/messages', [TicketController::class, 'message'], ['module:tickets', 'rate:messages']);
        $r->post('/{id}/cancel', [TicketController::class, 'cancel'], ['rate:public']);
        $r->post('/{id}/close', [TicketController::class, 'close'], ['rate:public']);
    });
    $r->group(['prefix' => '/api/v1/admin/tickets', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('', [TicketController::class, 'adminIndex'], ['perm:tickets.view|tickets.reply']);
        $r->get('/{id}', [TicketController::class, 'adminShow'], ['perm:tickets.view|tickets.reply']);
        $r->post('/{id}/accept', [TicketController::class, 'accept'], ['perm:tickets.reply']);
        $r->post('/{id}/messages', [TicketController::class, 'reply'], ['perm:tickets.reply', 'rate:messages']);
        $r->post('/{id}/close', [TicketController::class, 'adminClose'], ['perm:tickets.close']);
        $r->post('/{id}/cancel', [TicketController::class, 'adminCancel'], ['perm:tickets.close']);
    });
    $r->group(['prefix' => '/api/v1/owner/ticket-categories', 'middleware' => ['auth:owner', 'owner']], function (Router $r) {
        $r->get('', [TicketController::class, 'ownerCategories']);
        $r->post('', [TicketController::class, 'createCategory']);
        $r->patch('/{id}', [TicketController::class, 'updateCategory']);
    });
};

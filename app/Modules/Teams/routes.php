<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Teams\TeamController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/teams', 'middleware' => ['auth:user', 'maintenance', 'module:teams', 'rate:public']], function (Router $r) {
        $r->get('', [TeamController::class, 'mine']);
        $r->post('', [TeamController::class, 'store']);
        $r->post('/join', [TeamController::class, 'join']);
        $r->get('/{id}', [TeamController::class, 'show']);
        $r->delete('/{id}', [TeamController::class, 'destroy']);
        $r->get('/{id}/join-requests', [TeamController::class, 'joinRequests']);
        $r->post('/{id}/join-requests/{rid}/approve', [TeamController::class, 'approveJoin']);
        $r->post('/{id}/join-requests/{rid}/reject', [TeamController::class, 'rejectJoin']);
        $r->post('/{id}/invite-code/regenerate', [TeamController::class, 'regenerateCode']);
        $r->post('/{id}/transfer-leader', [TeamController::class, 'transferLeader']);
        $r->delete('/{id}/members/{uid}', [TeamController::class, 'removeMember']);
        $r->post('/{id}/leave', [TeamController::class, 'leave']);
        $r->get('/{id}/leave-requests', [TeamController::class, 'leaveRequests']);
        $r->post('/{id}/leave-requests/{rid}/approve', [TeamController::class, 'approveLeave']);
        $r->post('/{id}/leave-requests/{rid}/reject', [TeamController::class, 'rejectLeave']);
    });
};

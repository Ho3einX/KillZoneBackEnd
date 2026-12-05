<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Results\ResultController;

return static function (Router $r): void {
    $r->get('/api/v1/rooms/{id}/results', [ResultController::class, 'publicShow'], ['auth:user', 'maintenance', 'rate:public']);

    $r->group(['prefix' => '/api/v1/admin/rooms/{id}', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('/results', [ResultController::class, 'show'], ['perm:results.enter|results.publish|results.correct|rooms.view']);
        $r->put('/results', [ResultController::class, 'save'], ['perm:results.enter']);
        $r->post('/absences', [ResultController::class, 'absences'], ['perm:results.enter|rooms.manage_participants']);
        $r->post('/results/publish', [ResultController::class, 'publish'], ['perm:results.publish']);
        $r->post('/results/correct', [ResultController::class, 'correct'], ['perm:results.correct', 'idem']);
        $r->get('/results/history', [ResultController::class, 'history'], ['perm:results.enter|results.publish|results.correct']);
        $r->get('/settlement/preview', [ResultController::class, 'preview'], ['perm:settlements.finalize|results.publish']);
        $r->post('/settlement/finalize', [ResultController::class, 'finalize'], ['perm:settlements.finalize', 'rate:financial', 'idem']);
        $r->get('/settlements', [ResultController::class, 'settlements'], ['perm:settlements.finalize|finance.reports|results.publish']);
    });
};

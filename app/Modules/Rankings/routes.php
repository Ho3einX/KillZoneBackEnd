<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Rankings\RankingController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/rankings', 'middleware' => ['auth:user,admin,owner', 'maintenance', 'module:rankings', 'rate:public']], function (Router $r) {
        $r->get('/tiers', [RankingController::class, 'tiers']);
        $r->get('/tiers/{id}/leaderboard', [RankingController::class, 'leaderboard']);
    });
    $r->get('/api/v1/rankings/me', [RankingController::class, 'me'], ['auth:user', 'maintenance', 'module:rankings', 'rate:public']);
    $r->get('/api/v1/rankings/score-history', [RankingController::class, 'myHistory'], ['auth:user', 'maintenance', 'rate:public']);

    $r->group(['prefix' => '/api/v1/admin/users/{id}', 'middleware' => ['auth:admin,owner']], function (Router $r) {
        $r->get('/score-history', [RankingController::class, 'adminHistory'], ['perm:users.view']);
        $r->post('/score', [RankingController::class, 'adjust'], ['perm:scores.adjust', 'idem']);
    });
    $r->put('/api/v1/owner/rank-tiers', [RankingController::class, 'replaceTiers'], ['auth:owner', 'owner']);
};

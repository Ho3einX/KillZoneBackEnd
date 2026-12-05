<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Security\SecurityController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/owner/ip-blocks', 'middleware' => ['auth:owner', 'owner']], function (Router $r) {
        $r->get('', [SecurityController::class, 'index']);
        $r->post('', [SecurityController::class, 'store']);
        $r->delete('/{id}', [SecurityController::class, 'destroy']);
    });
};

<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Uploads\FileController;

return static function (Router $r): void {
    $r->post('/api/v1/uploads', [FileController::class, 'upload'], ['auth:user,admin,owner', 'maintenance', 'rate:uploads']);
    $r->get('/api/v1/files/{id}/link', [FileController::class, 'link'], ['auth:user,admin,owner', 'rate:public']);
    $r->get('/api/v1/files/{id}', [FileController::class, 'show'], ['rate:public']);
};

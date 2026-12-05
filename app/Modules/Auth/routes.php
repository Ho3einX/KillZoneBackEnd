<?php

declare(strict_types=1);

use App\Core\Router;
use App\Modules\Auth\AuthController;

return static function (Router $r): void {
    $r->group(['prefix' => '/api/v1/auth'], function (Router $r) {
        $r->post('/otp/request', [AuthController::class, 'requestOtp'], ['maintenance', 'rate:public']);
        $r->post('/otp/verify', [AuthController::class, 'verifyOtp'], ['maintenance', 'rate:otp_verify']);
        $r->post('/register', [AuthController::class, 'register'], ['maintenance', 'rate:otp_verify']);
        $r->post('/refresh', [AuthController::class, 'refresh'], ['rate:refresh']);
        $r->post('/logout', [AuthController::class, 'logout'], ['auth:user,admin,owner,pw']);
    });
    $r->group(['prefix' => '/api/v1/admin/auth'], function (Router $r) {
        $r->post('/login', [AuthController::class, 'adminLogin'], ['rate:admin_login']);
        $r->post('/refresh', [AuthController::class, 'refresh'], ['rate:refresh']);
        $r->post('/logout', [AuthController::class, 'logout'], ['auth:admin,owner,pw']);
        $r->post('/change-password', [AuthController::class, 'adminChangePassword'], ['auth:admin,owner,pw', 'rate:admin_login']);
        $r->post('/forgot-password', [AuthController::class, 'adminForgotPassword'], ['rate:public']);
    });
};

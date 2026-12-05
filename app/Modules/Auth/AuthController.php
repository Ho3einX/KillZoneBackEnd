<?php

declare(strict_types=1);

namespace App\Modules\Auth;

use App\Core\Request;
use App\Core\Response;
use App\Core\Validator;
use App\Modules\Sessions\TokenService;
use App\Services\AuditService;
use App\Validators\DeviceValidator;

final class AuthController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly AdminAuthService $adminAuth,
        private readonly TokenService $tokens,
        private readonly AuditService $audit,
    ) {
    }

    public function requestOtp(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['email' => 'required|string|max:254|gmail']);
        $this->auth->requestOtp($v['email']);
        return Response::ok('auth.otp_sent', ['resend_hint_seconds' => 60]);
    }

    public function verifyOtp(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['email' => 'required|string|max:254|gmail', 'code' => 'required|digits_between:6,6'] + DeviceValidator::RULES);
        $res = $this->auth->verifyOtp($v['email'], $v['code'], DeviceValidator::pick($v));
        return Response::ok($res['status'] === 'authenticated' ? 'auth.login_success' : 'auth.registration_required', $res);
    }

    public function register(Request $r): Response
    {
        $v = Validator::validate($r->all(), [
            'registration_token' => 'required|string|max:2048',
            'codm_uid' => 'required|digits_between:5,20',
            'codm_username' => 'required|string|min:2|max:32',
            'phone' => 'required|phone',
            'display_name' => 'required|string|min:2|max:32',
        ] + DeviceValidator::RULES);
        $profile = array_intersect_key($v, array_flip(['codm_uid', 'codm_username', 'phone', 'display_name']));
        $res = $this->auth->completeRegistration($v['registration_token'], $profile, DeviceValidator::pick($v));
        return Response::created('auth.registration_complete', $res);
    }

    public function refresh(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['refresh_token' => 'required|string|max:200']);
        return Response::ok('auth.refreshed', ['tokens' => $this->tokens->refresh($v['refresh_token'])]);
    }

    public function logout(Request $r): Response
    {
        $a = $r->auth;
        $this->tokens->revokeSessionRow($a->sessionId, 'logout', $a->type, $a->id);
        $this->audit->log('session.logout', 'session', $a->sessionId);
        return Response::ok('auth.logged_out');
    }

    public function adminLogin(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['username' => 'required|string|max:64', 'password' => 'required|string|max:200'] + DeviceValidator::RULES);
        $res = $this->adminAuth->login($v['username'], $v['password'], DeviceValidator::pick($v));
        return Response::ok($res['account']['must_change_password'] ? 'auth.must_change_password' : 'auth.login_success', $res);
    }

    public function adminChangePassword(Request $r): Response
    {
        $v = Validator::validate($r->all(), ['current_password' => 'required|string|max:200', 'new_password' => 'required|string|max:200|password']);
        $this->adminAuth->changePassword($r->auth, $v['current_password'], $v['new_password']);
        return Response::ok('auth.password_changed');
    }

    /** Explicitly documented: there is no admin password recovery. */
    public function adminForgotPassword(Request $r): Response
    {
        throw new \App\Core\ApiException('auth.no_password_recovery', 404, [], [], 'no_password_recovery');
    }
}

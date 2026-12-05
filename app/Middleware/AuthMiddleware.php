<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\RequestContext;
use App\Core\Response;
use App\Modules\Sessions\TokenService;

/**
 * auth:<types>[,pw] - requires a valid access token for one of the listed
 * account types (user, admin, owner). Session revocation is checked on every
 * request. Admins with a forced password change may only reach routes that
 * include the "pw" flag (change-password, logout).
 */
final class AuthMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly TokenService $tokens, private readonly RequestContext $ctx)
    {
    }

    public function handle(Request $request, callable $next, array $args): Response
    {
        $token = $request->bearerToken();
        if ($token === null) {
            throw new ApiException('errors.unauthenticated', 401, [], [], 'unauthenticated', ['WWW-Authenticate' => 'Bearer']);
        }
        $auth = $this->tokens->authenticate($token);
        $allowed = array_diff($args, ['pw']);
        if ($allowed && !in_array($auth->type, $allowed, true)) {
            throw ApiException::forbidden();
        }
        if ($auth->type === 'admin' && (int) $auth->account['must_change_password'] === 1 && !in_array('pw', $args, true)) {
            throw new ApiException('auth.must_change_password', 403, [], [], 'must_change_password');
        }
        $request->auth = $auth;
        $this->ctx->auth = $auth;
        return $next($request);
    }
}

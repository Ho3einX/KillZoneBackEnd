<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;

/**
 * perm:<code>[,<code>...] - requires ALL listed permissions (Owner implicitly
 * holds all). Prefix a list with "any|" semantics by using perm-any style codes
 * separated with "|" inside one argument, e.g. perm:results.publish|results.correct.
 */
final class PermissionMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next, array $args): Response
    {
        $auth = $request->auth;
        if (!$auth || !$auth->isStaff()) {
            throw ApiException::forbidden();
        }
        foreach ($args as $arg) {
            $alternatives = explode('|', $arg);
            $ok = false;
            foreach ($alternatives as $perm) {
                if ($auth->can($perm)) {
                    $ok = true;
                    break;
                }
            }
            if (!$ok) {
                throw ApiException::forbidden();
            }
        }
        return $next($request);
    }
}

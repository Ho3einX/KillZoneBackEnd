<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;

/** owner - Owner-only operations, enforced server-side. Must run after auth. */
final class OwnerMiddleware implements MiddlewareInterface
{
    public function handle(Request $request, callable $next, array $args): Response
    {
        if (!$request->auth || !$request->auth->isOwner()) {
            throw new ApiException('errors.owner_only', 403, [], [], 'owner_only');
        }
        return $next($request);
    }
}

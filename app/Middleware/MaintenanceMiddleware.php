<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Services\SettingsService;

/** Blocks player-facing traffic during maintenance mode. Staff (Owner/Admin) traffic continues. */
final class MaintenanceMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function handle(Request $request, callable $next, array $args): Response
    {
        if ($this->settings->bool('maintenance.enabled') && !($request->auth && $request->auth->isStaff())) {
            throw new ApiException('errors.maintenance', 503, [], [], 'maintenance', ['Retry-After' => '600']);
        }
        return $next($request);
    }
}

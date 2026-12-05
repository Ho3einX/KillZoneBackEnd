<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Services\SettingsService;

/**
 * module:<name> - rejects new user-initiated operations when the Owner disabled
 * the module. Records are never deleted; staff routes are not wrapped with this
 * middleware so pending workflows (e.g. deposit review) can still be completed.
 */
final class ModuleMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly SettingsService $settings)
    {
    }

    public function handle(Request $request, callable $next, array $args): Response
    {
        foreach ($args as $module) {
            if (!$this->settings->moduleEnabled($module)) {
                throw new ApiException('errors.module_disabled', 503, [], [], 'module_disabled');
            }
        }
        return $next($request);
    }
}

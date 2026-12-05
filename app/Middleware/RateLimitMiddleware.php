<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Services\RateLimiter;
use App\Services\SettingsService;

/** rate:<group> - separate configurable limits for public, search, uploads, financial, refresh, ... */
final class RateLimitMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly RateLimiter $limiter, private readonly SettingsService $settings)
    {
    }

    public function handle(Request $request, callable $next, array $args): Response
    {
        $group = $args[0] ?? 'public';
        [$max, $window] = $this->settings->get('rate_limits.' . $group, [120, 60]);
        $who = $request->auth ? $request->auth->type . ':' . $request->auth->id : 'ip:' . $request->ip();
        $res = $this->limiter->hit("rl:$group:$who", (int) $max, (int) $window);
        if (!$res['allowed']) {
            throw new ApiException('errors.too_many_requests', 429, ['seconds' => $res['retry_after']], [], 'rate_limited', ['Retry-After' => (string) $res['retry_after']]);
        }
        return $next($request);
    }
}

<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\ApiException;
use App\Core\Request;
use App\Core\Response;
use App\Services\IdempotencyService;

/**
 * idem[:optional] - financial and other sensitive mutations require an
 * Idempotency-Key header (8..100 chars of [A-Za-z0-9_-]). Results are persisted.
 */
final class IdempotencyMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly IdempotencyService $idem)
    {
    }

    public function handle(Request $request, callable $next, array $args): Response
    {
        $key = $request->header('idempotency-key');
        $optional = in_array('optional', $args, true);
        if ($key === null || $key === '') {
            if ($optional) {
                return $next($request);
            }
            throw new ApiException('errors.idempotency_key_required', 400, [], [], 'idempotency_key_required');
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{8,100}$/', $key)) {
            throw new ApiException('errors.idempotency_key_required', 400, [], [], 'idempotency_key_invalid');
        }
        $scope = $request->auth ? $request->auth->type . ':' . $request->auth->id : 'ip:' . $request->ip();
        $endpoint = $request->method . ' ' . $request->path;
        $payload = ['body' => $request->body, 'query' => $request->query];
        return $this->idem->run($scope, $key, $endpoint, $payload, fn () => $next($request));
    }
}

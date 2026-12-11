<?php

declare(strict_types=1);

namespace App\Core;

use App\Core\Support\RequestId;
use App\Services\Mail\ArrayMailer;
use App\Services\Mail\LogMailer;
use App\Services\Mail\MailerInterface;
use App\Services\Mail\SmtpMailer;
use App\Support\Crypto;

/**
 * HTTP kernel: wires the container, runs global protections, routes the
 * request through route middleware to a controller, and renders the JSON
 * envelope. Internal errors never leak details to clients.
 */
final class App
{
    public readonly Container $container;
    public readonly Router $router;

    private const MIDDLEWARE = [
        'auth' => \App\Middleware\AuthMiddleware::class,
        'perm' => \App\Middleware\PermissionMiddleware::class,
        'owner' => \App\Middleware\OwnerMiddleware::class,
        'rate' => \App\Middleware\RateLimitMiddleware::class,
        'module' => \App\Middleware\ModuleMiddleware::class,
        'maintenance' => \App\Middleware\MaintenanceMiddleware::class,
        'idem' => \App\Middleware\IdempotencyMiddleware::class,
    ];

    public function __construct(public readonly Config $config)
    {
        $this->container = new Container();
        $c = $this->container;
        $c->set(Config::class, $config);
        $c->set(Container::class, $c);
        $c->set(self::class, $this);
        $c->set(RequestContext::class, new RequestContext());
        $c->factory(Database::class, fn () => new Database($config->get('db', [])));
        $c->factory(Logger::class, fn () => new Logger(
            $config->get('paths.logs', KZ_ROOT . '/storage/logs'),
            (string) $config->get('log.level', 'info')
        ));
        $c->factory(Crypto::class, fn () => new Crypto((string) $config->get('app.key', '')));
        $c->factory(TrustedProxies::class, fn () => new TrustedProxies(
            (array) $config->get('security.trusted_proxies', []),
            strtolower((string) $config->get('security.forwarded_header', 'x-forwarded-for'))
        ));
        $c->factory(MailerInterface::class, function (Container $c) use ($config) {
            return match ($config->get('mail.driver', 'smtp')) {
                'array' => new ArrayMailer(),
                'log' => new LogMailer($c->get(Logger::class)),
                default => $c->get(SmtpMailer::class),
            };
        });

        \App\Modules\Users\AvatarFrames::$loader = static fn () => [
            $c->get(Database::class)->all('SELECT name, sort_order, min_score, max_score FROM rank_tiers ORDER BY min_score'),
            (array) $c->get(\App\Services\SettingsService::class)->get('avatars.frames', []),
        ];

        $this->router = new Router();
        $router = $this->router;
        foreach (glob(KZ_ROOT . '/app/Modules/*/routes.php') ?: [] as $file) {
            (require $file)($router);
        }
        require KZ_ROOT . '/app/Routes/system.php';
    }

    public function get(string $id): object
    {
        return $this->container->get($id);
    }

    public function handle(Request $request): Response
    {
        RequestId::set($request->requestId);
        $ctx = $this->container->get(RequestContext::class);
        $ctx->reset();
        \App\Modules\Users\AvatarFrames::reset();
        $ctx->requestId = $request->requestId;
        $request->setIp($this->container->get(TrustedProxies::class)->clientIp($request));
        $ctx->ip = $request->ip();
        $ctx->userAgent = $request->userAgent();
        $ctx->endpoint = $request->method . ' ' . $request->path;
        $dev = $request->header('x-device-id');
        $ctx->deviceId = ($dev !== null && preg_match('/^[A-Za-z0-9_\-:.]{4,128}$/', $dev)) ? $dev : null;
        Lang::usePersianDigits(strtolower((string) $request->header('x-digits')) === 'fa');

        try {
            $response = $this->dispatch($request);
        } catch (ApiException $e) {
            $response = Response::error($e);
        } catch (\Throwable $e) {
            $this->container->get(Logger::class)->error('unhandled_exception', [
                'exception' => get_class($e),
                'message' => $e->getMessage(),
                'at' => basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            $response = Response::error(new ApiException('errors.internal', 500, [], [], 'internal_error'));
        }
        $this->applyCors($request, $response);
        $this->applySecurityHeaders($response);
        Lang::usePersianDigits(false);
        return $response->withRequestId($request->requestId);
    }

    private function dispatch(Request $request): Response
    {
        if ($request->method === 'OPTIONS') {
            return new Response(204, null);
        }
        $max = (int) $this->config->get('security.max_body_bytes', 1_048_576);
        $isUpload = str_contains(strtolower((string) $request->header('content-type')), 'multipart/form-data');
        $limit = $isUpload ? (int) $this->config->get('security.max_upload_body_bytes', 8_388_608) : $max;
        if ($request->contentLength() > $limit) {
            throw new ApiException('errors.payload_too_large', 413, [], [], 'payload_too_large');
        }
        if ($this->config->get('security.require_https', false) && !$this->isSecure($request)) {
            throw new ApiException('errors.https_required', 403, [], [], 'https_required');
        }
        if ($request->bodyInvalid) {
            throw new ApiException('errors.invalid_json', 400, [], [], 'invalid_json');
        }

        // Global IP blocklist (temporary automatic blocks and Owner manual blocks).
        if (class_exists(\App\Modules\Security\IpBlockService::class) && !str_starts_with($request->path, '/api/v1/system/health')) {
            $this->container->get(\App\Modules\Security\IpBlockService::class)->assertNotBlocked($request->ip());
        }

        [$route, $params, $otherMethod] = $this->router->match($request->method, $request->path);
        if ($route === null) {
            if ($otherMethod) {
                throw new ApiException('errors.method_not_allowed', 405, [], [], 'method_not_allowed');
            }
            throw new ApiException('errors.route_not_found', 404, [], [], 'route_not_found');
        }
        $request->routeParams = $params;

        $core = function (Request $req) use ($route): Response {
            [$class, $method] = $route['handler'];
            $controller = $this->container->get($class);
            return $controller->$method($req);
        };

        $pipeline = array_reduce(
            array_reverse($route['middleware']),
            function (callable $next, string $spec) {
                [$name, $arg] = array_pad(explode(':', $spec, 2), 2, '');
                $class = self::MIDDLEWARE[$name] ?? throw new \LogicException("Unknown middleware $name");
                $mw = $this->container->get($class);
                $args = $arg === '' ? [] : explode(',', $arg);
                return fn (Request $req) => $mw->handle($req, $next, $args);
            },
            $core
        );
        return $pipeline($request);
    }

    private function isSecure(Request $request): bool
    {
        $https = $request->server['HTTPS'] ?? '';
        if ($https !== '' && strtolower((string) $https) !== 'off') {
            return true;
        }
        $remote = (string) ($request->server['REMOTE_ADDR'] ?? '');
        $trusted = (array) $this->config->get('security.trusted_proxies', []);
        return $trusted && TrustedProxies::inAny($remote, $trusted)
            && strtolower((string) $request->header('x-forwarded-proto')) === 'https';
    }

    private function applyCors(Request $request, Response $response): void
    {
        $origin = $request->header('origin');
        if (!$origin) {
            return;
        }
        $allowed = (array) $this->config->get('cors.allowed_origins', []);
        if (in_array($origin, $allowed, true)) {
            $response->headers['Access-Control-Allow-Origin'] = $origin;
            $response->headers['Vary'] = 'Origin';
            $response->headers['Access-Control-Allow-Methods'] = 'GET, POST, PUT, PATCH, DELETE, OPTIONS';
            $response->headers['Access-Control-Allow-Headers'] = 'Authorization, Content-Type, Idempotency-Key, X-Request-Id, X-Device-Id, X-Digits, X-Cron-Token, X-Install-Token';
            $response->headers['Access-Control-Max-Age'] = '600';
        }
    }

    private function applySecurityHeaders(Response $response): void
    {
        $response->headers += [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; base-uri 'none'",
            'Cross-Origin-Resource-Policy' => 'same-site',
            'Cache-Control' => $response->headers['Cache-Control'] ?? 'no-store',
        ];
        if ($this->config->get('app.env') === 'production' && $this->config->get('security.hsts', true)) {
            $response->headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
    }
}

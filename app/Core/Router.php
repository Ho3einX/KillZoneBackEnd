<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Small regex router. Routes: method, pattern with {param}, handler
 * [ControllerClass, 'method'], middleware list (strings like "auth:user").
 */
final class Router
{
    private array $routes = [];
    private array $groupStack = [];

    public function group(array $attrs, callable $fn): void
    {
        $this->groupStack[] = $attrs;
        $fn($this);
        array_pop($this->groupStack);
    }

    public function add(string $method, string $pattern, array $handler, array $middleware = []): void
    {
        $prefix = '';
        $mw = [];
        foreach ($this->groupStack as $g) {
            $prefix .= $g['prefix'] ?? '';
            $mw = array_merge($mw, $g['middleware'] ?? []);
        }
        $full = rtrim($prefix . $pattern, '/') ?: '/';
        $regex = '#^' . preg_replace('#\{([a-z_]+)\}#', '(?P<$1>[A-Za-z0-9_\-]+)', $full) . '$#';
        $this->routes[] = [
            'method' => strtoupper($method),
            'pattern' => $full,
            'regex' => $regex,
            'handler' => $handler,
            'middleware' => array_merge($mw, $middleware),
        ];
    }

    public function get(string $p, array $h, array $m = []): void { $this->add('GET', $p, $h, $m); }
    public function post(string $p, array $h, array $m = []): void { $this->add('POST', $p, $h, $m); }
    public function put(string $p, array $h, array $m = []): void { $this->add('PUT', $p, $h, $m); }
    public function patch(string $p, array $h, array $m = []): void { $this->add('PATCH', $p, $h, $m); }
    public function delete(string $p, array $h, array $m = []): void { $this->add('DELETE', $p, $h, $m); }

    /** @return array{0: array|null, 1: array, 2: bool} [route, params, pathMatchedOtherMethod] */
    public function match(string $method, string $path): array
    {
        $other = false;
        foreach ($this->routes as $r) {
            if (preg_match($r['regex'], $path, $m)) {
                if ($r['method'] === $method || ($method === 'HEAD' && $r['method'] === 'GET')) {
                    $params = array_filter($m, 'is_string', ARRAY_FILTER_USE_KEY);
                    return [$r, $params, false];
                }
                $other = true;
            }
        }
        return [null, [], $other];
    }

    public function routes(): array
    {
        return $this->routes;
    }
}

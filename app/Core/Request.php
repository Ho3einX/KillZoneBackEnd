<?php

declare(strict_types=1);

namespace App\Core;

/** Immutable-ish HTTP request representation. */
final class Request
{
    public array $attributes = [];
    public array $routeParams = [];
    public string $requestId;
    public ?AuthContext $auth = null;
    private string $ip = '0.0.0.0';

    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        public readonly array $body = [],
        private readonly array $headers = [],
        public readonly array $files = [],
        public readonly array $server = [],
        public readonly string $rawBody = '',
        public readonly bool $bodyInvalid = false,
    ) {
        $this->requestId = Support\RequestId::generate();
    }

    public static function fromGlobals(string $basePath = ''): self
    {
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        $uri = $_SERVER['REQUEST_URI'] ?? '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        if ($basePath !== '' && str_starts_with($path, $basePath)) {
            $path = substr($path, strlen($basePath)) ?: '/';
        }
        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = $v;
            }
        }
        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
        }
        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $_SERVER['CONTENT_LENGTH'];
        }
        $raw = '';
        $body = [];
        $invalid = false;
        $ctype = strtolower($headers['content-type'] ?? '');
        if (str_contains($ctype, 'application/json')) {
            $raw = (string) file_get_contents('php://input', false, null, 0, 2_000_000);
            if ($raw !== '') {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    $invalid = true;
                } else {
                    $body = $decoded;
                }
            }
        } elseif ($_POST) {
            $body = $_POST;
        }
        $r = new self($method, rtrim($path, '/') ?: '/', $_GET, $body, $headers, $_FILES, $_SERVER, $raw, $invalid);
        if (!empty($headers['x-request-id']) && preg_match('/^[A-Za-z0-9\-]{8,64}$/', $headers['x-request-id'])) {
            $r->requestId = $headers['x-request-id'];
        }
        return $r;
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $v = $this->headers[strtolower($name)] ?? $default;
        return $v === null ? null : (string) $v;
    }

    public function headers(): array
    {
        return $this->headers;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        return $this->body[$key] ?? $default;
    }

    public function all(): array
    {
        return $this->body;
    }

    public function queryParam(string $key, mixed $default = null): mixed
    {
        return $this->query[$key] ?? $default;
    }

    public function param(string $key): ?string
    {
        return $this->routeParams[$key] ?? null;
    }

    public function setIp(string $ip): void
    {
        $this->ip = $ip;
    }

    public function ip(): string
    {
        return $this->ip;
    }

    public function userAgent(): string
    {
        return mb_substr((string) $this->header('user-agent', ''), 0, 255);
    }

    public function bearerToken(): ?string
    {
        $h = $this->header('authorization');
        if ($h && preg_match('/^Bearer\s+(\S+)$/i', $h, $m)) {
            return $m[1];
        }
        return null;
    }

    public function contentLength(): int
    {
        return (int) ($this->header('content-length') ?? strlen($this->rawBody));
    }
}

<?php

declare(strict_types=1);

namespace App\Core;

/** HTTP response. JSON envelope: success, message, data, errors, request_id. */
class Response
{
    public array $headers = [];
    public ?string $filePath = null;

    public function __construct(
        public int $status = 200,
        public mixed $payload = null,
        array $headers = [],
    ) {
        $this->headers = $headers;
    }

    public static function ok(string $messageKey, mixed $data = null, array $params = [], int $status = 200): self
    {
        return new self($status, [
            'success' => true,
            'message' => Lang::get($messageKey, $params),
            'data' => $data,
            'errors' => null,
        ]);
    }

    public static function created(string $messageKey, mixed $data = null, array $params = []): self
    {
        return self::ok($messageKey, $data, $params, 201);
    }

    public static function error(ApiException $e): self
    {
        $r = new self($e->status, [
            'success' => false,
            'message' => Lang::get($e->messageKey, $e->params),
            'data' => $e->data,
            'errors' => $e->errors ?: null,
            'code' => $e->code(),
        ], $e->headers);
        return $r;
    }

    public static function file(string $path, string $mime, string $downloadName = 'file'): self
    {
        $r = new self(200, null, [
            'Content-Type' => $mime,
            'Content-Length' => (string) filesize($path),
            'Content-Disposition' => 'inline; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '_', $downloadName) . '"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=300',
        ]);
        $r->filePath = $path;
        return $r;
    }

    public function withRequestId(string $id): self
    {
        if (is_array($this->payload) && array_key_exists('success', $this->payload)) {
            $this->payload['request_id'] = $id;
        }
        $this->headers['X-Request-Id'] = $id;
        return $this;
    }

    public function json(): array
    {
        return is_array($this->payload) ? $this->payload : [];
    }

    public function send(): void
    {
        if (!headers_sent()) {
            http_response_code($this->status);
            foreach ($this->headers as $k => $v) {
                header($k . ': ' . $v);
            }
        }
        if ($this->filePath !== null) {
            readfile($this->filePath);
            return;
        }
        if ($this->payload !== null) {
            if (!isset($this->headers['Content-Type']) && !headers_sent()) {
                header('Content-Type: application/json; charset=utf-8');
            }
            echo json_encode($this->payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }
}

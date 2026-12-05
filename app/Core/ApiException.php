<?php

declare(strict_types=1);

namespace App\Core;

/**
 * A client-safe error. The message is a key in the Persian catalog; it is
 * translated when the response is rendered. Never put internal details here.
 */
class ApiException extends \RuntimeException
{
    public function __construct(
        public readonly string $messageKey,
        public readonly int $status = 400,
        public readonly array $params = [],
        public readonly array $errors = [],
        public readonly ?string $errorCode = null,
        public readonly array $headers = [],
        public readonly mixed $data = null,
    ) {
        parent::__construct($messageKey, $status);
    }

    public static function notFound(string $key = 'errors.not_found'): self
    {
        return new self($key, 404, [], [], 'not_found');
    }

    public static function forbidden(string $key = 'errors.forbidden'): self
    {
        return new self($key, 403, [], [], 'forbidden');
    }

    public static function conflict(string $key, array $params = []): self
    {
        return new self($key, 409, $params, [], 'conflict');
    }

    public static function unprocessable(string $key, array $params = [], ?string $code = null): self
    {
        return new self($key, 422, $params, [], $code ?? 'unprocessable');
    }

    public function code(): string
    {
        if ($this->errorCode !== null) {
            return $this->errorCode;
        }
        $parts = explode('.', $this->messageKey);
        return end($parts) ?: 'error';
    }
}

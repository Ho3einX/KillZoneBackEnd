<?php

declare(strict_types=1);

namespace App\Core;

final class ValidationException extends ApiException
{
    /** @param array<string, string[]> $fieldErrors already translated Persian messages */
    public function __construct(array $fieldErrors)
    {
        parent::__construct('errors.validation', 422, [], $fieldErrors, 'validation_failed');
    }

    public static function field(string $field, string $messageKey, array $params = []): self
    {
        $params['field'] = $params['field'] ?? Lang::field($field);
        return new self([$field => [Lang::get($messageKey, $params)]]);
    }
}

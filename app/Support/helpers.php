<?php

declare(strict_types=1);

use App\Core\Lang;

if (!function_exists('__')) {
    /** Translate a message key from the central Persian catalog. */
    function __(string $key, array $params = []): string
    {
        return Lang::get($key, $params);
    }
}

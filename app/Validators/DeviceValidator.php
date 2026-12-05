<?php

declare(strict_types=1);

namespace App\Validators;

/** Shared validation rules for device/session metadata supplied at login. */
final class DeviceValidator
{
    public const RULES = [
        'device_name' => 'nullable|string|max:100',
        'os' => 'nullable|string|max:30',
        'os_version' => 'nullable|string|max:30',
        'app_version' => 'nullable|string|max:30',
    ];

    public static function pick(array $data): array
    {
        return array_intersect_key($data, self::RULES);
    }
}

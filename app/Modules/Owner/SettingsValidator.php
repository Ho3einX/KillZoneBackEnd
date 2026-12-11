<?php

declare(strict_types=1);

namespace App\Modules\Owner;

use App\Core\ValidationException;
use App\Support\Card;

/**
 * Allowlisted validation of runtime settings: only keys that exist in the
 * defaults are accepted, values must match the default's type, plus specific
 * business constraints below.
 */
final class SettingsValidator
{
    public static function validate(string $group, array $values, array $defaults): array
    {
        $errors = [];
        $out = [];
        foreach ($values as $key => $value) {
            $field = "$group.$key";
            if (!array_key_exists($key, $defaults)) {
                $errors[$key][] = __('settings.key_invalid', ['key' => (string) $key]);
                continue;
            }
            $def = $defaults[$key];
            $ok = match (true) {
                is_bool($def) => is_bool($value),
                is_int($def) => is_int($value) && $value >= 0,
                is_array($def) => is_array($value),
                default => $value === null || is_string($value) || is_int($value),
            };
            if (!$ok) {
                $errors[$key][] = __('validation.in', ['field' => $key]);
                continue;
            }
            $err = self::specific($field, $value);
            if ($err !== null) {
                $errors[$key][] = $err;
                continue;
            }
            $out[$key] = is_string($value) ? trim($value) : $value;
        }
        if ($group === 'fees') {
            $merged = array_merge($defaults, $out);
            if (!($merged['min_platform_fee_bps'] <= $merged['default_platform_fee_bps'] && $merged['default_platform_fee_bps'] <= $merged['max_platform_fee_bps'] && $merged['max_platform_fee_bps'] <= 10000)) {
                $errors['default_platform_fee_bps'][] = __('rooms.platform_fee_out_of_range', ['min' => $merged['min_platform_fee_bps'] / 100, 'max' => $merged['max_platform_fee_bps'] / 100]);
            }
        }
        if ($errors) {
            throw new ValidationException($errors);
        }
        return $out;
    }

    private static function specific(string $field, mixed $v): ?string
    {
        $in = fn (array $allowed) => in_array($v, $allowed, true) ? null : __('validation.in', ['field' => $field]);
        switch ($field) {
            case 'wallet.destination_policy':
                return $in(['any_card', 'registered_card_only']);
            case 'teams.post_match_leave_policy':
                return $in(['immediate', 'leader_approval']);
            case 'smtp.encryption':
                return $in([null, 'tls', 'ssl']);
            case 'smtp.port':
                return $v === null || (is_int($v) && $v > 0 && $v < 65536) ? null : __('validation.in', ['field' => $field]);
            case 'smtp.from_email':
                return $v === null || filter_var($v, FILTER_VALIDATE_EMAIL) ? null : __('validation.email', ['field' => $field]);
            case 'app.display_timezone':
                return in_array($v, \DateTimeZone::listIdentifiers(), true) ? null : __('validation.in', ['field' => $field]);
            case 'app.support_email':
                return $v === '' || $v === null || filter_var($v, FILTER_VALIDATE_EMAIL) ? null : __('validation.email', ['field' => $field]);
            case 'firebase.credentials_path':
                if ($v === null || $v === '') {
                    return null;
                }
                $public = realpath(KZ_ROOT . '/public') ?: KZ_ROOT . '/public';
                return (str_starts_with((string) $v, '/') && !str_starts_with((string) $v, $public) && !str_contains((string) $v, '..')) ? null : __('validation.in', ['field' => $field]);
            case 'fees.default_platform_fee_bps':
            case 'fees.min_platform_fee_bps':
            case 'fees.max_platform_fee_bps':
            case 'rooms.default_refund_policy':
                if (is_array($v)) {
                    foreach (['cancel_refund_bps', 'leave_refund_bps'] as $k) {
                        if (!isset($v[$k]) || !is_int($v[$k]) || $v[$k] < 0 || $v[$k] > 10000) {
                            return __('rooms.refund_policy_invalid');
                        }
                    }
                    return isset($v['leave_allowed']) && is_bool($v['leave_allowed']) ? null : __('rooms.refund_policy_invalid');
                }
                return $v <= 10000 ? null : __('validation.max', ['field' => $field, 'max' => 10000]);
            case 'deposits.destination_cards':
                foreach ($v as $c) {
                    if (!is_array($c) || empty($c['holder']) || !Card::isValid(preg_replace('/\D/', '', (string) ($c['card_number'] ?? '')))) {
                        return __('validation.card_number', ['field' => $field]);
                    }
                }
                return null;
            case 'rate_limits.public':
            case 'rate_limits.search':
            case 'rate_limits.uploads':
            case 'rate_limits.financial':
            case 'rate_limits.refresh':
            case 'rate_limits.otp_verify':
            case 'rate_limits.admin_login':
            case 'rate_limits.messages':
                return (count($v) === 2 && is_int($v[0] ?? null) && is_int($v[1] ?? null) && $v[0] > 0 && $v[1] > 0) ? null : __('validation.in', ['field' => $field]);
            case 'otp.ttl_seconds':
                return $v >= 60 && $v <= 900 ? null : __('validation.in', ['field' => $field]);
            case 'otp.max_attempts':
                return $v >= 1 && $v <= 10 ? null : __('validation.in', ['field' => $field]);
            case 'auth.access_ttl_seconds':
                return $v >= 60 && $v <= 3600 ? null : __('validation.in', ['field' => $field]);
            case 'seasons.length_days':
                return $v >= 1 && $v <= 365 ? null : __('validation.in', ['field' => $field]);
            case 'avatars.allowed':
                foreach ($v as $a) {
                    if (!is_string($a) || !preg_match('/^[a-z0-9_]{2,64}$/', $a)) {
                        return __('validation.in', ['field' => $field]);
                    }
                }
                return $v ? null : __('validation.required', ['field' => $field]);
            case 'avatars.frames':
                $seen = [];
                foreach ($v as $f) {
                    if (!is_array($f) || !is_string($f['key'] ?? null) || !preg_match('/^[a-z0-9_]{2,64}$/', $f['key'])
                        || in_array($f['key'], ['auto', 'none'], true) || isset($seen[$f['key']])
                        || !is_string($f['name'] ?? null) || trim($f['name']) === '' || mb_strlen($f['name']) > 64
                        || !is_bool($f['animated'] ?? null)
                        || !is_int($f['unlock_tier'] ?? null) || $f['unlock_tier'] < 1 || $f['unlock_tier'] > 50) {
                        return __('validation.in', ['field' => $field]);
                    }
                    $seen[$f['key']] = true;
                }
                return null;
            case 'banners.allowed_external_hosts':
                foreach ($v as $h) {
                    if (!is_string($h) || !preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $h)) {
                        return __('validation.in', ['field' => $field]);
                    }
                }
                return null;
        }
        return null;
    }
}

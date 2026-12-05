<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Server-side input validator with allowlisted fields.
 * Rules: required, nullable, string, int, bool, array, min:n, max:n, in:a,b,
 * email, gmail, digits, digits_between:a,b, regex:<pattern>, date, url, uuid,
 * phone, card. Unknown fields are rejected (mass-assignment protection).
 * Returns the normalized data (digits normalized, dates converted to UTC DB form).
 */
final class Validator
{
    public static function validate(array $data, array $rules, bool $rejectUnknown = true): array
    {
        $errors = [];
        $out = [];

        if ($rejectUnknown) {
            foreach (array_keys($data) as $k) {
                if (!array_key_exists($k, $rules)) {
                    $errors[$k][] = Lang::get('validation.unknown_field', ['field' => (string) $k]);
                }
            }
        }

        foreach ($rules as $field => $ruleSpec) {
            $list = is_array($ruleSpec) ? $ruleSpec : explode('|', $ruleSpec);
            $present = array_key_exists($field, $data);
            $value = $data[$field] ?? null;
            $label = Lang::field($field);
            $required = in_array('required', $list, true);
            $nullable = in_array('nullable', $list, true);

            if (is_string($value)) {
                $value = trim($value);
            }
            if (!$present || $value === null || $value === '') {
                if ($required && !($nullable && $present && $value === null)) {
                    $errors[$field][] = Lang::get('validation.required', ['field' => $label]);
                } elseif ($present && $nullable) {
                    $out[$field] = null;
                }
                continue;
            }

            foreach ($list as $rule) {
                [$name, $arg] = array_pad(explode(':', $rule, 2), 2, null);
                $err = null;
                switch ($name) {
                    case 'required':
                    case 'nullable':
                        break;
                    case 'string':
                        if (!is_string($value)) {
                            $err = ['validation.string'];
                        }
                        break;
                    case 'int':
                        if (is_string($value)) {
                            $value = Lang::normalizeDigits($value);
                        }
                        if (is_int($value) || (is_string($value) && preg_match('/^-?\d{1,18}$/', $value))) {
                            $value = (int) $value;
                        } else {
                            $err = ['validation.integer'];
                        }
                        break;
                    case 'bool':
                        if (is_bool($value)) {
                            break;
                        }
                        if (in_array($value, [1, 0, '1', '0', 'true', 'false'], true)) {
                            $value = in_array($value, [1, '1', 'true'], true);
                        } else {
                            $err = ['validation.boolean'];
                        }
                        break;
                    case 'array':
                        if (!is_array($value)) {
                            $err = ['validation.array'];
                        }
                        break;
                    case 'min':
                        $n = (int) $arg;
                        if (is_string($value) && mb_strlen($value) < $n) {
                            $err = ['validation.min_length', ['min' => $n]];
                        } elseif (is_int($value) && $value < $n) {
                            $err = ['validation.min', ['min' => $n]];
                        } elseif (is_array($value) && count($value) < $n) {
                            $err = ['validation.min', ['min' => $n]];
                        }
                        break;
                    case 'max':
                        $n = (int) $arg;
                        if (is_string($value) && mb_strlen($value) > $n) {
                            $err = ['validation.max_length', ['max' => $n]];
                        } elseif (is_int($value) && $value > $n) {
                            $err = ['validation.max', ['max' => $n]];
                        } elseif (is_array($value) && count($value) > $n) {
                            $err = ['validation.max', ['max' => $n]];
                        }
                        break;
                    case 'in':
                        $allowed = explode(',', (string) $arg);
                        if (!is_scalar($value) || !in_array((string) $value, $allowed, true)) {
                            $err = ['validation.in'];
                        }
                        break;
                    case 'email':
                        if (!is_string($value) || !filter_var($value, FILTER_VALIDATE_EMAIL)) {
                            $err = ['validation.email'];
                        }
                        break;
                    case 'gmail':
                        $norm = \App\Support\EmailRules::normalizeGmail(is_string($value) ? $value : '');
                        if ($norm === null) {
                            $err = ['validation.gmail_only'];
                        } else {
                            $value = $norm;
                        }
                        break;
                    case 'digits':
                        $value = Lang::normalizeDigits((string) $value);
                        if (!preg_match('/^\d+$/', $value)) {
                            $err = ['validation.digits'];
                        }
                        break;
                    case 'digits_between':
                        [$a, $b] = array_map('intval', explode(',', (string) $arg));
                        $value = Lang::normalizeDigits((string) $value);
                        if (!preg_match('/^\d+$/', $value) || strlen($value) < $a || strlen($value) > $b) {
                            $err = ['validation.digits_between', ['min' => $a, 'max' => $b]];
                        }
                        break;
                    case 'regex':
                        if (!is_string($value) || !preg_match((string) $arg, $value)) {
                            $err = ['validation.regex'];
                        }
                        break;
                    case 'date':
                        $db = is_string($value) ? Clock::parseToDb($value) : null;
                        if ($db === null || !preg_match('/^\d{4}-\d{2}-\d{2}/', (string) $value)) {
                            $err = ['validation.date'];
                        } else {
                            $value = $db;
                        }
                        break;
                    case 'url':
                        if (!is_string($value) || !\App\Support\UrlRules::isSafeUrl($value)) {
                            $err = ['validation.url'];
                        }
                        break;
                    case 'uuid':
                        if (!is_string($value) || !preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $value)) {
                            $err = ['validation.uuid'];
                        } else {
                            $value = strtolower($value);
                        }
                        break;
                    case 'phone':
                        $p = \App\Support\Phone::normalize((string) $value);
                        if ($p === null) {
                            $err = ['validation.phone'];
                        } else {
                            $value = $p;
                        }
                        break;
                    case 'card':
                        $c = preg_replace('/[\s\-]/', '', Lang::normalizeDigits((string) $value));
                        if (!\App\Support\Card::isValid($c)) {
                            $err = ['validation.card_number'];
                        } else {
                            $value = $c;
                        }
                        break;
                    case 'password':
                        if (!is_string($value) || mb_strlen($value) < 12 || !preg_match('/[A-Za-z]/', $value) || !preg_match('/\d/', $value)) {
                            $err = ['validation.password_weak'];
                        }
                        break;
                    default:
                        throw new \LogicException('Unknown validation rule ' . $name);
                }
                if ($err !== null) {
                    $errors[$field][] = Lang::get($err[0], array_merge(['field' => $label], $err[1] ?? []));
                    break;
                }
            }
            if (!isset($errors[$field])) {
                $out[$field] = $value;
            }
        }

        if ($errors) {
            throw new ValidationException($errors);
        }
        return $out;
    }
}

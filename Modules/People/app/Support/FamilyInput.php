<?php

namespace Modules\People\Support;

use App\Support\ApiResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

final class FamilyInput
{
    public static function only(#[SensitiveParameter] array $data, array $allowed): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) {
            self::invalid('request');
        }
    }

    public static function text(#[SensitiveParameter] mixed $value, string $field, int $max, bool $required = false): ?string
    {
        if ($value === null && ! $required) {
            return null;
        }
        if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
            self::invalid($field);
        }
        $value = Str::trim($value);
        if (mb_strlen($value, 'UTF-8') > $max || ($required && $value === '')) {
            self::invalid($field);
        }

        return $value === '' ? null : $value;
    }

    public static function positiveToken(mixed $value): ?int
    {
        $max = (string) PHP_INT_MAX;
        if (! is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1
            || strlen($value) > strlen($max)
            || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            return null;
        }

        return (int) $value;
    }

    public static function invalid(string $field): never
    {
        throw ValidationException::withMessages([$field => ApiResponse::text('api.errors.validation')]);
    }
}

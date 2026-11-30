<?php

namespace Modules\Employees\Support;

use App\Support\ApiResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Employees\Enums\AttendanceType;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Enums\JobStatus;
use SensitiveParameter;

final class EmployeeInput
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

    public static function job(#[SensitiveParameter] array $data, bool $updating): array
    {
        self::only($data, $updating ? ['name', 'isActive'] : ['name']);
        $status = $updating ? ($data['isActive'] ?? null) : JobStatus::ACTIVE->value;
        if (! is_int($status) || JobStatus::tryFrom($status) === null) {
            self::invalid('isActive');
        }

        return ['name' => self::text($data['name'] ?? null, 'name', 255, required: true), 'isActive' => $status];
    }

    public static function general(#[SensitiveParameter] array $data, bool $updating): array
    {
        $allowed = ['name', 'jobId', 'attendanceType', 'phone', 'address', 'notes', 'photo'];
        self::only($data, $updating ? [...$allowed, 'isActive', 'removePhoto'] : $allowed);
        $job = $data['jobId'] ?? null;
        $attendance = $data['attendanceType'] ?? null;
        $status = $updating ? ($data['isActive'] ?? null) : EmployeeStatus::ACTIVE->value;
        if (! is_int($job) || $job < 1) {
            self::invalid('jobId');
        }
        if (! is_int($attendance) || AttendanceType::tryFrom($attendance) === null) {
            self::invalid('attendanceType');
        }
        if (! is_int($status) || EmployeeStatus::tryFrom($status) === null) {
            self::invalid('isActive');
        }
        $phone = self::text($data['phone'] ?? null, 'phone', 11);
        if ($phone !== null && preg_match('/\A[0-9]{11}\z/', $phone) !== 1) {
            self::invalid('phone');
        }
        if (($data['photo'] ?? null) !== null) {
            self::invalid('photo');
        }
        if (array_key_exists('removePhoto', $data) && ! is_bool($data['removePhoto'])) {
            self::invalid('removePhoto');
        }

        return [
            'name' => self::text($data['name'] ?? null, 'name', 255, required: true),
            'jobId' => $job,
            'attendanceType' => $attendance,
            'phone' => $phone,
            'address' => self::text($data['address'] ?? null, 'address', 500),
            'notes' => self::text($data['notes'] ?? null, 'notes', 2000),
            'isActive' => $status,
            'removePhoto' => $data['removePhoto'] ?? false,
        ];
    }

    // Actions receive canonical fields, not the raw request. Revalidate
    // without allowing create-time status or account overrides.
    public static function canonicalJob(#[SensitiveParameter] array $fields, bool $updating): array
    {
        if (! $updating) {
            if (($fields['isActive'] ?? null) !== JobStatus::ACTIVE->value) {
                self::invalid('isActive');
            }
            unset($fields['isActive']);
        }

        return self::job($fields, $updating);
    }

    public static function canonicalGeneral(#[SensitiveParameter] array $fields, bool $updating): array
    {
        if (! $updating) {
            if (($fields['isActive'] ?? null) !== EmployeeStatus::ACTIVE->value || ($fields['removePhoto'] ?? null) !== false) {
                self::invalid('request');
            }
            unset($fields['isActive'], $fields['removePhoto']);
        }

        return self::general($fields, $updating);
    }

    public static function invalid(string $field): never
    {
        throw ValidationException::withMessages([$field => ApiResponse::text('api.errors.validation')]);
    }
}

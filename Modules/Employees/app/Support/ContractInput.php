<?php

namespace Modules\Employees\Support;

use Modules\Employees\Enums\CompensationType;
use Modules\Employees\Enums\ContractStatus;
use SensitiveParameter;
use stdClass;

final class ContractInput
{
    public const MAX_VERSION = 4294967295;

    private const TERMS = ['compensationType', 'monthlySalary', 'classRate', 'startDate', 'endDate', 'notes'];

    public static function store(#[SensitiveParameter] array $data, bool $canonical = false): array
    {
        EmployeeInput::only($data, [...self::TERMS, 'closePreviousContract']);
        $fields = self::terms($data);
        if (array_key_exists('closePreviousContract', $data)) {
            $confirmation = $data['closePreviousContract'];
            if ($confirmation instanceof stdClass) {
                $confirmation = get_object_vars($confirmation);
            } elseif (! $canonical || ! is_array($confirmation)) {
                EmployeeInput::invalid('closePreviousContract');
            }
            EmployeeInput::only($confirmation, ['id', 'version', 'reason']);
            $id = $confirmation['id'] ?? null;
            if (! is_int($id) || $id < 1) {
                EmployeeInput::invalid('closePreviousContract.id');
            }
            $fields['closePreviousContract'] = [
                'id' => $id,
                'version' => self::version($confirmation['version'] ?? null, 'closePreviousContract.version'),
                'reason' => EmployeeInput::text($confirmation['reason'] ?? null, 'closePreviousContract.reason', 2000, required: true),
            ];
        }

        return $fields;
    }

    public static function update(#[SensitiveParameter] array $data): array
    {
        EmployeeInput::only($data, [...self::TERMS, 'version']);
        $version = self::version($data['version'] ?? null);
        if (array_diff(array_keys($data), ['notes', 'version']) === []) {
            if (! array_key_exists('notes', $data)) {
                EmployeeInput::invalid('notes');
            }

            return ['notes' => EmployeeInput::text($data['notes'], 'notes', 2000), 'version' => $version];
        }

        return self::terms($data) + ['version' => $version];
    }

    public static function terminate(#[SensitiveParameter] array $data): array
    {
        EmployeeInput::only($data, ['endDate', 'reason', 'version']);

        return [
            'endDate' => self::date($data['endDate'] ?? null, 'endDate'),
            'reason' => EmployeeInput::text($data['reason'] ?? null, 'reason', 2000, required: true),
            'version' => self::version($data['version'] ?? null),
        ];
    }

    public static function delete(#[SensitiveParameter] array $data, bool $canonical = false): array
    {
        EmployeeInput::only($data, ['version']);
        $value = $data['version'] ?? null;
        if (! $canonical) {
            $value = EmployeeInput::positiveToken($value);
        }

        return ['version' => self::version($value)];
    }

    public static function index(#[SensitiveParameter] array $data): array
    {
        EmployeeInput::only($data, ['filter', 'sort', 'page', 'perPage']);
        $filter = array_key_exists('filter', $data) ? $data['filter'] : [];
        if (! is_array($filter) || array_diff(array_keys($filter), ['compensationType', 'status', 'startDateFrom', 'startDateTo']) !== []) {
            EmployeeInput::invalid('filter');
        }
        $type = $status = $from = $to = null;
        foreach (['compensationType' => CompensationType::class, 'status' => ContractStatus::class] as $field => $enum) {
            if (array_key_exists($field, $filter)) {
                $value = EmployeeInput::positiveToken($filter[$field]);
                if ($value === null || $enum::tryFrom($value) === null) {
                    EmployeeInput::invalid('filter.'.$field);
                }
                if ($field === 'compensationType') {
                    $type = $value;
                } else {
                    $status = $value;
                }
            }
        }
        if (array_key_exists('startDateFrom', $filter)) {
            $from = self::date($filter['startDateFrom'], 'filter.startDateFrom');
        }
        if (array_key_exists('startDateTo', $filter)) {
            $to = self::date($filter['startDateTo'], 'filter.startDateTo');
        }
        if ($from !== null && $to !== null && $to < $from) {
            EmployeeInput::invalid('filter.startDateTo');
        }
        $sort = array_key_exists('sort', $data) ? $data['sort'] : '-startDate';
        if (! in_array($sort, ['id', '-id', 'startDate', '-startDate'], true)) {
            EmployeeInput::invalid('sort');
        }
        $page = self::page($data, 'page', 1);
        $perPage = min(self::page($data, 'perPage', 15), 100);

        return [
            'requested' => $filter,
            'compensationType' => $type,
            'status' => $status,
            'startDateFrom' => $from,
            'startDateTo' => $to,
            'sort' => $sort,
            'page' => $page,
            'perPage' => $perPage,
        ];
    }

    public static function version(#[SensitiveParameter] mixed $value, string $field = 'version'): int
    {
        if (! is_int($value) || $value < 1 || $value > self::MAX_VERSION) {
            EmployeeInput::invalid($field);
        }

        return $value;
    }

    public static function date(#[SensitiveParameter] mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            EmployeeInput::invalid($field);
        }

        return $value;
    }

    private static function terms(#[SensitiveParameter] array $data): array
    {
        $type = $data['compensationType'] ?? null;
        if (! is_int($type) || CompensationType::tryFrom($type) === null) {
            EmployeeInput::invalid('compensationType');
        }
        $kind = CompensationType::from($type);
        $monthly = self::amount($data['monthlySalary'] ?? null, 'monthlySalary', $kind !== CompensationType::PER_CLASS);
        $rate = self::amount($data['classRate'] ?? null, 'classRate', $kind !== CompensationType::FIXED_MONTHLY);
        $start = self::date($data['startDate'] ?? null, 'startDate');
        $end = ($data['endDate'] ?? null) === null ? null : self::date($data['endDate'], 'endDate');
        if ($end !== null && $end < $start) {
            EmployeeInput::invalid('endDate');
        }

        return [
            'compensationType' => $type,
            'monthlySalary' => $monthly,
            'classRate' => $rate,
            'startDate' => $start,
            'endDate' => $end,
            'notes' => EmployeeInput::text($data['notes'] ?? null, 'notes', 2000),
        ];
    }

    private static function amount(#[SensitiveParameter] mixed $value, string $field, bool $required): ?string
    {
        if (! $required) {
            if ($value !== null) {
                EmployeeInput::invalid($field);
            }

            return null;
        }
        if (! is_string($value) || preg_match('/\A(0|[1-9][0-9]{0,9})(?:\.([0-9]{1,2}))?\z/', $value, $parts) !== 1) {
            EmployeeInput::invalid($field);
        }
        $decimal = $parts[1].'.'.str_pad($parts[2] ?? '', 2, '0');
        if ($decimal === '0.00') {
            EmployeeInput::invalid($field);
        }

        return $decimal;
    }

    private static function page(#[SensitiveParameter] array $data, string $field, int $default): int
    {
        if (! array_key_exists($field, $data)) {
            return $default;
        }
        $value = $data[$field];
        if (! is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1) {
            EmployeeInput::invalid($field);
        }

        return EmployeeInput::positiveToken(ltrim($value, '0')) ?? EmployeeInput::invalid($field);
    }
}

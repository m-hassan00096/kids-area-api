<?php

namespace Modules\Activities\Support;

use App\Support\ApiResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Activities\Enums\DayOfWeek;
use SensitiveParameter;
use stdClass;

final class ActivityGroupInput
{
    private const MAX_CAPACITY = 4294967295;

    private const MUTABLE_FIELDS = ['name', 'capacity', 'startDate', 'endDate', 'isActive', 'trainerIds', 'schedules'];

    // Structural validation only. Reference ownership, the business clock,
    // eligibility and history must be checked by Actions under locks.
    public static function validate(#[SensitiveParameter] array $data, bool $updating): array
    {
        self::only($data, [...self::MUTABLE_FIELDS, $updating ? 'effectiveFrom' : 'activityId']);
        $name = $data['name'] ?? null;
        if (! is_string($name) || ! mb_check_encoding($name, 'UTF-8')) {
            self::invalid('name');
        }
        $name = Str::trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            self::invalid('name');
        }

        $capacity = $data['capacity'] ?? null;
        if ($capacity !== null && (! is_int($capacity) || $capacity < 1 || $capacity > self::MAX_CAPACITY)) {
            self::invalid('capacity');
        }
        $start = self::date($data['startDate'] ?? null, 'startDate');
        $end = ($data['endDate'] ?? null) === null ? null : self::date($data['endDate'], 'endDate');
        if ($end !== null && $end < $start) {
            self::invalid('endDate');
        }

        $active = array_key_exists('isActive', $data) ? $data['isActive'] : ($updating ? null : true);
        if (! is_bool($active)) {
            self::invalid('isActive');
        }

        $fields = [
            'name' => $name,
            'capacity' => $capacity,
            'startDate' => $start,
            'endDate' => $end,
            'isActive' => $active,
            'trainerIds' => self::trainers($data['trainerIds'] ?? null),
            'schedules' => self::schedules($data['schedules'] ?? null, $updating),
        ];
        if (! $updating) {
            $fields['activityId'] = self::id($data['activityId'] ?? null, 'activityId');
        } elseif (array_key_exists('effectiveFrom', $data)) {
            $fields['effectiveFrom'] = self::date($data['effectiveFrom'], 'effectiveFrom');
        }

        return $fields;
    }

    public static function index(#[SensitiveParameter] array $data): array
    {
        self::only($data, ['filter', 'sort', 'page', 'perPage']);
        $filter = array_key_exists('filter', $data) ? $data['filter'] : [];
        if (! is_array($filter)) {
            self::invalid('filter');
        }
        self::only($filter, ['search', 'activityId', 'trainerId', 'isActive'], 'filter');

        $search = null;
        if (array_key_exists('search', $filter)) {
            $search = $filter['search'];
            if (! is_string($search) || ! mb_check_encoding($search, 'UTF-8') || mb_strlen($search) > 255) {
                self::invalid('filter.search');
            }
        }
        $ids = ['activityId' => null, 'trainerId' => null];
        foreach (array_keys($ids) as $field) {
            if (array_key_exists($field, $filter)) {
                $ids[$field] = self::positiveToken($filter[$field]) ?? self::invalid('filter.'.$field);
            }
        }

        $active = null;
        if (array_key_exists('isActive', $filter)) {
            $active = match ($filter['isActive']) {
                '0' => false,
                '1' => true,
                default => self::invalid('filter.isActive'),
            };
        }
        $sort = array_key_exists('sort', $data) ? $data['sort'] : '-id';
        if (! in_array($sort, ['id', '-id', 'name', '-name'], true)) {
            self::invalid('sort');
        }

        return [
            'requested' => $filter,
            'search' => $search,
            'activityId' => $ids['activityId'],
            'trainerId' => $ids['trainerId'],
            'isActive' => $active,
            'sort' => $sort,
            'page' => self::page($data, 'page', 1),
            'perPage' => min(self::page($data, 'perPage', 15), 100),
        ];
    }

    private static function trainers(mixed $value): array
    {
        $ids = self::boundedList($value, 10, 'trainerIds');
        $seen = [];
        foreach ($ids as $index => $id) {
            $field = 'trainerIds.'.$index;
            $id = self::id($id, $field);
            if (isset($seen[$id])) {
                self::invalid($field);
            }
            $seen[$id] = true;
        }

        return $ids;
    }

    private static function schedules(mixed $value, bool $updating): array
    {
        $slots = self::boundedList($value, 50, 'schedules');
        $keys = [];
        $canonical = [];
        $byDay = [];
        foreach ($slots as $index => $slot) {
            $field = 'schedules.'.$index;
            if ($slot instanceof stdClass) {
                $slot = get_object_vars($slot);
            }
            // Named fields exclude raw JSON arrays. Canonical associative
            // arrays may be revalidated by the trusted Action boundary.
            if (! is_array($slot)) {
                self::invalid($field);
            }
            self::only($slot, $updating ? ['dayOfWeek', 'startTime', 'endTime', 'slotKey'] : ['dayOfWeek', 'startTime', 'endTime'], $field);

            $day = $slot['dayOfWeek'] ?? null;
            if (! is_int($day) || DayOfWeek::tryFrom($day) === null) {
                self::invalid($field.'.dayOfWeek');
            }
            $start = self::time($slot['startTime'] ?? null, $field.'.startTime');
            $end = self::time($slot['endTime'] ?? null, $field.'.endTime');
            if ($end <= $start) {
                self::invalid($field.'.endTime');
            }

            $normalized = ['dayOfWeek' => $day, 'startTime' => $start, 'endTime' => $end];
            if (array_key_exists('slotKey', $slot)) {
                $key = $slot['slotKey'];
                if (! is_string($key) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key) !== 1 || isset($keys[$key])) {
                    self::invalid($field.'.slotKey');
                }
                $keys[$key] = true;
                $normalized['slotKey'] = $key;
            }
            $canonical[] = $normalized;
            $byDay[$day][] = ['start' => $start, 'end' => $end, 'index' => $index];
        }

        foreach ($byDay as $intervals) {
            usort($intervals, static fn (array $a, array $b): int => [$a['start'], $a['index']] <=> [$b['start'], $b['index']]);
            $previousEnd = null;
            foreach ($intervals as $interval) {
                // Half-open intervals: exact adjacency is valid.
                if ($previousEnd !== null && $interval['start'] < $previousEnd) {
                    self::invalid('schedules.'.$interval['index'].'.startTime');
                }
                $previousEnd = $interval['end'];
            }
        }

        return $canonical;
    }

    private static function boundedList(mixed $value, int $max, string $field): array
    {
        if (! is_array($value) || ! array_is_list($value) || $value === [] || count($value) > $max) {
            self::invalid($field);
        }

        return $value;
    }

    private static function id(mixed $value, string $field): int
    {
        if (! is_int($value) || $value < 1) {
            self::invalid($field);
        }

        return $value;
    }

    private static function date(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/\A([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})\z/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            self::invalid($field);
        }

        return $value;
    }

    private static function time(mixed $value, string $field): string
    {
        if (! is_string($value) || preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value) !== 1) {
            self::invalid($field);
        }

        return $value;
    }

    private static function positiveToken(mixed $value): ?int
    {
        $max = (string) PHP_INT_MAX;
        if (! is_string($value) || preg_match('/\A[1-9][0-9]*\z/', $value) !== 1 || strlen($value) > strlen($max)
            || (strlen($value) === strlen($max) && strcmp($value, $max) > 0)) {
            return null;
        }

        return (int) $value;
    }

    private static function page(array $data, string $field, int $default): int
    {
        if (! array_key_exists($field, $data)) {
            return $default;
        }
        $value = $data[$field];
        if (! is_string($value) || preg_match('/\A[0-9]+\z/', $value) !== 1) {
            self::invalid($field);
        }

        return self::positiveToken(ltrim($value, '0')) ?? self::invalid($field);
    }

    private static function only(array $data, array $allowed, string $field = 'request'): void
    {
        if (array_diff(array_keys($data), $allowed) !== []) {
            self::invalid($field);
        }
    }

    private static function invalid(string $field): never
    {
        throw ValidationException::withMessages([$field => ApiResponse::text('api.errors.validation')]);
    }
}

<?php

namespace Modules\Activities\Support;

use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use JsonException;
use LogicException;
use SensitiveParameter;
use stdClass;

final class ActivityClassInput
{
    private const FILTERS = ['activityId', 'groupId', 'trainerId', 'status', 'dateFrom', 'dateTo', 'isMaterialized'];

    public static function index(Request $request): array
    {
        self::method($request, 'GET');
        self::emptyBody($request);
        $raw = self::rawQuery($request);
        if (strlen($raw) > 8192) {
            self::invalid('filter');
        }

        // PHP's normalized query bag collapses repeated keys, aliases and
        // scalar/array collisions. Inspect the bounded original transport.
        $data = [];
        $seen = [];
        if ($raw !== '') {
            foreach (explode('&', $raw) as $pair) {
                $parts = explode('=', $pair, 2);
                if (count($parts) !== 2 || preg_match('/%(?![0-9a-fA-F]{2})/', $pair) === 1) {
                    self::invalid('filter');
                }
                [$name, $value] = array_map(urldecode(...), $parts);
                if (isset($seen[$name])) {
                    self::invalid('filter');
                }
                $seen[$name] = true;
                if (in_array($name, ['page', 'perPage'], true)) {
                    $data[$name] = $value;
                } elseif (preg_match('/\Afilter\[([A-Za-z]+)\]\z/', $name, $match) === 1 && in_array($match[1], self::FILTERS, true)) {
                    $data['filter'][$match[1]] = $value;
                } else {
                    self::invalid('filter');
                }
            }
        }

        $parsed = $request->query->all();
        if (self::orderedQuery($data) !== self::orderedQuery($parsed)) {
            self::invalid('filter');
        }
        $filter = $data['filter'] ?? [];
        $from = self::date($filter['dateFrom'] ?? null, 'filter.dateFrom');
        $to = self::date($filter['dateTo'] ?? null, 'filter.dateTo');
        $clock = GroupCalendar::capture();
        try {
            $ranges = $clock->localDateRanges($from, $to);
        } catch (LogicException) {
            self::invalid('filter.dateTo');
        }

        $ids = [];
        foreach (['activityId', 'groupId', 'trainerId'] as $field) {
            $ids[$field] = array_key_exists($field, $filter) ? self::positiveToken($filter[$field], 'filter.'.$field) : null;
        }
        $status = match ($filter['status'] ?? null) {
            null => null,
            '0' => 0,
            '1' => 1,
            '2' => 2,
            default => self::invalid('filter.status'),
        };
        $materialized = match ($filter['isMaterialized'] ?? null) {
            null => null,
            '0' => false,
            '1' => true,
            default => self::invalid('filter.isMaterialized'),
        };

        if ($status === null && $materialized !== true) {
            try {
                GroupCalendar::originalWeekBounds($from, $to);
            } catch (LogicException) {
                self::invalid('filter.dateTo');
            }
        }

        return [
            'dateFrom' => $from,
            'dateTo' => $to,
            'utcRanges' => array_map(static fn (array $range): array => [
                'from' => $range['from']->format('Y-m-d H:i:s'),
                'until' => $range['until']->format('Y-m-d H:i:s'),
            ], $ranges),
            ...$ids,
            'status' => $status,
            'isMaterialized' => $materialized,
            'page' => self::page($data, 'page', 1),
            'perPage' => min(100, self::page($data, 'perPage', 15)),
        ];
    }

    public static function store(Request $request): array
    {
        self::method($request, 'POST');
        self::noQuery($request);
        $raw = $request->getContent();
        if (! $request->isJson() || $request->files->count() !== 0 || $raw === '' || strlen($raw) > 2048) {
            self::invalid('body');
        }

        try {
            $body = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            abort(400);
        }
        if (! $body instanceof stdClass) {
            self::invalid('body');
        }
        self::uniqueObjectKeys($raw);
        $data = get_object_vars($body);
        $allowed = ['groupId', 'slotKey', 'occurrenceWeek'];
        if (array_diff(array_keys($data), $allowed) !== []) {
            self::invalid('body');
        }
        $group = $data['groupId'] ?? null;
        if (! is_int($group) || $group < 1) {
            self::invalid('groupId');
        }
        $slot = $data['slotKey'] ?? null;
        if (! is_string($slot) || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $slot) !== 1) {
            self::invalid('slotKey');
        }
        $week = self::date($data['occurrenceWeek'] ?? null, 'occurrenceWeek');
        if (GroupCalendar::weekday($week) !== 0) {
            self::invalid('occurrenceWeek');
        }

        return ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $week];
    }

    public static function bodyless(Request $request, string $method): array
    {
        self::method($request, $method);
        self::noQuery($request);
        self::emptyBody($request);

        return [];
    }

    private static function method(Request $request, string $expected): void
    {
        if ($request->getRealMethod() !== $expected || $request->getMethod() !== $expected
            || $request->headers->has('X-HTTP-Method-Override')) {
            self::invalid('method');
        }
    }

    private static function rawQuery(Request $request): string
    {
        $raw = $request->server->get('QUERY_STRING', '');
        if (! is_string($raw)) {
            self::invalid('filter');
        }

        return $raw;
    }

    private static function noQuery(Request $request): void
    {
        if (self::rawQuery($request) !== '' || $request->query->count() !== 0) {
            self::invalid('filter');
        }
    }

    private static function emptyBody(Request $request): void
    {
        if ($request->getContent() !== '' || $request->files->count() !== 0 || $request->request->count() !== 0) {
            self::invalid('body');
        }
    }

    private static function orderedQuery(array $data): array
    {
        ksort($data, SORT_STRING);
        if (isset($data['filter']) && is_array($data['filter'])) {
            ksort($data['filter'], SORT_STRING);
        }

        return $data;
    }

    private static function positiveToken(mixed $token, string $field): int
    {
        $max = (string) PHP_INT_MAX;
        if (! is_string($token) || preg_match('/\A[1-9][0-9]*\z/', $token) !== 1
            || strlen($token) > strlen($max) || (strlen($token) === strlen($max) && strcmp($token, $max) > 0)) {
            self::invalid($field);
        }

        return (int) $token;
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

        // Preserve the existing pagination grammar; IDs remain canonical.
        return self::positiveToken(ltrim($value, '0'), $field);
    }

    private static function date(mixed $value, string $field): string
    {
        if (! is_string($value)) {
            self::invalid($field);
        }
        try {
            GroupCalendar::weekday($value);
        } catch (LogicException) {
            self::invalid($field);
        }

        return $value;
    }

    // Native json_decode establishes valid JSON first. This small lexical
    // scan only checks duplicate decoded top-level names (including escapes),
    // which json_decode otherwise silently overwrites. Nested values still
    // fail the strict field types; no alternate JSON parser or regex grammar.
    private static function uniqueObjectKeys(#[SensitiveParameter] string $raw): void
    {
        $depth = 0;
        $expectKey = false;
        $seen = [];
        $length = strlen($raw);
        for ($i = 0; $i < $length; $i++) {
            $char = $raw[$i];
            if ($char === '"') {
                $start = $i;
                do {
                    $i++;
                    if ($raw[$i] === '\\') {
                        $i++;

                        continue;
                    }
                    if ($raw[$i] === '"') {
                        break;
                    }
                } while ($i < $length - 1);
                if ($depth === 1 && $expectKey) {
                    $key = json_decode(substr($raw, $start, $i - $start + 1), false, 512, JSON_THROW_ON_ERROR);
                    if (isset($seen[$key])) {
                        self::invalid('body');
                    }
                    $seen[$key] = true;
                    $expectKey = false;
                }
            } elseif ($char === '{' || $char === '[') {
                $depth++;
                if ($depth === 1) {
                    $expectKey = true;
                }
            } elseif ($char === '}' || $char === ']') {
                $depth--;
            } elseif ($char === ',' && $depth === 1) {
                $expectKey = true;
            }
        }
    }

    private static function invalid(string $field): never
    {
        throw ValidationException::withMessages([$field => [ApiResponse::text('api.errors.validation')]]);
    }
}

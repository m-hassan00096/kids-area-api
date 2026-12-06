<?php

namespace Modules\Activities\Support;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;

final class GroupCalendar
{
    private const MIN_DATE = '1000-01-01';

    private const MAX_DATE = '9999-12-31';

    private readonly DateTimeImmutable $referenceUtc;

    private readonly DateTimeZone $zone;

    private readonly string $today;

    private function __construct(DateTimeImmutable $reference, string $timezone)
    {
        if (! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new LogicException('Invalid configured business timezone.');
        }
        $this->zone = new DateTimeZone($timezone);
        $this->referenceUtc = $reference->setTimezone(new DateTimeZone('UTC'));
        $this->today = $this->referenceUtc->setTimezone($this->zone)->format('Y-m-d');
        self::date($this->today);
    }

    // Call once after the required mutation locks; pass the same snapshot
    // to every generation, configuration and conflict calculation.
    public static function capture(): self
    {
        $timezone = config('app.business_timezone');
        if (! is_string($timezone)) {
            throw new LogicException('Invalid configured business timezone.');
        }

        return new self(CarbonImmutable::now('UTC'), $timezone);
    }

    public static function at(DateTimeImmutable $reference, string $timezone): self
    {
        return new self($reference, $timezone);
    }

    public function nowUtc(): DateTimeImmutable
    {
        return $this->referenceUtc;
    }

    public function today(): string
    {
        return $this->today;
    }

    public function planningLimit(): string
    {
        // Exactly twelve calendar months, with leap-day clamping.
        $day = self::date($this->today);
        $year = (int) $day->format('Y') + 1;
        if ($year > 9999) {
            return self::MAX_DATE;
        }
        $month = (int) $day->format('m');
        $number = (int) $day->format('d');
        if (! checkdate($month, $number, $year)) {
            $number--;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $number);
    }

    /** Inclusive local date bounds. An expired group has no generation window. */
    public function horizon(string $start, ?string $end): ?array
    {
        self::date($start);
        if ($end !== null) {
            self::date($end);
            if ($end < $start) {
                throw new LogicException('Invalid group operating dates.');
            }
        }
        $from = max($this->today, $start);
        $last = $end ?? self::MAX_DATE;
        if ($last < $from) {
            return null;
        }
        $days = self::date($from)->diff(self::date($last))->days;

        return ['from' => $from, 'to' => self::addDays($from, min(59, $days))];
    }

    public static function addDays(string $date, int $days): string
    {
        // Date-only arithmetic on UTC midnight avoids DST-dependent lengths.
        $value = self::date($date);
        if ($days < -4000000 || $days > 4000000) {
            throw new LogicException('Calendar day offset outside supported range.');
        }
        $result = $value->modify(sprintf('%+d days', $days))->format('Y-m-d');
        self::date($result);

        return $result;
    }

    public static function weekday(string $date): int
    {
        return (int) self::date($date)->format('w');
    }

    /** First matching weekday in an inclusive finite/open date intersection. */
    public static function firstWeekday(string $from, ?string $through, int $weekday): ?string
    {
        $start = self::date($from);
        $end = self::date($through ?? self::MAX_DATE);
        if ($weekday < 0 || $weekday > 6) {
            throw new LogicException('Invalid calendar weekday.');
        }
        if ($end < $start) {
            return null;
        }
        $offset = ($weekday - (int) $start->format('w') + 7) % 7;

        return $offset > $start->diff($end)->days ? null : self::addDays($from, $offset);
    }

    public static function occurrenceWeek(string $date): string
    {
        return self::addDays($date, -self::weekday($date));
    }

    public static function operatingOn(string $date, string $start, ?string $end): bool
    {
        self::date($date);
        self::date($start);
        if ($end !== null) {
            self::date($end);
            if ($end < $start) {
                throw new LogicException('Invalid group operating dates.');
            }
        }

        // Inclusive end: never calculate an unrepresentable end + 1 day.
        return $date >= $start && ($end === null || $date <= $end);
    }

    public static function effectiveOn(string $date, string $from, ?string $to): bool
    {
        self::date($date);
        self::date($from);
        if ($to !== null) {
            self::date($to);
            if ($to <= $from) {
                throw new LogicException('Invalid effective date interval.');
            }
        }

        return $date >= $from && ($to === null || $date < $to);
    }

    /**
     * Inclusive local date labels mapped to disjoint UTC half-open intervals.
     * A local midnight can be missing or ambiguous; slot resolution is not
     * appropriate for a display range. Bounds are safe DATETIME parameters.
     *
     * @return list<array{from: DateTimeImmutable, until: DateTimeImmutable}>
     */
    public function localDateRanges(string $from, string $through): array
    {
        $wallStart = self::date($from);
        $wallLast = self::date($through);
        if ($wallLast < $wallStart || $wallStart->diff($wallLast)->days > 30) {
            throw new LogicException('Calendar range must contain one to 31 local dates.');
        }
        $wallEnd = self::date(self::addDays($through, 1));
        $start = $wallStart->getTimestamp();
        $end = $wallEnd->getTimestamp();

        // Intersect each constant-offset UTC segment with the inverse image
        // of the local date labels in that segment's offset.
        $envelopeStart = $start - 172800;
        $envelopeEnd = $end + 172800;
        $transitions = $this->zone->getTransitions($envelopeStart, $envelopeEnd);
        if ($transitions === false || $transitions === []) {
            throw new LogicException('Unable to determine business timezone transitions.');
        }

        $ranges = [];
        foreach ($transitions as $index => $transition) {
            $offset = $transition['offset'];
            if (abs($offset) >= 172800) {
                throw new LogicException('Timezone offset outside calendar envelope.');
            }
            $segmentEnd = $transitions[$index + 1]['ts'] ?? $envelopeEnd;
            $lower = max($transition['ts'], $start - $offset);
            $upper = min($segmentEnd, $end - $offset);
            if ($upper <= $lower) {
                continue;
            }
            $last = count($ranges) - 1;
            if ($last >= 0 && $lower <= $ranges[$last]['until']) {
                $ranges[$last]['until'] = max($ranges[$last]['until'], $upper);
            } else {
                $ranges[] = ['from' => $lower, 'until' => $upper];
            }
        }

        // A skipped local date may contribute no interval. Do not clip an
        // unrepresentable bound or normalize the local date silently.
        $result = [];
        foreach ($ranges as $range) {
            $lower = $wallStart->setTimestamp($range['from']);
            $upper = $wallStart->setTimestamp($range['until']);
            self::date($lower->format('Y-m-d'));
            self::date($upper->format('Y-m-d'));
            $firstDate = $lower->setTimezone($this->zone)->format('Y-m-d');
            $lastDate = $upper->modify('-1 second')->setTimezone($this->zone)->format('Y-m-d');
            if ($firstDate < $from || $firstDate > $through || $lastDate < $from || $lastDate > $through) {
                throw new LogicException('Calendar range failed local date round-trip.');
            }
            $result[] = ['from' => $lower, 'until' => $upper];
        }

        return $result;
    }

    /** Full original Sunday-through-Saturday context for a bounded F03 window. */
    public static function originalWeekBounds(string $from, string $through): array
    {
        $start = self::date($from);
        $end = self::date($through);
        if ($end < $start || $start->diff($end)->days > 59) {
            throw new LogicException('Original week context requires one to 60 local dates.');
        }

        return [
            'from' => self::occurrenceWeek($from),
            'to' => self::addDays(self::occurrenceWeek($through), 6),
        ];
    }

    public function resolve(string $date, string $time): DateTimeImmutable
    {
        self::date($date);
        self::requireTime($time);
        $local = $date.' '.$time.':00';
        // First parse the wall-clock label as a nominal UTC value, not in
        // the business zone where PHP may silently normalize gaps/folds.
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $local, new DateTimeZone('UTC'));
        $timestamp = $wall->getTimestamp();

        // All actual IANA UTC offsets lie inside this +/- two-day window.
        // Include the offset active at the start and every transition inside.
        $offsets = [];
        foreach ($this->zone->getTransitions($timestamp - 172800, $timestamp + 172800) as $transition) {
            $offsets[$transition['offset']] = true;
        }
        $matches = [];
        foreach (array_keys($offsets) as $offset) {
            $candidate = $wall->setTimestamp($timestamp - $offset);
            if ($candidate->setTimezone($this->zone)->format('Y-m-d H:i:s') === $local) {
                $matches[] = $candidate;
            }
        }
        if (count($matches) !== 1) {
            self::localConflict();
        }
        $utc = $matches[0];
        $utcDate = $utc->format('Y-m-d');
        if (preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $utcDate) !== 1) {
            self::localConflict();
        }

        return $utc;
    }

    /** Resolve each endpoint independently. Local schedules cannot cross midnight. */
    public function interval(string $date, string $start, string $end): array
    {
        self::requireTime($start);
        self::requireTime($end);
        if ($end <= $start) {
            throw new LogicException('Invalid same-day schedule interval.');
        }
        $startsAt = $this->resolve($date, $start);
        $endsAt = $this->resolve($date, $end);
        if ($endsAt <= $startsAt) {
            self::localConflict();
        }

        return ['startsAt' => $startsAt, 'endsAt' => $endsAt];
    }

    public function isFuture(DateTimeImmutable $instant): bool
    {
        return $instant > $this->referenceUtc;
    }

    public function requireFutureMove(DateTimeImmutable $instant): void
    {
        if (! $this->isFuture($instant)) {
            throw new BusinessException(ApiResponse::text('activities.group_effective_date_conflict'), 409, 'GROUP_EFFECTIVE_DATE_CONFLICT');
        }
    }

    private static function date(string $value): DateTimeImmutable
    {
        if (preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1 || $value < self::MIN_DATE || $value > self::MAX_DATE) {
            throw new LogicException('Invalid canonical calendar date.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new LogicException('Invalid canonical calendar date.');
        }

        return $date;
    }

    private static function requireTime(string $time): void
    {
        if (preg_match('/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $time) !== 1) {
            throw new LogicException('Invalid canonical schedule time.');
        }
    }

    private static function localConflict(): never
    {
        throw new BusinessException(ApiResponse::text('activities.group_local_time_conflict'), 409, 'GROUP_LOCAL_TIME_CONFLICT');
    }
}

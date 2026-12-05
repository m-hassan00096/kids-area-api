<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use LogicException;
use Modules\Activities\Support\GroupCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GroupsCalendarTest extends TestCase
{
    public function test_captured_business_clock_uses_configured_zone_and_one_reference(): void
    {
        config(['app.business_timezone' => 'Africa/Cairo']);
        CarbonImmutable::setTestNow(new DateTimeImmutable('2026-07-01T21:30:00Z'));
        try {
            $clock = GroupCalendar::capture();
            CarbonImmutable::setTestNow(new DateTimeImmutable('2026-07-03T12:00:00Z'));
            $this->assertSame('2026-07-02', $clock->today());
            $this->assertSame('2026-07-01 21:30:00', $clock->nowUtc()->format('Y-m-d H:i:s'));
            $this->assertSame('UTC', $clock->nowUtc()->getTimezone()->getName());
            $this->assertFalse($clock->isFuture(new DateTimeImmutable('2026-07-02T00:30:00+03:00')));
            $this->assertFalse($clock->isFuture(new DateTimeImmutable('2026-07-01T21:29:59Z')));
            $this->assertTrue($clock->isFuture(new DateTimeImmutable('2026-07-01T21:30:00.000001Z')));
            $this->assertSame('2026-07-03', GroupCalendar::capture()->today());
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_inclusive_horizon_leap_clamping_and_half_open_dates(): void
    {
        $clock = GroupCalendar::at(new DateTimeImmutable('2028-02-28T22:30:00Z'), 'Africa/Cairo');
        $this->assertSame('2028-02-29', $clock->today());
        $this->assertSame('2029-02-28', $clock->planningLimit());
        $this->assertSame(['from' => '2028-02-29', 'to' => '2028-04-28'], $clock->horizon('2028-02-01', null));
        $this->assertSame(['from' => '2028-03-01', 'to' => '2028-04-29'], $clock->horizon('2028-03-01', null));
        $this->assertSame(['from' => '2028-02-29', 'to' => '2028-02-29'], $clock->horizon('2028-02-01', '2028-02-29'));
        $this->assertNull($clock->horizon('2028-01-01', '2028-02-28'));
        $this->assertSame(['from' => '9999-12-30', 'to' => '9999-12-31'], $clock->horizon('9999-12-30', null));
        $this->assertSame('2028-03-01', GroupCalendar::addDays('2028-02-29', 1));
        $this->assertSame('2026-04-24', GroupCalendar::addDays('2026-04-23', 1));
        $this->assertSame('2026-10-30', GroupCalendar::addDays('2026-10-29', 1));
        $this->assertTrue(GroupCalendar::operatingOn('2028-02-29', '2028-02-01', '2028-02-29'));
        $this->assertFalse(GroupCalendar::operatingOn('2028-03-01', '2028-02-01', '2028-02-29'));
        $this->assertTrue(GroupCalendar::operatingOn('9999-12-31', '2028-02-01', null));
        $this->assertTrue(GroupCalendar::effectiveOn('2028-02-29', '2028-02-29', '2028-03-01'));
        $this->assertFalse(GroupCalendar::effectiveOn('2028-03-01', '2028-02-29', '2028-03-01'));
        $this->assertFalse(GroupCalendar::effectiveOn('2028-02-28', '2028-02-29', null));
        $this->assertTrue(GroupCalendar::effectiveOn('9999-12-31', '2028-02-29', null));
        $this->assertSame(0, GroupCalendar::weekday('2026-11-01'));
        $this->assertSame(6, GroupCalendar::weekday('2026-10-31'));
        $this->assertSame('2026-10-25', GroupCalendar::occurrenceWeek('2026-10-31'));
        $this->assertSame('2026-11-01', GroupCalendar::occurrenceWeek('2026-11-01'));
        $this->assertSame('9999-12-31', GroupCalendar::at(new DateTimeImmutable('9999-06-30T00:00:00Z'), 'UTC')->planningLimit());
    }

    public function test_resolves_actual_offsets_and_both_endpoints_independently(): void
    {
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-01-01T00:00:00Z'), 'Africa/Cairo');
        $this->assertSame('2026-01-10 14:00:00', $clock->resolve('2026-01-10', '16:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-07-10 13:00:00', $clock->resolve('2026-07-10', '16:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-04-23 22:00:00', $clock->resolve('2026-04-24', '01:00')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-10-29 22:00:00', $clock->resolve('2026-10-30', '00:00')->format('Y-m-d H:i:s'));

        // An actual IANA transition within the local operating day: two
        // valid wall times need independent conversion, not fixed duration.
        $newYork = GroupCalendar::at(new DateTimeImmutable('2026-01-01T00:00:00Z'), 'America/New_York');
        $interval = $newYork->interval('2026-03-08', '01:30', '03:30');
        $this->assertSame('2026-03-08 06:30:00', $interval['startsAt']->format('Y-m-d H:i:s'));
        $this->assertSame('2026-03-08 07:30:00', $interval['endsAt']->format('Y-m-d H:i:s'));
        $this->assertSame(3600, $interval['endsAt']->getTimestamp() - $interval['startsAt']->getTimestamp());
        $this->assertSame('UTC', $interval['startsAt']->getTimezone()->getName());
    }

    #[DataProvider('invalidLocalTimes')]
    public function test_actual_dst_gap_fold_and_out_of_range_utc_are_conflicts(string $zone, string $date, string $time): void
    {
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-01-01T00:00:00Z'), $zone);
        try {
            $clock->resolve($date, $time);
            $this->fail('Invalid or ambiguous local time was accepted.');
        } catch (BusinessException $exception) {
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame('GROUP_LOCAL_TIME_CONFLICT', $exception->errorCode);
            $this->assertSame(ApiResponse::text('activities.group_local_time_conflict'), $exception->getMessage());
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $exception->getMessage());
        }
    }

    public static function invalidLocalTimes(): array
    {
        return [
            ['Africa/Cairo', '2026-04-24', '00:00'],
            ['Africa/Cairo', '2026-04-24', '00:30'],
            ['Africa/Cairo', '2026-10-29', '23:00'],
            ['Africa/Cairo', '2026-10-29', '23:30'],
            ['America/New_York', '2026-03-08', '02:30'],
            ['America/New_York', '2026-11-01', '01:30'],
            ['Africa/Cairo', '1000-01-01', '00:00'],
            ['America/New_York', '9999-12-31', '23:59'],
        ];
    }

    public function test_rejects_elapsed_moves_and_invalid_intervals(): void
    {
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-07-01T06:00:00Z'), 'Africa/Cairo');
        $clock->requireFutureMove($clock->resolve('2026-07-01', '09:01'));
        foreach (['08:59', '09:00'] as $time) {
            try {
                $clock->requireFutureMove($clock->resolve('2026-07-01', $time));
                $this->fail('Started move accepted.');
            } catch (BusinessException $exception) {
                $this->assertSame(409, $exception->httpStatus);
                $this->assertSame('GROUP_EFFECTIVE_DATE_CONFLICT', $exception->errorCode);
                $this->assertSame(ApiResponse::text('activities.group_effective_date_conflict'), $exception->getMessage());
            }
        }
        foreach ([
            static fn () => $clock->interval('2026-07-01', '23:00', '01:00'),
            static fn () => $clock->interval('2026-07-01', '09:00', '09:00'),
            static fn () => $clock->interval('2026-07-01', '23:00', '24:00'),
            static fn () => $clock->resolve('2026-02-29', '09:00'),
            static fn () => GroupCalendar::addDays('9999-12-31', 1),
            static fn () => GroupCalendar::addDays('1000-01-01', -1),
            static fn () => GroupCalendar::effectiveOn('2026-07-01', '2026-07-01', '2026-07-01'),
            static fn () => GroupCalendar::at(new DateTimeImmutable('2026-07-01T00:00:00Z'), '+02:00'),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('Invalid canonical date, interval or timezone accepted.');
            } catch (LogicException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }
}

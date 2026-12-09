<?php

namespace Tests\Feature;

use DateTimeImmutable;
use LogicException;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Support\GroupCalendar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClassesCalendarTest extends TestCase
{
    #[DataProvider('localDateCases')]
    public function test_inclusive_local_dates_map_to_exact_utc_segments(string $zone, string $from, string $through, array $expected): void
    {
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-01-01T00:00:00Z'), $zone);
        $ranges = $clock->localDateRanges($from, $through);
        $actual = [];
        foreach ($ranges as $range) {
            $this->assertSame('UTC', $range['from']->getTimezone()->getName());
            $this->assertSame('UTC', $range['until']->getTimezone()->getName());
            $this->assertLessThan($range['until'], $range['from']);
            $actual[] = [$range['from']->format('Y-m-d H:i:s'), $range['until']->format('Y-m-d H:i:s')];
        }
        $this->assertSame($expected, $actual);
    }

    public static function localDateCases(): array
    {
        return [
            'ordinary Cairo day' => ['Africa/Cairo', '2026-01-10', '2026-01-10', [['2026-01-09 22:00:00', '2026-01-10 22:00:00']]],
            'Cairo midnight gap' => ['Africa/Cairo', '2026-04-24', '2026-04-24', [['2026-04-23 22:00:00', '2026-04-24 21:00:00']]],
            'Cairo late fold' => ['Africa/Cairo', '2026-10-29', '2026-10-29', [['2026-10-28 21:00:00', '2026-10-29 22:00:00']]],
            'Cairo range across gap' => ['Africa/Cairo', '2026-04-23', '2026-04-25', [['2026-04-22 22:00:00', '2026-04-25 21:00:00']]],
            'New York spring transition' => ['America/New_York', '2026-03-08', '2026-03-08', [['2026-03-08 05:00:00', '2026-03-09 04:00:00']]],
            'New York autumn transition' => ['America/New_York', '2026-11-01', '2026-11-01', [['2026-11-01 04:00:00', '2026-11-02 05:00:00']]],
            'Apia entirely skipped date' => ['Pacific/Apia', '2011-12-30', '2011-12-30', []],
            'Apia range containing skipped date' => ['Pacific/Apia', '2011-12-29', '2011-12-31', [['2011-12-29 10:00:00', '2011-12-31 10:00:00']]],
            'St Johns rollback across midnight' => ['America/St_Johns', '2006-10-29', '2006-10-29', [['2006-10-29 02:30:00', '2006-10-29 02:31:00'], ['2006-10-29 03:30:00', '2006-10-30 03:30:00']]],
            '31 inclusive dates' => ['Africa/Cairo', '2026-12-01', '2026-12-31', [['2026-11-30 22:00:00', '2026-12-31 22:00:00']]],
            'representable UTC minimum date' => ['UTC', '1000-01-01', '1000-01-01', [['1000-01-01 00:00:00', '1000-01-02 00:00:00']]],
            'representable UTC upper bound' => ['UTC', '9999-12-30', '9999-12-30', [['9999-12-30 00:00:00', '9999-12-31 00:00:00']]],
        ];
    }

    #[DataProvider('invalidRanges')]
    public function test_invalid_or_unrepresentable_local_range_is_rejected(string $zone, string $from, string $through): void
    {
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-01-01T00:00:00Z'), $zone);
        $this->expectException(LogicException::class);
        $clock->localDateRanges($from, $through);
    }

    public static function invalidRanges(): array
    {
        return [
            ['UTC', '2026-12-02', '2026-12-01'],
            ['UTC', '2026-12-01', '2027-01-01'],
            ['UTC', '2026-02-29', '2026-03-01'],
            ['UTC', '2026-1-01', '2026-01-02'],
            ['Africa/Cairo', '1000-01-01', '1000-01-01'],
            ['UTC', '9999-12-31', '9999-12-31'],
            ['America/New_York', '9999-12-31', '9999-12-31'],
        ];
    }

    public function test_full_week_context_preserves_partial_weeks_and_bounded_windows(): void
    {
        $this->assertSame(['from' => '2026-11-29', 'to' => '2026-12-05'], GroupCalendar::originalWeekBounds('2026-12-05', '2026-12-05'));
        $this->assertSame(['from' => '2026-11-29', 'to' => '2027-01-09'], GroupCalendar::originalWeekBounds('2026-12-05', '2027-01-04'));
        $this->assertSame(['from' => '2026-11-29', 'to' => '2027-02-06'], GroupCalendar::originalWeekBounds('2026-12-05', '2027-02-02'));
        $this->assertSame(['from' => '2026-12-06', 'to' => '2026-12-12'], GroupCalendar::originalWeekBounds('2026-12-06', '2026-12-12'));
    }

    #[DataProvider('invalidWeekScopes')]
    public function test_invalid_or_unrepresentable_original_week_scope_is_rejected(string $from, string $through): void
    {
        $this->expectException(LogicException::class);
        GroupCalendar::originalWeekBounds($from, $through);
    }

    public static function invalidWeekScopes(): array
    {
        return [
            ['2026-12-06', '2026-12-05'],
            ['2026-12-05', '2027-02-03'],
            ['1000-01-01', '1000-01-01'],
            ['9999-12-31', '9999-12-31'],
        ];
    }

    public function test_shared_nominal_selection_preserves_earliest_original_week_before_display_filter(): void
    {
        $generator = new ClassGenerationService;
        $slotKey = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';
        $old = ['id' => 11, 'slotKey' => $slotKey, 'dayOfWeek' => 1, 'startTime' => '10:00', 'endTime' => '11:00', 'effectiveFrom' => '2026-12-01', 'effectiveTo' => '2026-12-09'];
        $new = ['id' => 12, 'slotKey' => $slotKey, 'dayOfWeek' => 5, 'startTime' => '12:00', 'endTime' => '13:00', 'effectiveFrom' => '2026-12-09', 'effectiveTo' => null];

        foreach ([[$old, $new], [$new, $old]] as $versions) {
            $selected = $generator->nominalSlot('2026-12-01', null, '2026-12-06', $versions);
            $this->assertSame($old + ['date' => '2026-12-07'], $selected);
            $this->assertLessThan('2026-12-11', $selected['date']);
            $this->assertSame($new + ['date' => '2026-12-11'], $generator->nominalSlot('2026-12-09', null, '2026-12-06', $versions));
            $this->assertNull($generator->nominalSlot('2026-12-01', '2026-12-06', '2026-12-06', $versions));

            $clock = GroupCalendar::at(new DateTimeImmutable('2026-12-06T00:00:00Z'), 'Africa/Cairo');
            $trainers = [
                ['employeeId' => 9, 'effectiveFrom' => '2026-12-01', 'effectiveTo' => '2026-12-09'],
                ['employeeId' => 8, 'effectiveFrom' => '2026-12-09', 'effectiveTo' => null],
            ];
            $nominal = $generator->nominal($clock, '2026-12-01', null, '2026-12-06', $versions, $trainers);
            $this->assertSame($selected['id'], $nominal['scheduleId']);
            $this->assertSame($selected['date'], $nominal['date']);
            $this->assertSame([9], $nominal['trainerIds']);
            $this->assertSame('2026-12-07 08:00:00', $nominal['startsAt']->format('Y-m-d H:i:s'));
        }
    }
}

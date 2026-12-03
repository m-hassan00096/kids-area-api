<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Activities\Services\ScheduleConflictService;
use Modules\Activities\Support\GroupCalendar;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\IdentityMutex;

class GroupsScheduleConflictTest extends IdentityDatabaseTestCase
{
    public function test_weekday_intersection_and_half_open_time_boundaries(): void
    {
        $a = ['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00', 'from' => '2026-12-07', 'through' => '2026-12-12'];
        $b = array_replace($a, ['from' => '2026-12-06', 'through' => null]);
        $this->assertFalse(ScheduleConflictService::recurringOverlap($a, $b));
        $a['through'] = '2026-12-13';
        $this->assertTrue(ScheduleConflictService::recurringOverlap($a, $b));
        $this->assertFalse(ScheduleConflictService::recurringOverlap($a, array_replace($b, ['startTime' => '10:00', 'endTime' => '11:00'])));
        $this->assertFalse(ScheduleConflictService::recurringOverlap($a, array_replace($b, ['dayOfWeek' => 1])));
        $this->assertTrue(ScheduleConflictService::recurringOverlap(array_replace($a, ['from' => '2099-01-01', 'through' => null]), $b));
        $this->assertNull(GroupCalendar::firstWeekday('9999-12-31', null, (GroupCalendar::weekday('9999-12-31') + 1) % 7));
        $today = array_replace($b, ['through' => '2026-12-06']);
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-12-06T08:00:00Z'), 'Africa/Cairo');
        $this->assertFalse(ScheduleConflictService::recurringOverlap($today, $today, $clock));
        $this->assertTrue(ScheduleConflictService::recurringOverlap($b, $b, $clock));
        $earlier = GroupCalendar::at(new DateTimeImmutable('2026-12-06T07:30:00Z'), 'Africa/Cairo');
        $this->assertTrue(ScheduleConflictService::recurringOverlap($today, $today, $earlier));
    }

    public function test_locked_native_recurring_conflicts_include_disabled_and_beyond_horizon(): void
    {
        [$employee, $other, $group] = $this->fixture();
        $slot = ['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00', 'effectiveFrom' => '2027-06-01', 'effectiveTo' => null];
        $members = [['employeeId' => $employee, 'effectiveFrom' => '2027-06-01', 'effectiveTo' => null], ['employeeId' => $other, 'effectiveFrom' => '2027-06-01', 'effectiveTo' => null]];
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-12-03T10:00:00Z'), 'Africa/Cairo');
        $service = app(ScheduleConflictService::class);
        DB::transaction(function () use ($employee, $other, $group, $slot, $members, $clock, $service): void {
            app(IdentityMutex::class)->lock();
            DB::table('employees')->whereIn('id', [$employee, $other])->orderBy('id')->lockForUpdate()->get(['id']);
            $this->conflict(fn () => $service->assertRecurringLocked(null, '2027-06-01', null, [$slot], $members, $clock), 'TRAINER_SCHEDULE_CONFLICT');
            $service->assertRecurringLocked(null, '2027-06-01', '2027-06-05', [$slot], $members, $clock);
            $service->assertRecurringLocked(null, '2027-06-01', null, [array_replace($slot, ['startTime' => '10:00', 'endTime' => '11:00'])], $members, $clock);
            $service->assertRecurringLocked(null, '2027-06-01', null, [$slot], [$members[1]], $clock);
            $service->assertRecurringLocked(null, '2027-06-01', null, [$slot], [array_replace($members[0], ['effectiveTo' => '2027-06-06']), $members[1]], $clock);
            $service->assertRecurringLocked($group, '2027-06-01', null, [$slot], $members, $clock);
            $this->conflict(fn () => $service->assertRecurringLocked($group, '2027-06-01', null, [$slot, array_replace($slot, ['startTime' => '09:30', 'endTime' => '10:30'])], $members, $clock), 'GROUP_SCHEDULE_CONFLICT');
            $this->assertSame(1, DB::table('activity_group_schedules')->count());
        });
    }

    public function test_locked_actual_utc_conflicts_keep_unreplaced_and_exceptional_facts(): void
    {
        [$employee, $other, $group] = $this->fixture();
        $schedule = DB::table('activity_group_schedules')->where('group_id', $group)->first();
        $ordinary = DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $schedule->id, 'slot_key' => $schedule->slot_key,
            'occurrence_week' => '2027-06-06', 'starts_at' => '2027-06-06 06:00:00', 'ends_at' => '2027-06-06 07:00:00',
        ]);
        $exception = DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'is_exceptional' => true,
            'starts_at' => '2027-06-07 06:00:00', 'ends_at' => '2027-06-07 07:00:00',
        ]);
        foreach ([$ordinary, $exception] as $class) {
            DB::table('activity_class_trainers')->insert(['class_id' => $class, 'employee_id' => $employee]);
        }
        $service = app(ScheduleConflictService::class);
        $candidate = ['startsAt' => new DateTimeImmutable('2027-06-06T09:30:00+03:00'), 'endsAt' => new DateTimeImmutable('2027-06-06T10:30:00+03:00'), 'trainerIds' => [$employee]];
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-12-03T10:00:00Z'), 'Africa/Cairo');
        DB::transaction(function () use ($employee, $other, $group, $ordinary, $exception, $service, $candidate, $clock): void {
            app(IdentityMutex::class)->lock();
            DB::table('employees')->whereIn('id', [$employee, $other])->orderBy('id')->lockForUpdate()->get(['id']);
            $this->conflict(fn () => $service->assertActualLocked(null, [$candidate], [], $clock), 'TRAINER_SCHEDULE_CONFLICT');
            $this->conflict(fn () => $service->assertActualLocked($group, [array_replace($candidate, ['trainerIds' => [$other]])], [], $clock), 'GROUP_SCHEDULE_CONFLICT');
            $service->assertActualLocked($group, [$candidate], [$ordinary], $clock);
            $service->assertActualLocked(null, [array_replace($candidate, ['trainerIds' => [$other]])], [], $clock);
            $service->assertActualLocked(null, [array_replace($candidate, ['startsAt' => new DateTimeImmutable('2027-06-06T07:00:00Z')])], [], $clock);
            $nextDay = array_replace($candidate, ['startsAt' => new DateTimeImmutable('2027-06-07T06:30:00Z'), 'endsAt' => new DateTimeImmutable('2027-06-07T07:30:00Z')]);
            $this->conflict(fn () => $service->assertActualLocked($group, [$nextDay], [$ordinary], $clock), 'GROUP_SCHEDULE_CONFLICT');
            $this->conflict(fn () => $service->assertActualLocked(null, [$nextDay], [], $clock), 'TRAINER_SCHEDULE_CONFLICT');
            $this->conflict(fn () => $service->assertActualLocked(null, [$candidate, $candidate], [], $clock), 'GROUP_SCHEDULE_CONFLICT');
            foreach ([
                fn () => $service->assertActualLocked($group, [$candidate], [$exception], $clock),
                fn () => $service->assertActualLocked(null, [$candidate], [$ordinary], $clock),
                fn () => $service->assertActualLocked($group, [$nextDay], [$ordinary], GroupCalendar::at(new DateTimeImmutable('2027-06-06T06:00:00Z'), 'Africa/Cairo')),
            ] as $invalid) {
                try {
                    $invalid();
                    $this->fail('Protected or out-of-scope class exclusion accepted.');
                } catch (LogicException $exception) {
                    $this->assertSame('Invalid class replacement exclusion scope.', $exception->getMessage());
                }
            }
            $this->assertSame(2, DB::table('activity_classes')->count());
        });
    }

    private function fixture(): array
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic ordinary job']);
        $employee = DB::table('employees')->insertGetId(['name' => 'Synthetic trainer', 'job_id' => $job, 'attendance_type' => 2]);
        $other = DB::table('employees')->insertGetId(['name' => 'Synthetic other trainer', 'job_id' => $job, 'attendance_type' => 2]);
        $activity = DB::table('activities')->insertGetId(['name' => 'Synthetic disabled activity', 'supports_hourly' => false, 'supports_subscription' => true, 'monthly_price' => '100.00', 'is_active' => false]);
        $group = DB::table('activity_groups')->insertGetId(['activity_id' => $activity, 'name' => 'Synthetic disabled group', 'start_date' => '2027-06-01', 'is_active' => false]);
        DB::table('activity_group_trainers')->insert(['group_id' => $group, 'employee_id' => $employee, 'effective_from' => '2027-06-01']);
        DB::table('activity_group_schedules')->insert([
            'group_id' => $group, 'slot_key' => (string) Str::uuid(), 'day_of_week' => 0,
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'effective_from' => '2027-06-01',
        ]);

        return [$employee, $other, $group];
    }

    private function conflict(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail('Conflicting schedule was accepted.');
        } catch (BusinessException $exception) {
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame($code, $exception->errorCode);
            $this->assertMatchesRegularExpression('/\p{Arabic}/u', $exception->getMessage());
        }
    }
}

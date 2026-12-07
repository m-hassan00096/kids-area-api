<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Activities\Services\ClassMutationContext;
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

    public function test_classes_missing_recurring_uses_only_candidate_dates_and_stable_slot_identity(): void
    {
        [$employee, $other, $crossGroup] = $this->fixture();
        $group = $this->missingGroup($crossGroup);
        $sunday = $this->missingSlot($group, 0, '09:00', '10:00');
        $monday = $this->missingSlot($group, 1, '09:00', '10:00');
        $this->missingSlot($group, 0, '10:00', '11:00');
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-06-01T05:00:00Z'), 'Africa/Cairo');
        $service = app(ScheduleConflictService::class);
        $this->withMissingOwner($group, [$employee, $other], function (object $owner) use ($employee, $other, $crossGroup, $group, $sunday, $monday, $clock, $service): void {
            $first = $this->missingCandidate($sunday, '2027-06-06', [$employee], $clock);
            $later = $this->missingCandidate($sunday, '2027-06-20', [$employee], $clock);
            $middle = $this->missingCandidate($sunday, '2027-06-13', [$employee], $clock);
            $service->assertMissingLocked($owner, [array_replace($first, ['trainerIds' => [$other]])], $clock);
            $service->assertMissingLocked($owner, [$this->missingCandidate($monday, '2027-06-07', [$employee], $clock)], $clock);
            $this->conflict(fn () => $service->assertMissingLocked($owner, [$first], $clock), 'TRAINER_SCHEDULE_CONFLICT');

            // A cancelled fact does not waive the still-applicable template.
            $crossSlot = DB::table('activity_group_schedules')->where('group_id', $crossGroup)->first();
            DB::table('activity_classes')->insert([
                'group_id' => $crossGroup, 'schedule_id' => $crossSlot->id, 'slot_key' => $crossSlot->slot_key,
                'occurrence_week' => '2027-06-13', 'starts_at' => '2027-06-13 06:00:00', 'ends_at' => '2027-06-13 07:00:00', 'status' => 2,
            ]);
            DB::table('activity_group_trainers')->where('group_id', $crossGroup)->where('employee_id', $employee)
                ->update(['effective_from' => '2027-06-07', 'effective_to' => '2027-06-14']);
            $service->assertMissingLocked($owner, [$first, $later], $clock);
            $this->conflict(fn () => $service->assertMissingLocked($owner, [$middle], $clock), 'TRAINER_SCHEDULE_CONFLICT');

            // Same-group noncandidate templates are checked too; only the
            // candidate's own stable slot identity is ignored.
            $overlap = $this->missingSlot($group, 0, '09:30', '10:30', '2027-06-13', '2027-06-14');
            $service->assertMissingLocked($owner, [$first, $later], $clock);
            $this->conflict(fn () => $service->assertMissingLocked($owner, [array_replace($middle, ['trainerIds' => [$other]])], $clock), 'GROUP_SCHEDULE_CONFLICT');
            $both = $this->missingCandidate($overlap, '2027-06-13', [$other], $clock);
            $this->conflict(fn () => $service->assertMissingLocked($owner, [$middle, $both], $clock), 'GROUP_SCHEDULE_CONFLICT');
            $this->assertSame(1, DB::table('activity_classes')->count());
        });
    }

    public function test_classes_missing_actual_keeps_long_completed_moved_and_exceptional_overlaps(): void
    {
        [$employee, $other, $crossGroup] = $this->fixture();
        $group = $this->missingGroup($crossGroup);
        $slot = $this->missingSlot($group, 0, '09:00', '10:00');
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-06-01T05:00:00Z'), 'Africa/Cairo');
        $candidate = $this->missingCandidate($slot, '2027-06-06', [$other], $clock);
        $service = app(ScheduleConflictService::class);
        $this->withMissingOwner($group, [$employee, $other], function (object $owner) use ($other, $crossGroup, $group, $candidate, $clock, $service): void {
            $long = DB::table('activity_classes')->insertGetId([
                'group_id' => $crossGroup, 'is_exceptional' => true, 'status' => 1,
                'starts_at' => '2027-01-01 00:00:00', 'ends_at' => '2027-06-06 06:30:00',
            ]);
            DB::table('activity_class_trainers')->insert(['class_id' => $long, 'employee_id' => $other]);
            $this->conflict(fn () => $service->assertMissingLocked($owner, [$candidate], $clock), 'TRAINER_SCHEDULE_CONFLICT');
            DB::table('activity_classes')->where('id', $long)->update(['status' => 2]);

            $crossSlot = DB::table('activity_group_schedules')->where('group_id', $crossGroup)->first();
            $moved = DB::table('activity_classes')->insertGetId([
                'group_id' => $crossGroup, 'schedule_id' => $crossSlot->id, 'slot_key' => $crossSlot->slot_key,
                'occurrence_week' => '2027-06-13', 'starts_at' => '2027-06-06 06:30:00', 'ends_at' => '2027-06-06 07:30:00',
            ]);
            DB::table('activity_class_trainers')->insert(['class_id' => $moved, 'employee_id' => $other]);
            $this->conflict(fn () => $service->assertMissingLocked($owner, [$candidate], $clock), 'TRAINER_SCHEDULE_CONFLICT');
            DB::table('activity_classes')->where('id', $moved)->update(['starts_at' => '2027-06-06 07:00:00']);

            $exception = DB::table('activity_classes')->insertGetId([
                'group_id' => $group, 'is_exceptional' => true,
                'starts_at' => '2027-06-06 05:00:00', 'ends_at' => '2027-06-06 06:30:00',
            ]);
            $this->conflict(fn () => $service->assertMissingLocked($owner, [$candidate], $clock), 'GROUP_SCHEDULE_CONFLICT');
            DB::table('activity_classes')->where('id', $exception)->update(['ends_at' => '2027-06-06 06:00:00']);

            // Check the successful, read-only four-query path and empty no-op.
            $before = DB::table('activity_classes')->orderBy('id')->get()->all();
            $db = DB::connection();
            $db->enableQueryLog();
            $db->flushQueryLog();
            try {
                $service->assertMissingLocked($owner, [], $clock);
                $this->assertSame([], $db->getQueryLog());
                $service->assertMissingLocked($owner, [$candidate], $clock);
                $queries = $db->getQueryLog();
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $this->assertCount(4, $queries);
            foreach ($queries as $query) {
                $sql = strtolower(str_replace(chr(96), '', $query['query']));
                $this->assertStringStartsWith('select ', $sql);
                $this->assertStringContainsString('limit ', $sql);
                $this->assertStringContainsString('lock in share mode', $sql);
                $this->assertStringNotContainsString('is_active', $sql);
                if (str_contains($sql, 'activity_classes')) {
                    $this->assertStringContainsString('c.starts_at < ?', $sql);
                    $this->assertStringContainsString('c.ends_at > ?', $sql);
                    $this->assertStringNotContainsString('c.starts_at >=', $sql);
                    $this->assertStringNotContainsString('c.starts_at > ', $sql);
                    $this->assertStringNotContainsString('occurrence_week', $sql);
                }
            }
            $this->assertEquals($before, DB::table('activity_classes')->orderBy('id')->get()->all());
            $this->assertSame(2, DB::table('activity_class_trainers')->count());
        });
    }

    public function test_classes_missing_recurring_aggregate_row_cap_and_sentinel(): void
    {
        [$employee, $other, $crossGroup] = $this->fixture();
        $group = $this->missingGroup($crossGroup);
        $slot = $this->missingSlot($group, 0, '09:00', '10:00');
        DB::table('activity_group_trainers')->insert(['group_id' => $crossGroup, 'employee_id' => $other, 'effective_from' => '2027-06-01']);
        DB::table('activity_group_schedules')->where('group_id', $crossGroup)->update(['start_time' => '11:00:00', 'end_time' => '12:00:00']);
        // One local schedule + one existing cross schedule + 19,998
        // synthetic nonoverlapping cross rows = the exact aggregate cap.
        $rows = [];
        for ($i = 0; $i < 19998; $i++) {
            $rows[] = [
                'group_id' => $crossGroup, 'slot_key' => (string) Str::uuid(), 'day_of_week' => 0,
                'start_time' => '11:00:00', 'end_time' => '12:00:00', 'effective_from' => '2027-06-01',
            ];
            if (count($rows) === 500) {
                DB::table('activity_group_schedules')->insert($rows);
                $rows = [];
            }
        }
        if ($rows !== []) {
            DB::table('activity_group_schedules')->insert($rows);
        }
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-06-01T05:00:00Z'), 'Africa/Cairo');
        $candidate = $this->missingCandidate($slot, '2027-06-06', [$other], $clock);
        $service = app(ScheduleConflictService::class);
        $this->withMissingOwner($group, [$employee, $other], function (object $owner) use ($crossGroup, $candidate, $clock, $service): void {
            $service->assertMissingLocked($owner, [$candidate], $clock);
            $this->missingSlot($crossGroup, 0, '11:00', '12:00');
            $this->conflict(fn () => $service->assertMissingLocked($owner, [$candidate], $clock), 'GROUP_GENERATION_LIMIT');
            $this->assertSame(0, DB::table('activity_classes')->count());
        });
    }

    public function test_classes_missing_actual_aggregate_row_cap_and_sentinel(): void
    {
        [$employee, $other, $crossGroup] = $this->fixture();
        $group = $this->missingGroup($crossGroup);
        $slot = $this->missingSlot($group, 0, '09:00', '10:00');
        // Historical/exceptional facts in the envelope but between the
        // candidate dates do not conflict. They still consume the row cap.
        $row = ['group_id' => $group, 'is_exceptional' => true, 'starts_at' => '2027-06-08 06:00:00', 'ends_at' => '2027-06-08 07:00:00'];
        for ($left = 19999; $left > 0; $left -= min(500, $left)) {
            DB::table('activity_classes')->insert(array_fill(0, min(500, $left), $row));
        }
        $cross = array_replace($row, ['group_id' => $crossGroup]);
        $id = DB::table('activity_classes')->insertGetId($cross);
        DB::table('activity_class_trainers')->insert(['class_id' => $id, 'employee_id' => $other]);
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-06-01T05:00:00Z'), 'Africa/Cairo');
        $candidates = [
            $this->missingCandidate($slot, '2027-06-06', [$other], $clock),
            $this->missingCandidate($slot, '2027-06-20', [$other], $clock),
        ];
        $service = app(ScheduleConflictService::class);
        $this->withMissingOwner($group, [$employee, $other], function (object $owner) use ($other, $cross, $candidates, $clock, $service): void {
            $service->assertMissingLocked($owner, $candidates, $clock);
            $id = DB::table('activity_classes')->insertGetId($cross);
            DB::table('activity_class_trainers')->insert(['class_id' => $id, 'employee_id' => $other]);
            $this->conflict(fn () => $service->assertMissingLocked($owner, $candidates, $clock), 'GROUP_GENERATION_LIMIT');
            $this->assertSame(20001, DB::table('activity_classes')->count());
            $this->assertSame(2, DB::table('activity_class_trainers')->count());
        });
    }

    private function missingGroup(int $crossGroup): int
    {
        return DB::table('activity_groups')->insertGetId([
            'activity_id' => DB::table('activity_groups')->where('id', $crossGroup)->value('activity_id'),
            'name' => 'Synthetic missing class group', 'start_date' => '2027-06-01', 'is_active' => false,
        ]);
    }

    private function missingSlot(int $group, int $day, string $start, string $end, string $from = '2027-06-01', ?string $to = null): array
    {
        $key = (string) Str::uuid();
        $id = DB::table('activity_group_schedules')->insertGetId([
            'group_id' => $group, 'slot_key' => $key, 'day_of_week' => $day, 'start_time' => $start.':00',
            'end_time' => $end.':00', 'effective_from' => $from, 'effective_to' => $to,
        ]);

        return ['id' => $id, 'slotKey' => $key, 'startTime' => $start, 'endTime' => $end, 'effectiveFrom' => $from];
    }

    private function missingCandidate(array $slot, string $date, array $trainers, GroupCalendar $clock): array
    {
        return [
            'slotKey' => $slot['slotKey'], 'scheduleId' => $slot['id'], 'scheduleFrom' => $slot['effectiveFrom'],
            'occurrenceWeek' => GroupCalendar::occurrenceWeek($date), 'date' => $date,
            ...$clock->interval($date, $slot['startTime'], $slot['endTime']),
            'trainerIds' => $trainers,
        ];
    }

    private function withMissingOwner(int $group, array $employees, callable $operation): void
    {
        DB::transaction(function () use ($group, $employees, $operation): void {
            app(IdentityMutex::class)->lock();
            $owner = app(ClassMutationContext::class)->lockOwner($group);
            sort($employees, SORT_NUMERIC);
            DB::table('employees')->whereIn('id', $employees)->orderBy('id')->lockForUpdate()->get(['id']);
            $operation($owner);
        }, 1);
        $this->assertSame(0, DB::transactionLevel());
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

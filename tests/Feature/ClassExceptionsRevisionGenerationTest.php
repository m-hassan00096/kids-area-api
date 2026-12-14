<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Support\GroupCalendar;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Modules\Identity\Services\ActivitiesClassExceptionsActivation;
use Modules\Identity\Services\ActivitiesClassSchemaProfile;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Modules\Identity\Services\IdentityMutex;
use Tests\Support\ClassExceptionFixtureMigrations;

final class ClassExceptionsRevisionGenerationTest extends IdentityDatabaseTestCase
{
    private const MAX_REVISION = 9007199254740991;

    protected function fixtureMigrationPaths(): array
    {
        return ClassExceptionFixtureMigrations::full();
    }

    public function test_full_profile_changes_once_for_trainer_only_same_second_aba_and_time_version_changes(): void
    {
        [$group, $employees, $slots] = $this->fixture(2);
        // Synthetic full25-before-F04-activation state: prior owners must
        // still maintain revisions independently of the new grant marker.
        DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassExceptionsActivation::FEATURE_KEY)->delete();
        $clock = $this->clock();
        $service = app(ClassGenerationService::class);
        $first = $this->candidate($service, $clock, $slots[0], '2027-01-10', $employees);
        $second = $this->candidate($service, $clock, $slots[1], '2027-01-10', $employees);
        $a = ClassGenerationService::key($first);
        $b = ClassGenerationService::key($second);
        $desired = [$a => $first, $b => $second];

        DB::transaction(function () use ($group, $employees, $clock, $service, $a, $first): void {
            $profile = $this->lockOwner($group, $employees);
            $service->persistLocked($group, $service->plan($clock, [$a => $first], [], []), $clock, $profile);
        }, 1);
        DB::transaction(function () use ($group, $employees, $clock, $service, $b, $second): void {
            $profile = $this->lockOwner($group, $employees, classes: true);
            $ids = $service->insertMissingLocked($group, [$b => $second], $clock, $profile);
            $this->assertCount(1, $ids);
        }, 1);

        DB::transaction(function () use ($group, $employees, $slots, $clock, $service, $desired, $a, $b): void {
            $profile = $this->lockOwner($group, $employees);
            $original = $service->loadLocked($group, $desired, $profile);
            $this->assertSame(1, $original[$a]['revision']);
            $this->assertSame(1, $original[$b]['revision']);
            $stamp = DB::table('activity_classes')->where('id', $original[$a]['id'])->value('updated_at');

            $trainerOnly = $desired;
            $trainerOnly[$a]['trainerIds'] = [$employees[1]];
            $service->persistLocked($group, $service->plan($clock, $trainerOnly, $original, $desired), $clock, $profile);
            $changed = $service->loadLocked($group, $desired, $profile);
            $this->assertSame(2, $changed[$a]['revision']);
            $this->assertSame($original[$a]['id'], $changed[$a]['id']);
            $this->assertSame($original[$a]['scheduleId'], $changed[$a]['scheduleId']);
            $this->assertSame($original[$a]['startsAt'], $changed[$a]['startsAt']);
            $this->assertSame([$employees[1] => $original[$a]['trainerLinks'][$employees[1]]], $changed[$a]['trainerLinks']);
            $this->assertSame($original[$b], $changed[$b]);

            // A -> B -> A, all at exactly the same clock instant. Returning
            // to old nominal facts cannot reset the optimistic token.
            $service->persistLocked($group, $service->plan($clock, $desired, $changed, $trainerOnly), $clock, $profile);
            $restored = $service->loadLocked($group, $desired, $profile);
            $this->assertSame(3, $restored[$a]['revision']);
            $this->assertSame($original[$a]['id'], $restored[$a]['id']);
            $this->assertSame(array_keys($original[$a]['trainerLinks']), array_keys($restored[$a]['trainerLinks']));
            $this->assertSame($original[$a]['trainerLinks'][$employees[1]], $restored[$a]['trainerLinks'][$employees[1]]);
            $this->assertSame($stamp, DB::table('activity_classes')->where('id', $original[$a]['id'])->value('updated_at'));

            // Combined schedule provenance, time and trainer changes bump
            // once, not once per column or individual trainer link.
            DB::table('activity_group_schedules')->where('id', $slots[0]['id'])->update(['effective_to' => '2027-01-10']);
            $versionId = DB::table('activity_group_schedules')->insertGetId([
                'group_id' => $group, 'slot_key' => $slots[0]['slotKey'], 'day_of_week' => $slots[0]['dayOfWeek'],
                'start_time' => '07:30:00', 'end_time' => '08:30:00', 'effective_from' => '2027-01-10',
            ]);
            $version = array_replace($slots[0], ['id' => $versionId, 'startTime' => '07:30', 'endTime' => '08:30', 'effectiveFrom' => '2027-01-10']);
            $moved = $desired;
            $moved[$a] = $this->candidate($service, $clock, $version, '2027-01-10', [$employees[1]]);
            $service->persistLocked($group, $service->plan($clock, $moved, $restored, $desired), $clock, $profile);
            $after = $service->loadLocked($group, $desired, $profile);
            $this->assertSame(4, $after[$a]['revision']);
            $this->assertSame($original[$a]['id'], $after[$a]['id']);
            $this->assertSame((int) $versionId, $after[$a]['scheduleId']);
            $this->assertSame('2027-01-10 05:30:00', $after[$a]['startsAt']);
            $this->assertSame('2027-01-10 06:30:00', $after[$a]['endsAt']);
            $this->assertSame($original[$b], $after[$b]);
            $this->assertSame($stamp, DB::table('activity_classes')->where('id', $original[$a]['id'])->value('updated_at'));

            // A no-op diff and F03 empty/replayed insert sets never bump an
            // existing token. The action separates replay before insertion.
            $db = DB::connection();
            $db->enableQueryLog();
            $db->flushQueryLog();
            try {
                $service->persistLocked($group, $service->plan($clock, $moved, $after, $moved), $clock, $profile);
                $this->assertSame([], $service->insertMissingLocked($group, [], $clock, $profile));
                try {
                    $service->insertMissingLocked($group, [$a => $moved[$a]], $clock, $profile);
                    $this->fail('A persisted identity was accepted as missing.');
                } catch (LogicException $failure) {
                    $this->assertSame('Missing class insert set contains persisted identities.', $failure->getMessage());
                }
                $this->assertSame([], $this->writes($db->getQueryLog()));
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $this->assertSame($after, $service->loadLocked($group, $desired, $profile));
        }, 1);
        $this->assertNoManualEffects();
    }

    public function test_full_profile_guards_each_changed_revision_in_bounded_500_row_batches(): void
    {
        [$group, $employees, $slots] = $this->fixture(50);
        $service = app(ClassGenerationService::class);
        $clock = $this->clock();
        $desired = [];
        // Synthetic persisted future identities beyond the rolling window
        // exercise the existing bounded reconciliation path, not catch-up.
        for ($i = 0; $i < 501; $i++) {
            $week = GroupCalendar::addDays('2027-01-03', 7 * intdiv($i, 50));
            $candidate = $this->candidate($service, $clock, $slots[$i % 50], $week, $employees);
            $desired[ClassGenerationService::key($candidate)] = $candidate;
        }
        $this->assertCount(501, $desired);

        DB::transaction(function () use ($group, $employees, $service, $clock, $desired): void {
            $profile = $this->lockOwner($group, $employees);
            $service->persistLocked($group, $service->plan($clock, $desired, [], []), $clock, $profile);
            $before = $service->loadLocked($group, $desired, $profile);
            $this->assertSame([1], array_values(array_unique(array_column($before, 'revision'))));
            $next = $desired;
            foreach ($next as &$candidate) {
                $candidate['trainerIds'] = [$employees[1]];
            }
            unset($candidate);

            $db = DB::connection();
            $db->enableQueryLog();
            $db->flushQueryLog();
            try {
                $service->persistLocked($group, $service->plan($clock, $next, $before, $desired), $clock, $profile);
                $updates = array_values(array_filter($db->getQueryLog(), static fn (array $entry): bool => str_starts_with(strtolower($entry['query']), 'update activity_classes set ')));
                $this->assertCount(2, $updates);
                $this->assertSame([500, 1], array_map(static fn (array $entry): int => substr_count($entry['query'], '(id = ? AND revision = ?)'), $updates));
                foreach ($updates as $entry) {
                    $this->assertStringContainsString('revision = revision + 1', $entry['query']);
                }
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $after = $service->loadLocked($group, $desired, $profile);
            $this->assertCount(501, $after);
            foreach ($before as $key => $row) {
                $this->assertSame($row['id'], $after[$key]['id']);
                $this->assertSame(2, $after[$key]['revision']);
                $this->assertSame([$employees[1] => $row['trainerLinks'][$employees[1]]], $after[$key]['trainerLinks']);
            }
        }, 1);
        $this->assertSame(501, DB::table('activity_class_trainers')->count());
        $this->assertNoManualEffects();
    }

    public function test_revision_cap_conflicts_before_any_class_write_and_retained_maximum_is_unchanged(): void
    {
        [$group, $employees, $slots] = $this->fixture(2);
        $clock = $this->clock();
        $service = app(ClassGenerationService::class);
        $desired = [];
        foreach ($slots as $slot) {
            $candidate = $this->candidate($service, $clock, $slot, '2027-01-10', $employees);
            $desired[ClassGenerationService::key($candidate)] = $candidate;
        }

        DB::transaction(function () use ($group, $employees, $clock, $service, $desired): void {
            $profile = $this->lockOwner($group, $employees);
            $service->persistLocked($group, $service->plan($clock, $desired, [], []), $clock, $profile);
            $initial = $service->loadLocked($group, $desired, $profile);
            $capped = array_key_last($initial);
            DB::table('activity_classes')->where('id', $initial[$capped]['id'])->update(['revision' => self::MAX_REVISION]);
            $before = $service->loadLocked($group, $desired, $profile);
            $next = $desired;
            foreach ($next as &$candidate) {
                $candidate['trainerIds'] = [$employees[1]];
            }
            unset($candidate);

            $db = DB::connection();
            $db->enableQueryLog();
            $db->flushQueryLog();
            try {
                $service->persistLocked($group, $service->plan($clock, $desired, $before, $desired), $clock, $profile);
                try {
                    $service->persistLocked($group, $service->plan($clock, $next, $before, $desired), $clock, $profile);
                    $this->fail('A changed capped revision was accepted.');
                } catch (BusinessException $failure) {
                    $this->assertSame(409, $failure->httpStatus);
                    $this->assertSame('CLASS_REVISION_CONFLICT', $failure->errorCode);
                }
                $this->assertSame([], $this->writes($db->getQueryLog()));
            } finally {
                $db->disableQueryLog();
                $db->flushQueryLog();
            }
            $this->assertSame($before, $service->loadLocked($group, $desired, $profile));

            DB::table('activity_classes')->where('id', $initial[$capped]['id'])->update(['revision' => self::MAX_REVISION - 1]);
            $almost = $service->loadLocked($group, $desired, $profile);
            $service->persistLocked($group, $service->plan($clock, $next, $almost, $desired), $clock, $profile);
            $final = $service->loadLocked($group, $desired, $profile);
            $this->assertSame(self::MAX_REVISION, $final[$capped]['revision']);
            foreach ($initial as $key => $row) {
                $this->assertSame($row['id'], $final[$key]['id']);
                $this->assertSame([$employees[1] => $row['trainerLinks'][$employees[1]]], $final[$key]['trainerLinks']);
            }
        }, 1);
        $this->assertNoManualEffects();
    }

    private function clock(): GroupCalendar
    {
        return GroupCalendar::at(new DateTimeImmutable('2027-01-02T08:00:00Z'), 'Africa/Cairo');
    }

    private function candidate(ClassGenerationService $service, GroupCalendar $clock, array $slot, string $week, array $employees): array
    {
        $trainers = array_map(static fn (int $employee): array => ['employeeId' => $employee, 'effectiveFrom' => '2027-01-03', 'effectiveTo' => null], $employees);
        $candidate = $service->nominal($clock, '2027-01-03', null, $week, [$slot], $trainers);
        $this->assertNotNull($candidate);

        return $candidate;
    }

    private function fixture(int $count): array
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic revision job']);
        $employees = [];
        for ($i = 0; $i < 2; $i++) {
            $employees[] = (int) DB::table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic revision trainer '.$i, 'attendance_type' => 2]);
        }
        $activity = DB::table('activities')->insertGetId(['name' => 'Synthetic revision activity', 'supports_hourly' => false, 'supports_subscription' => true, 'monthly_price' => '100.00']);
        $group = (int) DB::table('activity_groups')->insertGetId(['activity_id' => $activity, 'name' => 'Synthetic revision group', 'start_date' => '2027-01-03']);
        foreach ($employees as $employee) {
            DB::table('activity_group_trainers')->insert(['group_id' => $group, 'employee_id' => $employee, 'effective_from' => '2027-01-03']);
        }
        $slots = [];
        for ($i = 0; $i < $count; $i++) {
            $key = (string) Str::uuid();
            $day = intdiv($i, 10);
            $start = sprintf('%02d:00', $i % 10 + 8);
            $end = sprintf('%02d:00', $i % 10 + 9);
            $id = (int) DB::table('activity_group_schedules')->insertGetId([
                'group_id' => $group, 'slot_key' => $key, 'day_of_week' => $day,
                'start_time' => $start.':00', 'end_time' => $end.':00', 'effective_from' => '2027-01-03',
            ]);
            $slots[] = ['id' => $id, 'slotKey' => $key, 'dayOfWeek' => $day, 'startTime' => $start, 'endTime' => $end, 'effectiveFrom' => '2027-01-03', 'effectiveTo' => null];
        }

        return [$group, $employees, $slots];
    }

    private function lockOwner(int $group, array $employees, bool $classes = false): string
    {
        app(IdentityMutex::class)->lock();
        $profile = $classes
            ? app(ActivitiesClassesActivation::class)->requireCompletedProfile()
            : app(ActivitiesGroupsActivation::class)->requireCompletedProfile();
        $this->assertSame(ActivitiesClassSchemaProfile::FULL, $profile);
        $activity = DB::table('activity_groups')->where('id', $group)->value('activity_id');
        DB::table('activities')->where('id', $activity)->lockForUpdate()->first();
        DB::table('activity_groups')->where('id', $group)->lockForUpdate()->first();
        DB::table('employees')->whereIn('id', $employees)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('activity_group_trainers')->where('group_id', $group)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('activity_group_schedules')->where('group_id', $group)->orderBy('id')->lockForUpdate()->get(['id']);

        return $profile;
    }

    private function writes(array $queries): array
    {
        return array_values(array_filter($queries, static fn (array $entry): bool => ! str_starts_with(strtolower($entry['query']), 'select ')));
    }

    private function assertNoManualEffects(): void
    {
        $this->assertSame(0, DB::table('activity_class_changes')->count());
        $this->assertSame(0, DB::table('activity_class_change_trainers')->count());
        $this->assertSame(0, DB::table('activity_class_command_receipts')->count());
        $this->assertSame(0, DB::transactionLevel());
    }
}

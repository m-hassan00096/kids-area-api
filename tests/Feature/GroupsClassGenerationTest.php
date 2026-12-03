<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Support\GroupCalendar;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\IdentityMutex;

class GroupsClassGenerationTest extends IdentityDatabaseTestCase
{
    private const SLOT = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';

    public function test_horizon_split_week_and_extra_materialized_keys(): void
    {
        $clock = GroupCalendar::at(new DateTimeImmutable('2026-12-06T08:00:00Z'), 'Africa/Cairo');
        $service = app(ClassGenerationService::class);
        $trainers = [['employeeId' => 1, 'effectiveFrom' => '2026-12-06', 'effectiveTo' => null]];
        $slot = $this->slot(1, self::SLOT, 0, '09:00', '10:00', '2026-12-06');
        $candidates = $service->candidates($clock, '2026-12-06', null, [$slot], $trainers);
        $this->assertCount(8, $candidates);
        $this->assertSame('2026-12-13', array_values($candidates)[0]['date']);
        $this->assertSame('2027-01-31', array_values($candidates)[7]['date']);
        $this->assertSame([], $service->candidates($clock, '2026-12-06', '2026-12-06', [$slot], $trainers));
        $this->assertSame([1 => []], $service->requiredDates($clock, '2026-12-06', '2026-12-06', [$slot], $trainers, []));

        $old = array_replace($slot, ['effectiveTo' => '2026-12-08']);
        $new = $this->slot(2, self::SLOT, 4, '10:00', '11:00', '2026-12-08');
        $split = $service->candidates($clock, '2026-12-06', null, [$old, $new], $trainers);
        $this->assertArrayNotHasKey(self::SLOT.'|2026-12-06', $split);
        $this->assertSame('2026-12-17', array_values($split)[0]['date']);
        $extra = ['slotKey' => self::SLOT, 'occurrenceWeek' => '2027-06-06'];
        $later = $service->candidates($clock, '2026-12-06', null, [$old, $new], $trainers, [$extra]);
        $this->assertCount(count($split) + 1, $later);
        $this->assertSame('2027-06-10', $later[ClassGenerationService::key($extra)]['date']);
        $this->assertSame(2, $later[ClassGenerationService::key($extra)]['scheduleId']);
        $this->assertContains('2027-06-10', $service->requiredDates($clock, '2026-12-06', null, [$old, $new], $trainers, $later)[1]);
        $futureVersion = $this->slot(3, self::SLOT, 0, '09:00', '10:00', '2027-06-06');
        $this->assertSame([1 => ['2027-06-06']], $service->requiredDates($clock, '2026-12-06', null, [$futureVersion], $trainers, []));
    }

    public function test_native_bulk_generation_replay_stable_update_and_disposable_deletion(): void
    {
        [$group, $employees, $slots, $trainers] = $this->fixture();
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-01-02T08:00:00Z'), 'Africa/Cairo');
        $service = app(ClassGenerationService::class);
        DB::transaction(function () use ($group, $employees, $slots, $trainers, $clock, $service): void {
            $this->lockOwner($group, $employees);
            $desired = $service->candidates($clock, '2027-01-03', null, $slots, $trainers);
            $this->assertGreaterThan(400, count($desired));
            $this->assertLessThanOrEqual(450, count($desired));
            $plan = $service->plan($clock, $desired, [], []);
            $service->persistLocked($group, $plan, $clock);
            $before = $service->loadLocked($group, $desired);
            $this->assertCount(count($desired), $before);
            $this->assertSame(count($desired) * 10, DB::table('activity_class_trainers')->count());
            $again = $service->plan($clock, $desired, $before, $desired);
            $this->assertSame([], $again['insert']);
            $this->assertSame([], $again['update']);
            $this->assertSame([], $again['delete']);
            $service->persistLocked($group, $again, $clock);
            $this->assertSame($before, $service->loadLocked($group, $desired));

            $keys = array_keys($desired);
            $changed = $keys[1];
            $removed = $keys[array_key_last($keys)];
            $retained = $keys[0];
            $old = $desired[$changed];
            $version = DB::table('activity_group_schedules')->where('id', $old['scheduleId'])->first();
            DB::table('activity_group_schedules')->where('id', $version->id)->update(['effective_to' => $old['date']]);
            $startTime = (new DateTimeImmutable('2000-01-01 '.$version->start_time))->modify('+1 minute')->format('H:i:s');
            $newVersion = DB::table('activity_group_schedules')->insertGetId([
                'group_id' => $group, 'slot_key' => $version->slot_key, 'day_of_week' => $version->day_of_week,
                'start_time' => $startTime, 'end_time' => $version->end_time, 'effective_from' => $old['date'],
            ]);
            $new = $desired;
            $changedCount = 0;
            foreach ($new as &$candidate) {
                if ($candidate['slotKey'] === $old['slotKey'] && $candidate['date'] >= $old['date']) {
                    $candidate['scheduleId'] = $newVersion;
                    $candidate['scheduleFrom'] = $old['date'];
                    $candidate['startsAt'] = $candidate['startsAt']->modify('+1 minute');
                    $changedCount++;
                }
            }
            unset($candidate);
            $new[$changed]['trainerIds'] = array_slice($employees, 1);
            unset($new[$removed]);
            $plan = $service->plan($clock, $new, $before, $desired);
            $this->assertGreaterThan(1, $changedCount);
            $this->assertCount($changedCount, $plan['update']);
            $this->assertCount(1, $plan['delete']);
            $service->persistLocked($group, $plan, $clock);
            $after = $service->loadLocked($group, $desired);
            $this->assertSame($before[$changed]['id'], $after[$changed]['id']);
            $this->assertSame($before[$changed]['trainerLinks'][$employees[1]], $after[$changed]['trainerLinks'][$employees[1]]);
            $this->assertArrayNotHasKey($employees[0], $after[$changed]['trainerLinks']);
            $this->assertArrayNotHasKey($removed, $after);
            $this->assertSame($before[$retained], $after[$retained]);

            DB::table('activity_classes')->where('id', $after[$retained]['id'])->update(['status' => 2]);
            $protected = $service->loadLocked($group, $desired);
            $same = $service->plan($clock, $new, $protected, $new);
            $this->assertSame(2, $same['retained'][$retained]['status']);
            $without = $new;
            unset($without[$retained]);
            $this->conflict(fn () => $service->plan($clock, $without, $protected, $new), 'GROUP_HAS_DEPENDENCIES');
            $this->assertSame($protected, $service->loadLocked($group, $desired));
        }, 1);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_native_late_assignment_failure_rolls_back_all_bulk_inserts_and_bounds(): void
    {
        [$group, $employees, $slots, $trainers] = $this->fixture();
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-01-02T08:00:00Z'), 'Africa/Cairo');
        $service = app(ClassGenerationService::class);
        $desired = $service->candidates($clock, '2027-01-03', null, $slots, $trainers);
        $bad = $desired;
        $key = array_key_last($bad);
        $bad[$key]['trainerIds'][9] = 999999;
        try {
            DB::transaction(function () use ($group, $employees, $service, $clock, $bad): void {
                $this->lockOwner($group, $employees);
                $service->persistLocked($group, $service->plan($clock, $bad, [], []), $clock);
            }, 1);
            $this->fail('Native missing trainer was accepted.');
        } catch (QueryException $exception) {
            $this->assertSame(1452, (int) $exception->errorInfo[1]);
        }
        $this->assertSame(0, DB::table('activity_classes')->count());
        $this->assertSame(0, DB::table('activity_class_trainers')->count());

        $many = [];
        for ($i = 0; $i < 1001; $i++) {
            $many['identity-'.$i] = array_values($desired)[0];
        }
        $this->conflict(fn () => $service->plan($clock, $many, [], []), 'GROUP_GENERATION_LIMIT');
        $tooManyLinks = array_fill_keys(array_keys($desired), ['trainerIds' => range(1, 51)]);
        $this->conflict(fn () => $service->plan($clock, $tooManyLinks, [], []), 'GROUP_GENERATION_LIMIT');
    }

    private function fixture(): array
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic generation job']);
        $employees = [];
        $trainers = [];
        for ($i = 0; $i < 10; $i++) {
            $id = DB::table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic trainer '.$i, 'attendance_type' => 2]);
            $employees[] = $id;
            $trainers[] = ['employeeId' => $id, 'effectiveFrom' => '2027-01-03', 'effectiveTo' => null];
        }
        $activity = DB::table('activities')->insertGetId(['name' => 'Synthetic generation activity', 'supports_hourly' => false, 'supports_subscription' => true, 'monthly_price' => '100.00']);
        $group = DB::table('activity_groups')->insertGetId(['activity_id' => $activity, 'name' => 'Synthetic generation group', 'start_date' => '2027-01-03']);
        foreach ($employees as $id) {
            DB::table('activity_group_trainers')->insert(['group_id' => $group, 'employee_id' => $id, 'effective_from' => '2027-01-03']);
        }
        $slots = [];
        for ($i = 0; $i < 50; $i++) {
            $key = (string) Str::uuid();
            $day = intdiv($i, 10);
            $start = sprintf('%02d:00', $i % 10 + 8);
            $end = sprintf('%02d:00', $i % 10 + 9);
            $id = DB::table('activity_group_schedules')->insertGetId(['group_id' => $group, 'slot_key' => $key, 'day_of_week' => $day, 'start_time' => $start.':00', 'end_time' => $end.':00', 'effective_from' => '2027-01-03']);
            $slots[] = $this->slot($id, $key, $day, $start, $end, '2027-01-03');
        }

        return [$group, $employees, $slots, $trainers];
    }

    private function lockOwner(int $group, array $employees): void
    {
        app(IdentityMutex::class)->lock();
        $activity = DB::table('activity_groups')->where('id', $group)->value('activity_id');
        DB::table('activities')->where('id', $activity)->lockForUpdate()->first();
        DB::table('activity_groups')->where('id', $group)->lockForUpdate()->first();
        DB::table('employees')->whereIn('id', $employees)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('activity_group_trainers')->where('group_id', $group)->orderBy('id')->lockForUpdate()->get(['id']);
        DB::table('activity_group_schedules')->where('group_id', $group)->orderBy('id')->lockForUpdate()->get(['id']);
    }

    private function slot(int $id, string $key, int $day, string $start, string $end, string $from): array
    {
        return ['id' => $id, 'slotKey' => $key, 'dayOfWeek' => $day, 'startTime' => $start, 'endTime' => $end, 'effectiveFrom' => $from, 'effectiveTo' => null];
    }

    private function conflict(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail('Invalid generation accepted.');
        } catch (BusinessException $exception) {
            $this->assertSame(409, $exception->httpStatus);
            $this->assertSame($code, $exception->errorCode);
        }
    }
}

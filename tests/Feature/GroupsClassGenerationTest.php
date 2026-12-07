<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Services\ClassMutationContext;
use Modules\Activities\Services\ClassOccurrenceLookup;
use Modules\Activities\Support\GroupCalendar;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Services\IdentityMutex;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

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

    public function test_classes_exact_global_identity_lookup_is_batched_and_independent_of_actual_facts(): void
    {
        [$group, $employees, $slots] = $this->fixture();
        $other = DB::table('activity_groups')->insertGetId([
            'activity_id' => DB::table('activity_groups')->where('id', $group)->value('activity_id'),
            'name' => 'Synthetic other generation group',
            'start_date' => '2027-01-03',
        ]);
        $otherSchedule = DB::table('activity_group_schedules')->insertGetId([
            'group_id' => $other, 'slot_key' => $slots[0]['slotKey'], 'day_of_week' => 0,
            'start_time' => '08:00:00', 'end_time' => '09:00:00', 'effective_from' => '2027-01-03',
        ]);
        $identity = ['groupId' => $group, 'slotKey' => $slots[0]['slotKey'], 'occurrenceWeek' => '2027-01-03'];
        $otherIdentity = array_replace($identity, ['groupId' => $other]);
        $cross = ['groupId' => $group, 'slotKey' => $slots[1]['slotKey'], 'occurrenceWeek' => '2027-01-10'];
        $actual = DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $slots[0]['id'], 'slot_key' => $identity['slotKey'], 'occurrence_week' => $identity['occurrenceWeek'],
            'starts_at' => '2027-05-01 10:00:00', 'ends_at' => '2027-05-01 11:00:00', 'status' => 2,
        ]);
        $otherActual = DB::table('activity_classes')->insertGetId([
            'group_id' => $other, 'schedule_id' => $otherSchedule, 'slot_key' => $identity['slotKey'], 'occurrence_week' => $identity['occurrenceWeek'],
            'starts_at' => '2027-01-03 06:00:00', 'ends_at' => '2027-01-03 07:00:00', 'status' => 1,
        ]);
        DB::table('activity_classes')->insert([
            'group_id' => $group, 'schedule_id' => $slots[1]['id'], 'slot_key' => $cross['slotKey'], 'occurrence_week' => $cross['occurrenceWeek'],
            'starts_at' => '2027-01-10 07:00:00', 'ends_at' => '2027-01-10 08:00:00', 'status' => 0,
        ]);
        DB::table('activity_classes')->insert([
            'group_id' => $group, 'starts_at' => '2027-01-03 06:00:00', 'ends_at' => '2027-01-03 07:00:00', 'is_exceptional' => true,
        ]);
        DB::table('activity_class_trainers')->insert(['class_id' => $actual, 'employee_id' => $employees[0]]);
        $lookup = app(ClassOccurrenceLookup::class);
        $this->invalidCandidate(fn () => $lookup->find([$identity]));

        DB::transaction(function () use ($lookup, $identity, $otherIdentity, $cross, $actual, $otherActual): void {
            $connection = DB::connection();
            $connection->enableQueryLog();
            try {
                // The cross row matches a Cartesian group/slot/week filter,
                // but neither complete requested tuple. The moved/cancelled
                // row must suppress its original identity regardless of dates.
                $missing = array_replace($cross, ['occurrenceWeek' => '2027-01-03']);
                $otherWeek = array_replace($otherIdentity, ['occurrenceWeek' => '2027-01-10']);
                $requested = [$identity, $otherIdentity, $missing, $otherWeek];
                for ($i = 4; $i < 501; $i++) {
                    $requested[] = array_replace($identity, ['slotKey' => (string) Str::uuid()]);
                }

                $before = count($connection->getQueryLog());
                $this->assertSame([], $lookup->find([]));
                $this->assertCount($before, $connection->getQueryLog());
                $found = $lookup->find($requested);
                $expected = [ClassOccurrenceLookup::key($identity) => $actual, ClassOccurrenceLookup::key($otherIdentity) => $otherActual];
                $this->assertEquals($expected, $found);
                $queries = array_slice($connection->getQueryLog(), $before);
                $this->assertCount(2, $queries);
                $this->assertSame([1500, 3], array_map(static fn (array $query): int => count($query['bindings']), $queries));
                foreach ($queries as $query) {
                    $sql = strtolower($query['query']);
                    $this->assertStringContainsString('activity_classes', $sql);
                    $this->assertStringNotContainsString('activity_class_trainers', $sql);
                    $this->assertStringNotContainsString('starts_at', $sql);
                    $this->assertStringNotContainsString('status', $sql);
                    $this->assertStringNotContainsString('for update', $sql);
                }

                $before = count($connection->getQueryLog());
                $this->invalidCandidate(fn () => $lookup->find([$identity, $identity]));
                $this->invalidCandidate(fn () => $lookup->find([$identity, $otherIdentity], locked: true));
                $this->invalidCandidate(fn () => $lookup->find([array_replace($identity, ['occurrenceWeek' => '2027-01-04'])]));
                $this->invalidCandidate(fn () => $lookup->find([array_replace($identity, ['slotKey' => strtoupper($identity['slotKey'])])]));
                $this->conflict(fn () => $lookup->find(array_fill(0, 20001, $identity)), 'CLASS_CALENDAR_LIMIT');
                $this->conflict(fn () => $lookup->find(array_fill(0, 1001, $identity), locked: true), 'GROUP_GENERATION_LIMIT');
                $this->assertCount($before, $connection->getQueryLog());
            } finally {
                $connection->disableQueryLog();
                $connection->flushQueryLog();
            }
        }, 1);

        DB::transaction(function () use ($group, $employees, $lookup, $identity, $actual): void {
            $this->lockOwner($group, $employees);
            $this->assertSame([ClassOccurrenceLookup::key($identity) => $actual], $lookup->find([$identity], locked: true));
        }, 1);
        $this->assertSame(4, DB::table('activity_classes')->count());
        $this->assertSame(1, DB::table('activity_class_trainers')->count());
    }

    public function test_classes_missing_only_insert_preserves_existing_facts_and_verifies_batch_ids(): void
    {
        [$group, $employees, $slots, $trainers] = $this->fixture();
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-01-02T08:00:00Z'), 'Africa/Cairo');
        $service = app(ClassGenerationService::class);
        $desired = $service->candidates($clock, '2027-01-03', null, $slots, $trainers);
        $key = array_key_first($desired);
        $existingCandidate = [$key => $desired[$key]];
        $this->invalidCandidate(fn () => $service->insertMissingLocked($group, $existingCandidate, $clock));

        DB::transaction(function () use ($group, $employees, $clock, $service, $desired, $key, $existingCandidate): void {
            $this->lockOwner($group, $employees);
            $existing = $service->insertMissingLocked($group, $existingCandidate, $clock);
            $this->assertCount(1, $existing);
            DB::table('activity_classes')->where('id', $existing[$key])->update([
                'starts_at' => '2027-05-01 10:00:00', 'ends_at' => '2027-05-01 11:00:00', 'status' => 2,
            ]);
            $exceptional = DB::table('activity_classes')->insertGetId([
                'group_id' => $group, 'starts_at' => '2027-05-02 10:00:00', 'ends_at' => '2027-05-02 11:00:00', 'is_exceptional' => true,
            ]);
            DB::table('activity_class_trainers')->insert(['class_id' => $exceptional, 'employee_id' => $employees[0]]);
            $existingIds = [$existing[$key], $exceptional];
            $beforeClasses = DB::table('activity_classes')->whereIn('id', $existingIds)->orderBy('id')->get()->toArray();
            $beforeLinks = DB::table('activity_class_trainers')->whereIn('class_id', $existingIds)->orderBy('id')->get()->toArray();
            $missing = $desired;
            unset($missing[$key]);
            $next = array_key_first($missing);
            $candidate = $missing[$next];
            $connection = DB::connection();
            $connection->enableQueryLog();
            try {
                $before = count($connection->getQueryLog());
                $this->assertSame([], $service->insertMissingLocked($group, [], $clock));
                $this->assertCount($before, $connection->getQueryLog());
                $this->invalidCandidate(fn () => $service->insertMissingLocked($group, [$next => $candidate + ['groupId' => $group + 1]], $clock));
                $this->invalidCandidate(fn () => $service->insertMissingLocked($group, [$candidate, $candidate], $clock));
                $this->invalidCandidate(fn () => $service->insertMissingLocked($group, [$next => array_replace($candidate, ['trainerIds' => [$employees[0], $employees[0]]])], $clock));
                $this->invalidCandidate(fn () => $service->insertMissingLocked($group, [$next => array_replace($candidate, ['scheduleId' => PHP_INT_MAX])], $clock));
                $this->invalidCandidate(fn () => $service->insertMissingLocked($group, $existingCandidate, $clock));
                $this->conflict(fn () => $service->insertMissingLocked($group, array_fill(0, 1001, $candidate), $clock), 'GROUP_GENERATION_LIMIT');
                foreach (array_slice($connection->getQueryLog(), $before) as $query) {
                    $this->assertStringStartsWith('select ', strtolower($query['query']));
                }

                $before = count($connection->getQueryLog());
                $inserted = $service->insertMissingLocked($group, $missing, $clock);
                $this->assertCount(count($missing), $inserted);
                $this->assertCount(count($missing), array_unique($inserted));
                $queries = array_slice($connection->getQueryLog(), $before);
                $writes = array_values(array_filter($queries, static fn (array $query): bool => ! str_starts_with(strtolower($query['query']), 'select ')));
                $this->assertCount((int) ceil(count($missing) / 500) + (int) ceil(count($missing) * 10 / 500), $writes);
                foreach ($writes as $query) {
                    $this->assertStringStartsWith('insert into ', strtolower($query['query']));
                    $this->assertStringNotContainsString('ignore', strtolower($query['query']));
                    $this->assertStringNotContainsString('on duplicate', strtolower($query['query']));
                }
            } finally {
                $connection->disableQueryLog();
                $connection->flushQueryLog();
            }

            $final = $service->loadLocked($group, $missing);
            foreach ($inserted as $identity => $id) {
                $this->assertSame($id, $final[$identity]['id']);
                $this->assertSame($missing[$identity]['scheduleId'], $final[$identity]['scheduleId']);
                $this->assertSame($missing[$identity]['startsAt']->format('Y-m-d H:i:s'), $final[$identity]['startsAt']);
                $this->assertSame(0, $final[$identity]['status']);
                $this->assertSame($employees, array_keys($final[$identity]['trainerLinks']));
            }
            $this->assertEquals($beforeClasses, DB::table('activity_classes')->whereIn('id', $existingIds)->orderBy('id')->get()->toArray());
            $this->assertEquals($beforeLinks, DB::table('activity_class_trainers')->whereIn('class_id', $existingIds)->orderBy('id')->get()->toArray());
        }, 1);
        $this->assertSame(count($desired) + 1, DB::table('activity_classes')->count());
        $this->assertSame(count($desired) * 10 + 1, DB::table('activity_class_trainers')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_classes_missing_only_late_native_link_failure_rolls_back_all_batches(): void
    {
        [$group, $employees, $slots, $trainers] = $this->fixture();
        $clock = GroupCalendar::at(new DateTimeImmutable('2027-01-02T08:00:00Z'), 'Africa/Cairo');
        $service = app(ClassGenerationService::class);
        $desired = $service->candidates($clock, '2027-01-03', null, $slots, $trainers);
        $last = array_key_last($desired);
        $desired[$last]['trainerIds'][9] = 999999;
        $connection = DB::connection();
        $connection->enableQueryLog();
        try {
            try {
                DB::transaction(function () use ($group, $employees, $service, $clock, $desired): void {
                    $this->lockOwner($group, $employees);
                    $service->insertMissingLocked($group, $desired, $clock);
                }, 1);
                $this->fail('Native late missing trainer was accepted.');
            } catch (QueryException $failure) {
                $this->assertSame(1452, (int) $failure->errorInfo[1]);
            }
            $queries = $connection->getQueryLog();
            $successfulLinks = array_filter($queries, static fn (array $query): bool => str_starts_with(strtolower($query['query']), 'insert into `activity_class_trainers`'));
            $this->assertGreaterThan(1, count($successfulLinks));
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
        $this->assertSame(0, DB::table('activity_classes')->count());
        $this->assertSame(0, DB::table('activity_class_trainers')->count());
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_class_owner_and_single_replay_lock_only_existing_identity_without_employee_history(): void
    {
        [$group, $employees, $slots] = $this->fixture();
        $identity = ['groupId' => $group, 'slotKey' => $slots[0]['slotKey'], 'occurrenceWeek' => '2027-01-03'];
        $id = DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $slots[0]['id'], 'slot_key' => $identity['slotKey'],
            'occurrence_week' => $identity['occurrenceWeek'], 'starts_at' => '2027-05-01 06:00:00',
            'ends_at' => '2027-05-01 07:00:00', 'status' => 2,
        ]);
        DB::table('activity_class_trainers')->insert(['class_id' => $id, 'employee_id' => $employees[0]]);
        $before = DB::table('activity_classes')->where('id', $id)->first();
        $context = app(ClassMutationContext::class);
        $this->invalidCandidate(fn () => $context->lockOwner($group));

        DB::transaction(function () use ($context, $group, $identity, $id): void {
            app(IdentityMutex::class)->lock();
            $connection = DB::connection();
            $connection->enableQueryLog();
            $offset = count($connection->getQueryLog());
            try {
                $owner = $context->lockOwner($group);
                $this->assertSame($group, (int) $owner->id);
                $this->assertSame($id, $context->replayLocked($owner, $identity));
                $queries = array_slice($connection->getQueryLog(), $offset);
                $this->assertCount(5, $queries);
                $sql = array_map(static fn (array $query): string => strtolower(str_replace(chr(96), '', $query['query'])), $queries);
                $this->assertStringContainsString('from activity_groups', $sql[0]);
                $this->assertStringNotContainsString('for update', $sql[0]);
                $this->assertStringContainsString('from activities', $sql[1]);
                $this->assertStringContainsString('for update', $sql[1]);
                $this->assertStringContainsString('from activity_groups', $sql[2]);
                $this->assertStringContainsString('for update', $sql[2]);
                $this->assertStringContainsString('from activity_classes', $sql[3]);
                $this->assertStringNotContainsString('for update', $sql[3]);
                $this->assertStringContainsString('from activity_classes', $sql[4]);
                $this->assertStringContainsString('for update', $sql[4]);
                foreach ($sql as $statement) {
                    $this->assertStringStartsWith('select ', $statement);
                    foreach (['employees', 'employment_contracts', 'activity_class_trainers', 'activity_group_trainers', 'activity_group_schedules'] as $table) {
                        $this->assertStringNotContainsString($table, $statement);
                    }
                }
                $offset = count($connection->getQueryLog());
                $this->assertNull($context->replayLocked($owner, array_replace($identity, ['occurrenceWeek' => '2027-01-10'])));
                $queries = array_slice($connection->getQueryLog(), $offset);
                $this->assertCount(1, $queries);
                $this->assertStringNotContainsString('for update', strtolower($queries[0]['query']));

                $offset = count($connection->getQueryLog());
                $this->invalidCandidate(fn () => $context->replayLocked($owner, array_replace($identity, ['groupId' => $group + 1])));
                $this->assertCount($offset, $connection->getQueryLog());
            } finally {
                $connection->disableQueryLog();
                $connection->flushQueryLog();
            }
        }, 1);
        $this->assertEquals($before, DB::table('activity_classes')->where('id', $id)->first());
        $this->assertSame(1, DB::table('activity_classes')->count());
        $this->assertSame(1, DB::table('activity_class_trainers')->count());

        DB::transaction(function () use ($context): void {
            app(IdentityMutex::class)->lock();
            try {
                $context->lockOwner(PHP_INT_MAX);
                $this->fail('Missing group owner accepted.');
            } catch (HttpExceptionInterface $failure) {
                $this->assertSame(404, $failure->getStatusCode());
            }
        }, 1);
        $this->assertSame(0, DB::transactionLevel());
    }

    private function invalidCandidate(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Invalid class occurrence or insertion accepted.');
        } catch (LogicException $failure) {
            $this->assertNotSame('', $failure->getMessage());
        }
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

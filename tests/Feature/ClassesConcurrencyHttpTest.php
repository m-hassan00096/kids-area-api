<?php

namespace Tests\Feature;

use App\Support\ApiResponse;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Activities\Support\GroupCalendar;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;

final class ClassesConcurrencyHttpTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures, AuthenticationRaceHarness;

    private const URL = '/api/v1/activity-classes';

    public function test_same_identity_single_and_sync_races_in_both_acquisition_orders(): void
    {
        [$a, $b, $actor, $clock] = $this->clients();
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $parent = (int) $this->activityFixture('Synthetic class race parent', ['supports_subscription' => true, 'monthly_price' => '100.00'])->id;
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic class race job']);
        $cases = [
            ['single', 'single', false],
            ['single', 'single', true],
            ['single', 'sync', false],
            ['sync', 'single', true],
            ['sync', 'sync', false],
            ['sync', 'sync', true],
        ];
        foreach ($cases as $number => [$firstOperation, $secondOperation, $reverse]) {
            $owner = $this->owner($parent, $job, $actor, $start, 'same-'.($number + 1));
            [$firstBrowser, $secondBrowser] = $reverse ? [$b, $a] : [$a, $b];
            $before = $this->snapshot();
            $firstCreated = $firstOperation === 'single' ? 1 : 2;
            $secondCreated = $secondOperation === 'sync' ? 2 - $firstCreated : 0;
            [$one, $two] = $this->race(
                $firstBrowser->prepare('POST', ...$this->requestFor($firstOperation, $owner, true)),
                $secondBrowser->prepare('POST', ...$this->requestFor($secondOperation, $owner, false)),
                'manager',
                'Class same-owner '.$number.' '.$firstOperation.'/'.$secondOperation,
                function () use ($before, $owner): void {
                    // The first transaction already inserted class rows and
                    // is paused immediately before its trainer-link INSERT.
                    // A third independent connection cannot see partial facts.
                    $this->assertSame($before, $this->snapshot());
                    foreach ($owner['trainers'] as $trainer) {
                        $this->assertEmployeeLocked($trainer);
                    }
                },
            );
            $total = $firstCreated + $secondCreated;
            $id = $this->assertOwnerFacts($owner, $clock, $total);
            $this->assertResult($one, $firstOperation, $owner, $id, 0, $firstCreated);
            $this->assertResult($two, $secondOperation, $owner, $id, $firstCreated, $secondCreated);
            $this->assertPreserved($before, $this->snapshot(), $total, $total * 2);
            $this->recordRace('same-'.($number + 1), $firstOperation, $secondOperation, $one, $two);

            // A subsequent explicit retry must converge by identity, with
            // no INSERT/UPDATE/DELETE, and retain every existing timestamp.
            $after = $this->snapshot();
            $replay = $secondBrowser->request('POST', self::URL, $this->fields($owner));
            $this->assertResult($replay, 'single', $owner, $id, $total, 0);
            $this->assertSame($after, $this->snapshot());
            if ($total === 2) {
                $sync = $firstBrowser->request('POST', $this->syncPath($owner));
                $this->assertResult($sync, 'sync', $owner, $id, 2, 0);
                $this->assertSame($after, $this->snapshot());
            }
        }
        // Two single/single cases create one each, the four other cases two.
        $this->assertSame(10, DB::table('activity_classes')->count());
        $this->assertSame(20, DB::table('activity_class_trainers')->count());
    }

    public function test_disjoint_groups_still_serialize_on_manager_and_preserve_unrelated_facts(): void
    {
        [$a, $b, $actor, $clock] = $this->clients();
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $parent = (int) $this->activityFixture('Synthetic separate class race parent', ['supports_subscription' => true, 'monthly_price' => '100.00'])->id;
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic separate class race job']);
        $unrelated = $this->owner($parent, $job, $actor, $start, 'unrelated');
        $created = $a->request('POST', $this->syncPath($unrelated));
        $unrelatedId = $this->assertOwnerFacts($unrelated, $clock, 2);
        $this->assertResult($created, 'sync', $unrelated, $unrelatedId, 0, 2);

        foreach ([false, true] as $reverse) {
            $suffix = $reverse ? 'reverse' : 'forward';
            $single = $this->owner($parent, $job, $actor, $start, $suffix.'-single');
            $sync = $this->owner($parent, $job, $actor, $start, $suffix.'-sync');
            $firstOwner = $reverse ? $sync : $single;
            $secondOwner = $reverse ? $single : $sync;
            $firstOperation = $reverse ? 'sync' : 'single';
            $secondOperation = $reverse ? 'single' : 'sync';
            $firstCount = $reverse ? 2 : 1;
            $secondCount = $reverse ? 1 : 2;
            $before = $this->snapshot();

            [$one, $two] = $this->race(
                ($reverse ? $b : $a)->prepare('POST', ...$this->requestFor($firstOperation, $firstOwner, true)),
                ($reverse ? $a : $b)->prepare('POST', ...$this->requestFor($secondOperation, $secondOwner, false)),
                'manager',
                'Class separate groups '.$suffix,
                function () use ($before, $firstOwner, $secondOwner): void {
                    $this->assertSame($before, $this->snapshot());
                    foreach ($firstOwner['trainers'] as $trainer) {
                        $this->assertEmployeeLocked($trainer);
                    }
                    // Disjoint Employees are not unnecessarily X-locked by
                    // the first request despite global Manager serialization.
                    foreach ($secondOwner['trainers'] as $trainer) {
                        $this->assertEmployeeAvailable($trainer);
                    }
                },
            );
            $firstId = $this->assertOwnerFacts($firstOwner, $clock, $firstCount);
            $secondId = $this->assertOwnerFacts($secondOwner, $clock, $secondCount);
            $this->assertNotSame($firstId, $secondId);
            $this->assertResult($one, $firstOperation, $firstOwner, $firstId, 0, $firstCount);
            $this->assertResult($two, $secondOperation, $secondOwner, $secondId, 0, $secondCount);
            $this->assertPreserved($before, $this->snapshot(), 3, 6);
            $this->assertSame($unrelatedId, $this->assertOwnerFacts($unrelated, $clock, 2));
            $this->recordRace('separate-'.$suffix, $firstOperation, $secondOperation, $one, $two);
        }
        $this->assertSame(8, DB::table('activity_classes')->count());
        $this->assertSame(16, DB::table('activity_class_trainers')->count());
    }

    public function test_class_writes_race_with_group_revision_deletion_and_catalogue_guard(): void
    {
        [$a, $b, $actor, $clock] = $this->clients();
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic class group owner race job']);
        foreach (['single', 'sync'] as $operation) {
            foreach (['edit', 'delete', 'history', 'catalogue'] as $change) {
                foreach ([true, false] as $ownerFirst) {
                    $case = $operation.'-'.$change.'-'.($ownerFirst ? 'owner-first' : 'class-first');
                    $parent = (int) $this->activityFixture('Synthetic '.$case, ['supports_subscription' => true, 'monthly_price' => '100.00'])->id;
                    $owner = $this->owner($parent, $job, $actor, $start, $case);
                    if ($change === 'history') {
                        // A retained exceptional fact protects the group even
                        // though the ordinary future occurrences are missing.
                        $past = GroupCalendar::addDays($clock->today(), -2);
                        $history = DB::table('activity_classes')->insertGetId([
                            'group_id' => $owner['group'], 'is_exceptional' => true, 'status' => 1,
                            'starts_at' => $past.' 06:00:00', 'ends_at' => $past.' 07:00:00',
                        ]);
                        DB::table('activity_class_trainers')->insert(['class_id' => $history, 'employee_id' => $owner['trainers'][0]]);
                    }
                    $before = $this->snapshot();
                    $path = '/api/v1/activity-groups/'.$owner['group'];
                    $method = $change === 'edit' ? 'PUT' : 'DELETE';
                    if ($change === 'catalogue') {
                        $path = '/api/v1/activities/'.$parent;
                    }
                    $body = $change === 'edit' ? [
                        'name' => 'Synthetic revised '.$case, 'capacity' => 10,
                        'startDate' => $owner['start'], 'endDate' => $owner['end'],
                        'effectiveFrom' => $owner['start'], 'isActive' => false,
                        'trainerIds' => $owner['trainers'],
                        'schedules' => [['slotKey' => $owner['slot'], 'dayOfWeek' => 0, 'startTime' => '11:00', 'endTime' => '12:00']],
                    ] : null;
                    // A guarded deletion may reject before DML, so hold
                    // after Manager acquisition for owner-first refusal cases.
                    $ownerMode = $change === 'edit' ? 'groups-hold-class-insert' : 'classes-owner-after-manager';
                    [$one, $two] = $this->race(
                        $ownerFirst
                            ? $a->prepare($method, $path, $body, $this->barrier($ownerMode, 'first'))
                            : $a->prepare('POST', ...$this->requestFor($operation, $owner, true)),
                        $ownerFirst
                            ? $b->prepare('POST', ...$this->requestFor($operation, $owner, false))
                            : $b->prepare($method, $path, $body, $this->barrier('observe', 'second')),
                        'manager',
                        $case,
                        function () use ($before, $owner, $ownerFirst, $change): void {
                            $this->assertManagerLocked();
                            $this->assertSame($before, $this->snapshot());
                            if (! $ownerFirst || $change === 'edit') {
                                foreach ($owner['trainers'] as $trainer) {
                                    $this->assertEmployeeLocked($trainer);
                                }
                            }
                        },
                    );
                    [$ownerResponse, $classResponse] = $ownerFirst ? [$one, $two] : [$two, $one];
                    $created = $operation === 'single' ? 1 : 2;
                    if ($change === 'edit') {
                        $this->assertSame(200, $ownerResponse->status, $ownerResponse->body);
                        $this->assertSame('committed', $ownerResponse->header('X-Test-Activity-Outcome'));
                        $schedule = DB::table('activity_group_schedules')->where('group_id', $owner['group'])->sole();
                        $this->assertSame($owner['slot'], $schedule->slot_key);
                        $this->assertSame('11:00:00', $schedule->start_time);
                        $this->assertSame('12:00:00', $schedule->end_time);
                        $current = array_replace($owner, ['schedule' => (int) $schedule->id]);
                        $id = $this->assertOwnerFacts($current, $clock, 2, '11:00', '12:00');
                        $this->assertResult($classResponse, $operation, $owner, $id, $ownerFirst ? 2 : 0, $ownerFirst ? 0 : $created);
                        // F02 may change this owner's facts, not another
                        // owner, a contract, Employee or parent activity.
                        $this->assertSame($this->outsideGroup($before, $owner['group']), $this->outsideGroup($this->snapshot(), $owner['group']));
                        $after = $this->snapshot();
                        $this->assertResult($b->request('POST', $this->syncPath($owner)), 'sync', $owner, $id, 2, 0);
                        $this->assertSame($after, $this->snapshot());
                    } elseif ($change === 'delete') {
                        $this->assertSame(200, $ownerResponse->status, $ownerResponse->body);
                        $this->assertSame('committed', $ownerResponse->header('X-Test-Activity-Outcome'));
                        if ($ownerFirst) {
                            $this->assertSame(404, $classResponse->status, $classResponse->body);
                            $this->assertSame('rolled_back', $classResponse->header('X-Test-Activity-Outcome'));
                            $this->assertSame('0', $classResponse->header('X-Test-Group-Writes'));
                        } else {
                            $id = $operation === 'single' ? $classResponse->json()['data']['id'] : 0;
                            if ($operation === 'single') {
                                $this->assertIsInt($id);
                                $this->assertGreaterThan(0, $id);
                                $this->assertFalse(DB::table('activity_classes')->where('id', $id)->exists());
                            }
                            $this->assertResult($classResponse, $operation, $owner, $id, 0, $created);
                        }
                        // A valid F02 delete can dispose of matching future
                        // ordinary classes. It must not leave orphan links.
                        $this->assertSame($this->outsideGroup($before, $owner['group']), $this->snapshot());
                    } else {
                        $this->ownerConflict($ownerResponse, $change === 'history' ? 'GROUP_HAS_DEPENDENCIES' : 'ACTIVITY_IN_USE', 'Activity');
                        $id = $this->assertOwnerFacts($owner, $clock, $created, ordinaryOnly: $change === 'history');
                        $this->assertResult($classResponse, $operation, $owner, $id, 0, $created);
                        $this->assertPreserved($before, $this->snapshot(), $created, 2 * $created);
                    }
                    $this->recordCrossOwner($case, $one, $two);
                }
            }
        }
    }

    public function test_class_writes_race_with_employee_and_contract_lifecycle_guards(): void
    {
        [$a, $b, $actor, $clock] = $this->clients();
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $parent = (int) $this->activityFixture('Synthetic class employee race parent', ['supports_subscription' => true, 'monthly_price' => '100.00'])->id;
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic class employee race job']);
        foreach (['single', 'sync'] as $operation) {
            foreach (['stop', 'mode', 'terminate', 'shorten', 'notes'] as $change) {
                foreach ([true, false] as $ownerFirst) {
                    $case = $operation.'-'.$change.'-'.($ownerFirst ? 'owner-first' : 'class-first');
                    $owner = $this->owner($parent, $job, $actor, $start, $case);
                    $trainer = $owner['trainers'][0];
                    $employee = DB::table('employees')->where('id', $trainer)->sole();
                    $contract = DB::table('employment_contracts')->where('employee_id', $trainer)->sole();
                    $path = '/api/v1/employees/'.$trainer;
                    $method = 'PUT';
                    $mode = 'classes-owner-after-manager';
                    if (in_array($change, ['stop', 'mode'], true)) {
                        $body = [
                            'name' => $employee->name, 'jobId' => (int) $employee->job_id,
                            'attendanceType' => $change === 'mode' ? 1 : 2, 'isActive' => $change === 'stop' ? 0 : 1,
                        ];
                    } else {
                        $path .= '/contracts/'.$contract->id;
                        $mode = 'employees-real-contract-hold-update';
                        if ($change === 'terminate') {
                            // Termination requires an active (not upcoming)
                            // contract. Shortening below the first class loses
                            // coverage already protected by the template.
                            DB::table('employment_contracts')->where('id', $contract->id)->update(['start_date' => GroupCalendar::addDays($clock->today(), -14)]);
                            $method = 'POST';
                            $path .= '/terminate';
                            $body = ['endDate' => GroupCalendar::addDays($start, -1), 'reason' => 'Synthetic prospective termination', 'version' => 1];
                        } elseif ($change === 'shorten') {
                            // Upcoming full terms update would uncover the
                            // second occurrence, even for a single first POST.
                            $body = [
                                'compensationType' => 1, 'monthlySalary' => '100.00', 'classRate' => null,
                                'startDate' => $start, 'endDate' => $start, 'notes' => null, 'version' => 1,
                            ];
                        } else {
                            $body = ['notes' => 'Synthetic safe note edit', 'version' => 1];
                        }
                    }
                    $before = $this->snapshot();
                    [$one, $two] = $this->race(
                        $ownerFirst
                            ? $a->prepare($method, $path, $body, $this->barrier($mode, 'first'))
                            : $a->prepare('POST', ...$this->requestFor($operation, $owner, true)),
                        $ownerFirst
                            ? $b->prepare('POST', ...$this->requestFor($operation, $owner, false))
                            : $b->prepare($method, $path, $body, $this->barrier('observe', 'second')),
                        'manager',
                        $case,
                        function () use ($before, $owner, $ownerFirst, $mode, $trainer): void {
                            $this->assertManagerLocked();
                            $this->assertSame($before, $this->snapshot());
                            if (! $ownerFirst) {
                                foreach ($owner['trainers'] as $id) {
                                    $this->assertEmployeeLocked($id);
                                }
                            } elseif ($mode !== 'classes-owner-after-manager') {
                                $this->assertEmployeeLocked($trainer);
                            }
                        },
                    );
                    [$ownerResponse, $classResponse] = $ownerFirst ? [$one, $two] : [$two, $one];
                    $created = $operation === 'single' ? 1 : 2;
                    $id = $this->assertOwnerFacts($owner, $clock, $created);
                    $this->assertResult($classResponse, $operation, $owner, $id, 0, $created);
                    $after = $this->snapshot();
                    if ($change === 'notes') {
                        $this->assertSame(200, $ownerResponse->status, $ownerResponse->body);
                        $this->assertSame('committed', $ownerResponse->header('X-Test-Employees-Outcome'));
                        $old = $before['employment_contracts'][$contract->id];
                        $new = $after['employment_contracts'][$contract->id];
                        $this->assertSame('Synthetic safe note edit', $new['notes']);
                        $this->assertSame((int) $old['version'] + 1, (int) $new['version']);
                        $excluded = array_flip(['notes', 'version', 'updated_at', 'updated_by_user_id']);
                        $this->assertSame(array_diff_key($old, $excluded), array_diff_key($new, $excluded));
                        $before['employment_contracts'][$contract->id] = $new;
                    } else {
                        // Recurring configuration is already protected before
                        // class materialization, in both acquisition orders.
                        $this->ownerConflict($ownerResponse, 'TRAINER_HAS_FUTURE_ASSIGNMENTS', 'Employees');
                    }
                    $this->assertPreserved($before, $after, $created, 2 * $created);
                    $this->recordCrossOwner($case, $one, $two);
                }
            }
        }
    }

    public function test_native_class_routes_reject_synthetic_midnight_crossing_at_employee_lock_and_explicit_retry_converges(): void
    {
        $actor = $this->user('Classes.Native.Midnight');
        $browser = $this->browser($this->server(), false);
        $zone = new DateTimeZone(config('app.business_timezone'));
        $boundary = (new DateTimeImmutable('@'.intdiv($browser->timeMs, 1000)))->setTimezone($zone)->modify('+3 days')->setTime(0, 0);
        $browser->timeMs = ($boundary->getTimestamp() - 1) * 1000;
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($browser->timeMs, 1000)), config('app.business_timezone'));
        $afterClock = GroupCalendar::at(new DateTimeImmutable('@'.(intdiv($browser->timeMs, 1000) + 2)), config('app.business_timezone'));
        $this->assertNotSame($clock->today(), $afterClock->today());
        $this->assertSame(204, $browser->handshake()->status);
        $this->assertSame(200, $browser->login($actor->username)->status);
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $parent = (int) $this->activityFixture('Synthetic native midnight parent', ['supports_subscription' => true, 'monthly_price' => '100.00'])->id;
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic midnight job']);
        foreach (['single', 'sync'] as $operation) {
            $owner = $this->owner($parent, $job, (int) $actor->id, $start, 'midnight-'.$operation);
            $path = $operation === 'single' ? self::URL : $this->syncPath($owner);
            $fields = $operation === 'single' ? $this->fields($owner) : null;
            $before = $this->snapshot();
            // Deterministic clock injection at a native SQL boundary, not
            // evidence of an actual wall-clock overnight or independent race.
            $response = $browser->request('POST', $path, $fields, ['headers' => [
                'X-Identity-Test-Mode' => 'classes-cross-midnight', 'X-Identity-Test-Inspect' => '1',
            ]]);
            $this->assertSame(503, $response->status, $response->body);
            $this->assertSame('1', $response->header('X-Test-Classes-Clock-Shift'));
            $this->assertSame('rolled_back', $response->header('X-Test-Activity-Outcome'));
            $this->assertSame('0', $response->header('X-Test-Group-Writes'));
            $this->assertSame($before, $this->snapshot());
            $this->assertSame(['success', 'message', 'errors'], array_keys($response->json()));
            $this->assertFalse($response->json()['success']);
            $this->assertSame(ApiResponse::text('api.errors.unavailable'), $response->json()['message']);
            $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');

            // Explicit retry in a stable new local day, never internal retry.
            $browser->timeMs += 2000;
            $stable = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($browser->timeMs, 1000)), config('app.business_timezone'));
            $retry = $browser->request('POST', $path, $fields);
            $created = $operation === 'single' ? 1 : 2;
            $id = $this->assertOwnerFacts($owner, $stable, $created);
            $this->assertResult($retry, $operation, $owner, $id, 0, $created);
            $this->assertPreserved($before, $this->snapshot(), $created, 2 * $created);
            // The next guarded case uses the same original pre-midnight
            // synthetic timestamp; reauthenticate in a fresh native session.
            if ($operation === 'single') {
                $browser = $this->browser($this->server(), false);
                $browser->timeMs = ($boundary->getTimestamp() - 1) * 1000;
                $this->assertSame(204, $browser->handshake()->status);
                $this->assertSame(200, $browser->login($actor->username)->status);
            }
        }
    }

    private function barrier(string $mode, string $name): array
    {
        return ['headers' => ['X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Barrier' => $name, 'X-Identity-Test-Inspect' => '1']];
    }

    private function ownerConflict(AuthenticationHttpResponse $response, string $code, string $owner): void
    {
        $this->assertSame(409, $response->status, $response->body);
        $this->assertFalse($response->json()['success']);
        $this->assertSame($code, $response->json()['errors']['code']);
        $this->assertSame('rolled_back', $response->header('X-Test-'.$owner.'-Outcome'));
    }

    private function outsideGroup(array $state, int $group): array
    {
        $removed = [];
        foreach ($state['activity_classes'] as $id => $row) {
            if ((int) $row['group_id'] === $group) {
                $removed[$id] = true;
                unset($state['activity_classes'][$id]);
            }
        }
        foreach ($state['activity_class_trainers'] as $id => $row) {
            if (isset($removed[$row['class_id']])) {
                unset($state['activity_class_trainers'][$id]);
            }
        }
        foreach (['activity_group_schedules', 'activity_group_trainers'] as $table) {
            $state[$table] = array_filter($state[$table], static fn ($row): bool => (int) $row['group_id'] !== $group);
        }
        unset($state['activity_groups'][$group]);

        return $state;
    }

    private function recordCrossOwner(string $case, AuthenticationHttpResponse $one, AuthenticationHttpResponse $two): void
    {
        $prefix = $this->barrierDir.DIRECTORY_SEPARATOR;
        $firstId = (int) json_decode(file_get_contents($prefix.'first.ready'), true, flags: JSON_THROW_ON_ERROR)['connection_id'];
        $secondId = (int) json_decode(file_get_contents($prefix.'second.ready'), true, flags: JSON_THROW_ON_ERROR)['connection_id'];
        fwrite(STDOUT, sprintf("\nKIDS_CLASSES_OWNER_RACE case=%s first_connection=%d second_connection=%d waited=manager statuses=%d,%d\n", $case, $firstId, $secondId, $one->status, $two->status));
    }

    private function clients(): array
    {
        $actor = $this->user('Classes.Race.First');
        $other = $this->user('Classes.Race.Second');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($actor->username)->status);
        $this->assertSame(200, $b->login($other->username)->status);
        $this->assertSame($a->timeMs, $b->timeMs);
        $this->assertNotSame($a->sessionId(), $b->sessionId());

        return [$a, $b, (int) $actor->id, GroupCalendar::at(new DateTimeImmutable('@'.intdiv($a->timeMs, 1000)), config('app.business_timezone'))];
    }

    private function owner(int $parent, int $job, int $actor, string $start, string $label): array
    {
        $end = GroupCalendar::addDays($start, 7);
        $group = (int) DB::table('activity_groups')->insertGetId([
            'activity_id' => $parent, 'name' => 'Synthetic class race '.$label,
            'start_date' => $start, 'end_date' => $end, 'is_active' => false,
        ]);
        $trainers = [];
        foreach ([1, 2] as $type) {
            $id = (int) DB::table('employees')->insertGetId([
                'job_id' => $job, 'name' => 'Synthetic '.$label.' trainer '.$type, 'attendance_type' => 2, 'is_active' => true,
            ]);
            DB::table('employment_contracts')->insert([
                'employee_id' => $id, 'compensation_type' => $type,
                'monthly_salary' => $type === 1 ? '100.00' : null,
                'class_rate' => $type === 2 ? '10.00' : null,
                'start_date' => $start, 'created_by_user_id' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('activity_group_trainers')->insert(['group_id' => $group, 'employee_id' => $id, 'effective_from' => $start]);
            $trainers[] = $id;
        }
        sort($trainers, SORT_NUMERIC);
        $slot = (string) Str::uuid();
        $schedule = (int) DB::table('activity_group_schedules')->insertGetId([
            'group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 0,
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'effective_from' => $start,
        ]);

        return compact('group', 'schedule', 'slot', 'start', 'end', 'trainers');
    }

    private function fields(array $owner): array
    {
        return ['groupId' => $owner['group'], 'slotKey' => $owner['slot'], 'occurrenceWeek' => $owner['start']];
    }

    private function syncPath(array $owner): string
    {
        return '/api/v1/activity-groups/'.$owner['group'].'/synchronize';
    }

    private function requestFor(string $operation, array $owner, bool $first): array
    {
        return [
            $operation === 'single' ? self::URL : $this->syncPath($owner),
            $operation === 'single' ? $this->fields($owner) : null,
            ['headers' => [
                'X-Identity-Test-Mode' => $first ? 'classes-hold-link-insert' : 'observe',
                'X-Identity-Test-Barrier' => $first ? 'first' : 'second',
                'X-Identity-Test-Inspect' => '1',
            ]],
        ];
    }

    private function assertResult(AuthenticationHttpResponse $response, string $operation, array $owner, int $id, int $existing, int $created): void
    {
        $status = $operation === 'single' && $created === 1 ? 201 : 200;
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('committed', $response->header('X-Test-Activity-Outcome'));
        $json = $response->json();
        $this->assertSame(['success', 'message', 'data'], array_keys($json));
        $this->assertTrue($json['success']);
        if ($operation === 'single') {
            $this->assertSame(['id' => $id, 'created' => $created === 1], $json['data']);
            $this->assertSame(ApiResponse::text($created === 1 ? 'activities.class_created' : 'activities.class_already_materialized'), $json['message']);
        } else {
            $this->assertSame([
                'groupId' => $owner['group'], 'dateFrom' => $owner['start'], 'dateTo' => $owner['end'],
                'expectedCount' => 2, 'existingCount' => $existing, 'createdCount' => $created,
            ], $json['data']);
            $this->assertSame(ApiResponse::text('activities.classes_synchronized'), $json['message']);
        }
        $queries = $created === 0 ? '0' : '1';
        $this->assertSame($queries, $response->header('X-Test-Class-Writes'));
        $this->assertSame($queries, $response->header('X-Test-Class-Trainer-Writes'));
        $this->assertSame($created === 0 ? '0' : '2', $response->header('X-Test-Group-Writes'));
        $this->assertSame('0', $response->header('X-Test-Activity-Writes'));
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
        $this->assertNotNull($response->header('X-Request-ID'));
    }

    private function assertOwnerFacts(array $owner, GroupCalendar $clock, int $count, string $startTime = '09:00', string $endTime = '10:00', bool $ordinaryOnly = false): int
    {
        $rows = DB::table('activity_classes')->where('group_id', $owner['group'])
            ->when($ordinaryOnly, fn ($query) => $query->where('is_exceptional', false))->orderBy('occurrence_week')->get();
        $this->assertCount($count, $rows);
        $this->assertSame(array_slice([$owner['start'], $owner['end']], 0, $count), $rows->pluck('occurrence_week')->all());
        foreach ($rows as $row) {
            $this->assertSame($owner['schedule'], (int) $row->schedule_id);
            $this->assertSame($owner['slot'], $row->slot_key);
            $this->assertSame(0, (int) $row->status);
            $this->assertSame(0, (int) $row->is_exceptional);
            $interval = $clock->interval($row->occurrence_week, $startTime, $endTime);
            $this->assertSame($interval['startsAt']->format('Y-m-d H:i:s'), $row->starts_at);
            $this->assertSame($interval['endsAt']->format('Y-m-d H:i:s'), $row->ends_at);
            $links = DB::table('activity_class_trainers')->where('class_id', $row->id)->orderBy('employee_id')->get();
            $this->assertSame($owner['trainers'], $links->pluck('employee_id')->map(static fn ($id) => (int) $id)->all());
            $this->assertNotNull($row->created_at);
            $this->assertSame($row->created_at, $row->updated_at);
            foreach ($links as $link) {
                $this->assertSame($row->created_at, $link->created_at);
                $this->assertSame($link->created_at, $link->updated_at);
            }
        }

        return (int) $rows->first()->id;
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['activities', 'activity_groups', 'activity_group_schedules', 'activity_group_trainers', 'activity_classes', 'activity_class_trainers', 'employees', 'employment_contracts'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->keyBy('id')->map(static fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    private function assertPreserved(array $before, array $after, int $classes, int $links): void
    {
        foreach ($before as $table => $rows) {
            if (in_array($table, ['activity_classes', 'activity_class_trainers'], true)) {
                $this->assertSame($rows, array_intersect_key($after[$table], $rows), $table);
                $this->assertCount($table === 'activity_classes' ? $classes : $links, array_diff_key($after[$table], $rows), $table);
            } else {
                $this->assertSame($rows, $after[$table], $table);
            }
        }
    }

    private function assertManagerLocked(): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $manager = (int) DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->sole()->id;
        $this->assertGreaterThan(0, $manager);
        try {
            DB::transaction(fn () => DB::selectOne('SELECT id FROM roles WHERE id = ? FOR UPDATE NOWAIT', [$manager]), 1);
            $this->fail('Manager lock was not acquired before releasing the first barrier.');
        } catch (QueryException $exception) {
            $this->assertSame(3572, (int) ($exception->errorInfo[1] ?? 0));
        }
        $this->assertSame(0, DB::transactionLevel());
    }

    private function assertEmployeeLocked(int $employee): void
    {
        $this->assertSame(0, DB::transactionLevel());
        try {
            DB::transaction(fn () => DB::selectOne('SELECT id FROM employees WHERE id = ? FOR UPDATE NOWAIT', [$employee]), 1);
            $this->fail('Relevant Employee was not locked.');
        } catch (QueryException $exception) {
            $this->assertSame(3572, (int) ($exception->errorInfo[1] ?? 0));
        }
        $this->assertSame(0, DB::transactionLevel());
    }

    private function assertEmployeeAvailable(int $employee): void
    {
        $this->assertSame(0, DB::transactionLevel());
        $row = DB::transaction(fn () => DB::selectOne('SELECT id FROM employees WHERE id = ? FOR UPDATE NOWAIT', [$employee]), 1);
        $this->assertSame($employee, (int) $row->id);
        $this->assertSame(0, DB::transactionLevel());
    }

    private function recordRace(string $case, string $first, string $second, AuthenticationHttpResponse $one, AuthenticationHttpResponse $two): void
    {
        // Safe evidence: synthetic case/connection IDs and response status,
        // never private facts, SQL bindings, identities or session tokens.
        $prefix = $this->barrierDir.DIRECTORY_SEPARATOR;
        $firstId = (int) json_decode(file_get_contents($prefix.'first.ready'), true, flags: JSON_THROW_ON_ERROR)['connection_id'];
        $secondId = (int) json_decode(file_get_contents($prefix.'second.ready'), true, flags: JSON_THROW_ON_ERROR)['connection_id'];
        fwrite(STDOUT, sprintf("\nKIDS_CLASSES_RACE case=%s first=%s second=%s first_connection=%d second_connection=%d barrier=before_link_insert waited=manager statuses=%d,%d\n", $case, $first, $second, $firstId, $secondId, $one->status, $two->status));
    }
}

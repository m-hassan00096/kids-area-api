<?php

namespace Tests\Feature;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\GroupCalendar;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;

class GroupsConcurrencyHttpTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures, AuthenticationRaceHarness;

    private const URL = '/api/v1/activity-groups';

    public function test_concurrent_create_rechecks_trainer_overlap_and_parent_scoped_unique_name(): void
    {
        [$first, $second, $actor] = $this->clients();
        $start = $this->futureSunday();
        foreach (['overlap', 'duplicate'] as $case) {
            $trainer = $this->trainer($actor, $case, $start);
            $parent = $this->parent('Race '.$case);
            $otherParent = $case === 'overlap' ? $this->parent('Other race parent') : $parent;
            $a = $this->groupFields($parent, $trainer, $start, 'First '.$case);
            $b = $this->groupFields($otherParent, $trainer, $start, $case === 'duplicate' ? $a['name'] : 'Second '.$case);
            if ($case === 'duplicate') {
                // Nonoverlapping time isolates the parent/name invariant.
                $b['schedules'][0]['startTime'] = '11:00';
                $b['schedules'][0]['endTime'] = '12:00';
            }

            [$one, $two] = $this->race(
                $first->prepare('POST', self::URL, $a, $this->barrier('groups-hold-class-insert', 'first')),
                $second->prepare('POST', self::URL, $b, $this->barrier('observe', 'second')),
                'manager',
                'Groups create/create '.$case,
                fn () => $this->assertEmployeeLocked($trainer),
            );
            $this->committed($one, 201);
            $this->conflict($two, $case === 'overlap' ? 'TRAINER_SCHEDULE_CONFLICT' : 'GROUP_NAME_ALREADY_EXISTS');
            $this->assertSame('rolled_back', $two->header('X-Test-Activity-Outcome'));
            $this->assertSame('0', $two->header('X-Test-Group-Writes'));
            $group = DB::table('activity_groups')->where('activity_id', $parent)->where('name', $a['name'])->sole();
            $this->assertGroupFacts((int) $group->id, $trainer, $start, '09:00', '10:00');
            if ($case === 'overlap') {
                $this->assertSame(0, DB::table('activity_groups')->where('activity_id', $otherParent)->count());
            } else {
                $this->assertSame(1, DB::table('activity_groups')->where('activity_id', $parent)->count());
            }
        }
        $this->assertSame(2, DB::table('activity_groups')->count());
        $this->assertSame(4, DB::table('activity_classes')->count());
        $this->assertSame(4, DB::table('activity_class_trainers')->count());
        $this->assertNoOrphans();
    }

    public function test_concurrent_group_revisions_keep_class_ids_and_last_valid_configuration(): void
    {
        [$first, $second, $actor] = $this->clients();
        $start = $this->futureSunday();
        $trainer = $this->trainer($actor, 'Update race', $start);
        $fields = $this->groupFields($this->parent('Update race parent'), $trainer, $start, 'Concurrent revision');
        $this->committed($first->request('POST', self::URL, $fields), 201);
        $id = (int) DB::table('activity_groups')->sole()->id;
        $ids = $this->classIds($id);
        $key = DB::table('activity_group_schedules')->where('group_id', $id)->sole()->slot_key;
        $a = $this->updateFields($fields, $key, '11:00', '12:00');
        $b = $this->updateFields($fields, $key, '13:00', '14:00');
        $path = self::URL.'/'.$id;

        [$one, $two] = $this->race(
            $first->prepare('PUT', $path, $a, $this->barrier('groups-hold-class-update', 'first')),
            $second->prepare('PUT', $path, $b, $this->barrier('observe', 'second')),
            'manager',
            'Groups concurrent full replacement',
            fn () => $this->assertEmployeeLocked($trainer),
        );
        $this->committed($one, 200);
        $this->committed($two, 200);
        $this->assertSame($ids, $this->classIds($id));
        $this->assertGroupFacts($id, $trainer, $start, '13:00', '14:00');
        $this->assertSame($key, DB::table('activity_group_schedules')->where('group_id', $id)->sole()->slot_key);
        $before = $this->snapshot($id);
        $this->committed($second->request('PUT', $path, $b), 200);
        $this->assertSame($before, $this->snapshot($id));
        $this->assertNoOrphans();
    }

    public function test_group_delete_update_and_parent_delete_create_serialize_in_both_orderings(): void
    {
        [$first, $second, $actor] = $this->clients();
        $start = $this->futureSunday();
        foreach ([true, false] as $deleteFirst) {
            $suffix = $deleteFirst ? 'delete first' : 'update first';
            $trainer = $this->trainer($actor, $suffix, $start);
            $parent = $this->parent('Group race '.$suffix);
            $fields = $this->groupFields($parent, $trainer, $start, 'Target '.$suffix);
            $this->committed($first->request('POST', self::URL, $fields), 201);
            $id = (int) DB::table('activity_groups')->where('activity_id', $parent)->sole()->id;
            $key = DB::table('activity_group_schedules')->where('group_id', $id)->sole()->slot_key;
            $path = self::URL.'/'.$id;
            $update = $this->updateFields($fields, $key, '11:00', '12:00');

            [$one, $two] = $this->race(
                $deleteFirst
                    ? $first->prepare('DELETE', $path, null, $this->barrier('groups-hold-class-delete', 'first'))
                    : $first->prepare('PUT', $path, $update, $this->barrier('groups-hold-class-update', 'first')),
                $deleteFirst
                    ? $second->prepare('PUT', $path, $update, $this->barrier('observe', 'second'))
                    : $second->prepare('DELETE', $path, null, $this->barrier('observe', 'second')),
                'manager',
                'Groups delete/update '.$suffix,
                fn () => $this->assertEmployeeLocked($trainer),
            );
            $this->committed($one, 200);
            if ($deleteFirst) {
                $this->assertSame(404, $two->status, $two->body);
                $this->assertSame('rolled_back', $two->header('X-Test-Activity-Outcome'));
                $this->assertSame('0', $two->header('X-Test-Group-Writes'));
            } else {
                $this->committed($two, 200);
            }
            $this->assertSame(0, DB::table('activity_groups')->where('id', $id)->count());
            $this->assertSame(0, DB::table('activity_classes')->where('group_id', $id)->count());
            $this->assertNoOrphans();
        }

        foreach ([true, false] as $deleteFirst) {
            $suffix = $deleteFirst ? 'parent first' : 'group first';
            $trainer = $this->trainer($actor, $suffix, $start);
            $parent = $this->parent('Parent race '.$suffix);
            $fields = $this->groupFields($parent, $trainer, $start, 'Create '.$suffix);
            $path = '/api/v1/activities/'.$parent;
            [$one, $two] = $this->race(
                $deleteFirst
                    ? $first->prepare('DELETE', $path, null, $this->barrier('activity-hold-delete', 'first'))
                    : $first->prepare('POST', self::URL, $fields, $this->barrier('groups-hold-class-insert', 'first')),
                $deleteFirst
                    ? $second->prepare('POST', self::URL, $fields, $this->barrier('observe', 'second'))
                    : $second->prepare('DELETE', $path, null, $this->barrier('observe', 'second')),
                'manager',
                'Activity delete/Groups create '.$suffix,
                $deleteFirst ? null : fn () => $this->assertEmployeeLocked($trainer),
            );
            $this->committed($one, $deleteFirst ? 200 : 201);
            $this->assertSame('rolled_back', $two->header('X-Test-Activity-Outcome'));
            if ($deleteFirst) {
                $this->assertSame(422, $two->status, $two->body);
                $this->assertArrayHasKey('activityId', $two->json()['errors']);
                $this->assertSame(0, DB::table('activities')->where('id', $parent)->count());
                $this->assertSame(0, DB::table('activity_groups')->where('activity_id', $parent)->count());
            } else {
                $this->conflict($two, 'ACTIVITY_IN_USE');
                $this->assertSame(1, DB::table('activities')->where('id', $parent)->count());
                $id = (int) DB::table('activity_groups')->where('activity_id', $parent)->sole()->id;
                $this->assertGroupFacts($id, $trainer, $start, '09:00', '10:00');
            }
            $this->assertNoOrphans();
        }
        $this->assertSame(1, DB::table('activity_groups')->count());
        $this->assertSame(2, DB::table('activity_classes')->count());
    }

    public function test_employee_stop_and_attendance_change_race_with_assignment_in_both_orderings(): void
    {
        [$first, $second, $actor] = $this->clients();
        $start = $this->futureSunday();
        foreach (['stop', 'mode'] as $operation) {
            foreach ([true, false] as $ownerFirst) {
                $suffix = $operation.($ownerFirst ? ' owner first' : ' group first');
                $trainer = $this->trainer($actor, $suffix, $start);
                $parent = $this->parent('Employee race '.$suffix);
                $fields = $this->groupFields($parent, $trainer, $start, 'Employee race group');
                $employeePath = '/api/v1/employees/'.$trainer;
                $original = DB::table('employees')->where('id', $trainer)->sole();
                $contract = DB::table('employment_contracts')->where('employee_id', $trainer)->sole();
                $employee = [
                    'name' => $original->name, 'jobId' => (int) $original->job_id,
                    'attendanceType' => $operation === 'mode' ? 1 : 2,
                    'isActive' => $operation === 'stop' ? 0 : 1,
                ];
                [$one, $two] = $this->race(
                    $ownerFirst
                        ? $first->prepare('PUT', $employeePath, $employee, $this->barrier('employees-real-hold-update', 'first'))
                        : $first->prepare('POST', self::URL, $fields, $this->barrier('groups-hold-class-insert', 'first')),
                    $ownerFirst
                        ? $second->prepare('POST', self::URL, $fields, $this->barrier('observe', 'second'))
                        : $second->prepare('PUT', $employeePath, $employee, $this->barrier('observe', 'second')),
                    'manager',
                    'Employee/Groups '.$suffix,
                    fn () => $this->assertEmployeeLocked($trainer),
                );
                if ($ownerFirst) {
                    $this->assertSame(200, $one->status, $one->body);
                    $this->conflict($two, 'TRAINER_NOT_ELIGIBLE');
                    $this->assertSame(0, DB::table('activity_groups')->where('activity_id', $parent)->count());
                    $this->assertSame($employee['isActive'], (int) DB::table('employees')->where('id', $trainer)->value('is_active'));
                    $this->assertSame($employee['attendanceType'], (int) DB::table('employees')->where('id', $trainer)->value('attendance_type'));
                } else {
                    $this->committed($one, 201);
                    $this->conflict($two, 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
                    $this->assertEquals($original, DB::table('employees')->where('id', $trainer)->sole());
                    $id = (int) DB::table('activity_groups')->where('activity_id', $parent)->sole()->id;
                    $this->assertGroupFacts($id, $trainer, $start, '09:00', '10:00');

                    // Resolve explicitly, then the same lifecycle edit works.
                    $this->committed($first->request('DELETE', self::URL.'/'.$id), 200);
                    $resolved = $second->request('PUT', $employeePath, $employee);
                    $this->assertSame(200, $resolved->status, $resolved->body);
                }
                $this->assertEquals($contract, DB::table('employment_contracts')->where('id', $contract->id)->sole());
                $this->assertNoOrphans();
            }
        }
        $this->assertSame(0, DB::table('activity_groups')->count());
        $this->assertSame(0, DB::table('activity_classes')->count());
    }

    public function test_contract_termination_and_group_assignment_race_without_partial_contract_changes(): void
    {
        [$first, $second, $actor] = $this->clients();
        $clock = GroupCalendar::capture();
        $start = $this->futureSunday();
        $end = GroupCalendar::addDays($start, -1);
        foreach ([true, false] as $ownerFirst) {
            $suffix = $ownerFirst ? 'contract first' : 'group first';
            $trainer = $this->trainer($actor, $suffix, GroupCalendar::addDays($clock->today(), -14));
            $parent = $this->parent('Contract race '.$suffix);
            $fields = $this->groupFields($parent, $trainer, $start, 'Contract race group');
            $contract = DB::table('employment_contracts')->where('employee_id', $trainer)->sole();
            $path = '/api/v1/employees/'.$trainer.'/contracts/'.$contract->id;
            $termination = ['endDate' => $end, 'reason' => 'Synthetic prospective termination', 'version' => 1];
            [$one, $two] = $this->race(
                $ownerFirst
                    ? $first->prepare('POST', $path.'/terminate', $termination, $this->barrier('employees-real-contract-hold-update', 'first'))
                    : $first->prepare('POST', self::URL, $fields, $this->barrier('groups-hold-class-insert', 'first')),
                $ownerFirst
                    ? $second->prepare('POST', self::URL, $fields, $this->barrier('observe', 'second'))
                    : $second->prepare('POST', $path.'/terminate', $termination, $this->barrier('observe', 'second')),
                'manager',
                'Contract/Groups '.$suffix,
                fn () => $this->assertEmployeeLocked($trainer),
            );
            if ($ownerFirst) {
                $this->assertSame(200, $one->status, $one->body);
                $this->conflict($two, 'TRAINER_CONTRACT_NOT_COVERED');
                $this->assertSame($end, DB::table('employment_contracts')->where('id', $contract->id)->value('end_date'));
                $this->assertSame(0, DB::table('activity_groups')->where('activity_id', $parent)->count());
            } else {
                $this->committed($one, 201);
                $this->conflict($two, 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
                $this->assertEquals($contract, DB::table('employment_contracts')->where('id', $contract->id)->sole());
                $id = (int) DB::table('activity_groups')->where('activity_id', $parent)->sole()->id;
                $this->assertGroupFacts($id, $trainer, $start, '09:00', '10:00');
                $before = $this->snapshot($id);
                // Safe contract note change remains available; no cascade
                // to group classes or assignments.
                $response = $second->request('PUT', $path, ['notes' => 'Synthetic safe notes', 'version' => 1]);
                $this->assertSame(200, $response->status, $response->body);
                $this->assertSame($before, $this->snapshot($id));
                $this->committed($first->request('DELETE', self::URL.'/'.$id), 200);
                $response = $second->request('POST', $path.'/terminate', array_replace($termination, ['version' => 2]));
                $this->assertSame(200, $response->status, $response->body);
                $this->assertSame($end, DB::table('employment_contracts')->where('id', $contract->id)->value('end_date'));
            }
            $this->assertSame(1, DB::table('employment_contracts')->where('employee_id', $trainer)->count());
            $this->assertNoOrphans();
        }
        $this->assertSame(0, DB::table('activity_groups')->count());
    }

    private function clients(): array
    {
        $actor = $this->user('Groups.Race.First');
        $other = $this->user('Groups.Race.Second');
        $first = $this->browser($this->server());
        $second = $this->browser($this->server());
        $this->assertSame(200, $first->login($actor->username)->status);
        $this->assertSame(200, $second->login($other->username)->status);

        return [$first, $second, (int) $actor->id];
    }

    private function futureSunday(): string
    {
        return GroupCalendar::firstWeekday(GroupCalendar::addDays(GroupCalendar::capture()->today(), 1), null, 0);
    }

    private function parent(string $name): int
    {
        return (int) $this->activityFixture($name, ['supports_subscription' => true, 'monthly_price' => '100.00'])->id;
    }

    private function trainer(int $actor, string $name, string $start): int
    {
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic race job '.$name]);
        $id = (int) DB::table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic race trainer '.$name, 'attendance_type' => 2]);
        DB::table('employment_contracts')->insert([
            'employee_id' => $id, 'compensation_type' => 1, 'monthly_salary' => '100.00',
            'start_date' => $start, 'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function groupFields(int $parent, int $trainer, string $start, string $name): array
    {
        return [
            'activityId' => $parent, 'name' => $name, 'capacity' => 10,
            'startDate' => $start, 'endDate' => GroupCalendar::addDays($start, 7),
            'trainerIds' => [$trainer], 'schedules' => [['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']],
        ];
    }

    private function updateFields(array $fields, string $key, string $start, string $end): array
    {
        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['schedules'] = [['slotKey' => $key, 'dayOfWeek' => 0, 'startTime' => $start, 'endTime' => $end]];

        return $fields;
    }

    private function barrier(string $mode, string $name): array
    {
        return ['headers' => ['X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Barrier' => $name]];
    }

    private function committed(AuthenticationHttpResponse $response, int $status): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('committed', $response->header('X-Test-Activity-Outcome'));
    }

    private function conflict(AuthenticationHttpResponse $response, string $code): void
    {
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame($code, $response->json()['errors']['code']);
    }

    private function assertEmployeeLocked(int $employee): void
    {
        // Independent parent connection: a real row lock is required before
        // the other request starts. NOWAIT fails promptly, never sleeps.
        $this->assertSame(0, DB::transactionLevel());
        try {
            DB::transaction(fn () => DB::selectOne('SELECT id FROM employees WHERE id = ? FOR UPDATE NOWAIT', [$employee]), 1);
            $this->fail('The affected Employee row was not locked.');
        } catch (QueryException $exception) {
            $this->assertSame(3572, (int) ($exception->errorInfo[1] ?? 0));
        }
        $this->assertSame(0, DB::transactionLevel());
    }

    private function classIds(int $group): array
    {
        return DB::table('activity_classes')->where('group_id', $group)->orderBy('occurrence_week')->pluck('id')->all();
    }

    private function assertGroupFacts(int $group, int $trainer, string $start, string $from, string $to): void
    {
        $clock = GroupCalendar::capture();
        $slot = DB::table('activity_group_schedules')->where('group_id', $group)->sole();
        $this->assertSame($from.':00', $slot->start_time);
        $this->assertSame($to.':00', $slot->end_time);
        $this->assertSame([$trainer], DB::table('activity_group_trainers')->where('group_id', $group)->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all());
        $classes = DB::table('activity_classes')->where('group_id', $group)->orderBy('occurrence_week')->get();
        $this->assertCount(2, $classes);
        foreach ($classes as $i => $class) {
            $date = GroupCalendar::addDays($start, $i * 7);
            $this->assertSame($date, $class->occurrence_week);
            $this->assertSame($slot->slot_key, $class->slot_key);
            $this->assertSame((int) $slot->id, (int) $class->schedule_id);
            $this->assertSame($clock->resolve($date, $from)->format('Y-m-d H:i:s'), $class->starts_at);
            $this->assertSame($clock->resolve($date, $to)->format('Y-m-d H:i:s'), $class->ends_at);
            $this->assertSame(0, (int) $class->status);
            $this->assertSame([$trainer], DB::table('activity_class_trainers')->where('class_id', $class->id)->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all());
        }
    }

    private function snapshot(int $group): array
    {
        $result = [];
        foreach (['activity_group_trainers', 'activity_group_schedules', 'activity_classes'] as $table) {
            $result[$table] = DB::table($table)->where('group_id', $group)->orderBy('id')->get()->toJson();
        }
        $result['activity_groups'] = DB::table('activity_groups')->where('id', $group)->get()->toJson();
        $result['activity_class_trainers'] = DB::table('activity_class_trainers')->whereIn('class_id', $this->classIds($group))->orderBy('id')->get()->toJson();

        return $result;
    }

    private function assertNoOrphans(): void
    {
        foreach ([
            ['activity_groups', 'activity_id', 'activities'],
            ['activity_group_trainers', 'group_id', 'activity_groups'],
            ['activity_group_trainers', 'employee_id', 'employees'],
            ['activity_group_schedules', 'group_id', 'activity_groups'],
            ['activity_classes', 'group_id', 'activity_groups'],
            ['activity_classes', 'schedule_id', 'activity_group_schedules'],
            ['activity_class_trainers', 'class_id', 'activity_classes'],
            ['activity_class_trainers', 'employee_id', 'employees'],
        ] as [$child, $column, $parent]) {
            $query = DB::table($child.' as c')->leftJoin($parent.' as p', 'p.id', '=', 'c.'.$column)->whereNull('p.id')->whereNotNull('c.'.$column);
            $this->assertSame(0, $query->count(), $child.'.'.$column);
        }
        $this->assertSame(0, DB::table('activity_classes')->whereNotNull('slot_key')
            ->groupBy('group_id', 'slot_key', 'occurrence_week')->havingRaw('count(*) > 1')->get(['group_id'])->count());
    }
}

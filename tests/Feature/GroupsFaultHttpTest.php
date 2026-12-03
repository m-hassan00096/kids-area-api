<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\GroupCalendar;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\UsersRaceFixtures;

class GroupsFaultHttpTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures, AuthenticationRaceHarness, UsersRaceFixtures;

    private const URL = '/api/v1/activity-groups';

    public function test_registered_group_create_rolls_back_at_every_configuration_and_class_write_boundary(): void
    {
        $actor = $this->user('Groups.Fault.Create');
        $admin = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $fields = $this->fixture((int) $actor->id);
        $before = $this->snapshot();

        foreach ([
            'groups-fault-trainer-insert' => 2,
            'groups-fault-schedule-insert' => 3,
            'groups-fault-class-insert' => 4,
            'groups-fault-assignment-insert' => 5,
        ] as $mode => $attemptedWrites) {
            $response = $admin->request('POST', self::URL, $fields, $this->inspect($mode));
            $this->rolledBack($response, 500);
            $this->assertSame($mode, $response->header('X-Test-Group-Fault-Site'));
            $this->assertSame((string) $attemptedWrites, $response->header('X-Test-Group-Writes'));
            $this->assertSame($before, $this->snapshot());
        }

        $response = $admin->request('POST', self::URL, $fields);
        $this->assertSame(201, $response->status, $response->body);
        $this->assertSame('committed', $response->header('X-Test-Activity-Outcome'));
        $this->assertSame(1, DB::table('activity_groups')->count());
        $this->assertSame(2, DB::table('activity_classes')->count());
        $this->assertSame(2, DB::table('activity_class_trainers')->count());
        $this->assertSame(200, $admin->me()->status);
    }

    public function test_registered_update_delete_and_cross_owner_guard_preserve_complete_prior_state(): void
    {
        $actor = $this->user('Groups.Fault.Update');
        $admin = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $fields = $this->fixture((int) $actor->id);
        $first = $fields['trainerIds'][0];
        $second = $this->trainer((int) $actor->id, 'Alternate', $fields['startDate']);
        $this->assertSame(201, $admin->request('POST', self::URL, $fields)->status);
        $group = DB::table('activity_groups')->sole();
        $slot = DB::table('activity_group_schedules')->sole();
        $path = self::URL.'/'.$group->id;
        $before = $this->snapshot();
        $contract = DB::table('employment_contracts')->where('employee_id', $first)->sole();

        // The owner tentatively writes a valid termination, then must roll
        // back because the final coverage would break retained assignments.
        $response = $admin->request('POST', '/api/v1/employees/'.$first.'/contracts/'.$contract->id.'/terminate', [
            'endDate' => GroupCalendar::addDays($fields['startDate'], -1),
            'reason' => 'Synthetic coverage loss',
            'version' => 1,
        ], $this->inspect('employees-real-observe'));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('TRAINER_HAS_FUTURE_ASSIGNMENTS', $response->json()['errors']['code']);
        $this->assertSame('rolled_back', $response->header('X-Test-Employees-Outcome'));
        $this->assertSame('1', $response->header('X-Test-Contracts-Writes'));
        $this->assertSame($before, $this->snapshot());

        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['trainerIds'] = [$second];
        $fields['schedules'] = [['slotKey' => $slot->slot_key, 'dayOfWeek' => 0, 'startTime' => '11:00', 'endTime' => '12:00']];
        $response = $admin->request('PUT', $path, $fields, $this->inspect('groups-fault-assignment-insert'));
        $this->rolledBack($response, 500);
        $this->assertSame('groups-fault-assignment-insert', $response->header('X-Test-Group-Fault-Site'));
        $this->assertSame($before, $this->snapshot());

        $response = $admin->request('DELETE', $path, null, $this->inspect('groups-fault-schedule-delete'));
        $this->rolledBack($response, 500);
        $this->assertSame('groups-fault-schedule-delete', $response->header('X-Test-Group-Fault-Site'));
        $this->assertSame($before, $this->snapshot());

        $ids = DB::table('activity_classes')->orderBy('id')->pluck('id')->all();
        $this->assertSame(200, $admin->request('PUT', $path, $fields)->status);
        $this->assertSame($ids, DB::table('activity_classes')->orderBy('id')->pluck('id')->all());
        $this->assertSame([$second], DB::table('activity_class_trainers')->distinct()->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all());
        $this->assertSame(200, $admin->request('DELETE', $path)->status);
        $this->assertSame(0, DB::table('activity_groups')->count());
        $this->assertSame(0, DB::table('activity_class_trainers')->count());
        $this->assertSame(2, DB::table('employment_contracts')->count());
    }

    public function test_real_mysql_unique_and_foreign_key_faults_are_not_misclassified_or_replayed(): void
    {
        $actor = $this->user('Groups.Fault.Constraints');
        $admin = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $fields = $this->fixture((int) $actor->id);
        $before = $this->snapshot();

        // Collision inserted into the same real transaction only after the
        // production duplicate precheck. Native uq_ag_activity_name must fire.
        $response = $admin->request('POST', self::URL, $fields, $this->inspect('groups-fault-native-unique'));
        $this->rolledBack($response, 409);
        $this->assertSame('GROUP_NAME_ALREADY_EXISTS', $response->json()['errors']['code']);
        $this->assertSame('1062', $response->header('X-Test-Activity-MySQL-Code'));
        $this->assertSame('1', $response->header('X-Test-Activity-MySQL-Count'));
        $this->assertSame('groups-fault-native-unique', $response->header('X-Test-Group-Fault-Site'));
        $this->assertSame($before, $this->snapshot());

        // An unrelated restrictive FK failure is not a duplicate-name error.
        // The actual database rejects a synthetic impossible class reference
        // after group/config/class rows have already been inserted.
        $response = $admin->request('POST', self::URL, $fields, $this->inspect('groups-fault-native-fk'));
        $this->rolledBack($response, 500);
        $this->assertSame('1452', $response->header('X-Test-Activity-MySQL-Code'));
        $this->assertSame('1', $response->header('X-Test-Activity-MySQL-Count'));
        $this->assertSame('groups-fault-native-fk', $response->header('X-Test-Group-Fault-Site'));
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(201, $admin->request('POST', self::URL, $fields)->status);
    }

    public function test_actual_group_lock_timeout_and_deadlock_are_reported_once_without_partial_writes(): void
    {
        $actor = $this->user('Groups.Fault.Wait');
        $admin = $this->browser($this->server());
        $external = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $fields = $this->fixture((int) $actor->id);
        $before = $this->snapshot();

        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
            $started = microtime(true);
            $response = $admin->request('POST', self::URL, $fields, $this->inspect('activity-timeout-restore'));
            $this->assertGreaterThanOrEqual(4.5, microtime(true) - $started);
            $this->assertLessThan(20, microtime(true) - $started);
            $this->rolledBack($response, 503);
            $this->assertSame('1205', $response->header('X-Test-Activity-MySQL-Code'));
            $this->assertSame('1', $response->header('X-Test-Activity-MySQL-Count'));
            $this->assertSame('1', $response->header('X-Test-Activity-Restore-Warning'));
            $this->assertSame('0', $response->header('X-Test-Group-Writes'));
        } finally {
            DB::rollBack();
        }
        $this->assertSame($before, $this->snapshot());

        [$first, $second] = $this->race(
            $external->prepare('POST', '/api/v1/__fixture-roles-deadlock/'.$actor->id, options: $this->raceOptions('hold-roles-deadlock', 'first')),
            $admin->prepare('POST', self::URL, $fields, $this->inspect('activity-observe-mysql', 'second')),
            'users',
            'Groups real InnoDB deadlock',
        );
        $this->assertSame(201, $first->status);
        $this->rolledBack($second, 503);
        $this->assertSame('1213', $second->header('X-Test-Activity-MySQL-Code'));
        $this->assertSame('1', $second->header('X-Test-Activity-MySQL-Count'));
        $this->assertSame('0', $second->header('X-Test-Group-Writes'));
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(100, DB::table('identity_login_throttles')->where('scope', 250)->count());
        $this->assertSame(200, $admin->me()->status);
    }

    public function test_lost_group_commit_acknowledgement_and_postcommit_fault_never_replay(): void
    {
        $actor = $this->user('Groups.Fault.Commit');
        $admin = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $fields = $this->fixture((int) $actor->id);
        $response = $admin->request('POST', self::URL, $fields, $this->inspect('activity-commit-ack'));
        $this->assertSame(503, $response->status, $response->body);
        $this->assertSame('unknown', $response->header('X-Test-Activity-Outcome'));
        $this->assertSame('1', $response->header('X-Test-Actual-Commit-Count'));
        $this->assertSame('5', $response->header('X-Test-Group-Writes'));
        $this->assertSame('1', $response->header('X-Test-Activity-Outcome-Reported'));
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        $group = DB::table('activity_groups')->sole();
        $path = self::URL.'/'.$group->id;
        $this->assertSame(200, $admin->request('GET', $path)->status);
        $this->assertSame(2, DB::table('activity_classes')->count());
        $this->assertSame(2, DB::table('activity_class_trainers')->count());

        $before = $this->snapshot();
        $duplicate = $admin->request('POST', self::URL, $fields);
        $this->assertSame(409, $duplicate->status, $duplicate->body);
        $this->assertSame('GROUP_NAME_ALREADY_EXISTS', $duplicate->json()['errors']['code']);
        $this->assertSame($before, $this->snapshot());

        $slot = DB::table('activity_group_schedules')->sole();
        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['name'] = 'Synthetic committed rename';
        $fields['schedules'][0]['slotKey'] = $slot->slot_key;
        $response = $admin->request('PUT', $path, $fields, $this->inspect('activity-native-save-fault'));
        $this->assertSame(500, $response->status, $response->body);
        $this->assertSame('committed', $response->header('X-Test-Activity-Outcome'));
        $this->assertSame('1', $response->header('X-Test-Group-Writes'));
        $this->assertSame('1', $response->header('X-Test-Activity-Outcome-Reported'));
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        $this->assertSame('Synthetic committed rename', DB::table('activity_groups')->sole()->name);
        $after = $this->snapshot();
        unset($before['activity_groups'], $after['activity_groups']);
        $this->assertSame($before, $after);
        $this->assertSame(200, $admin->me()->status);
    }

    private function fixture(int $actor): array
    {
        $today = GroupCalendar::capture()->today();
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($today, 1), null, 0);
        $parent = $this->activityFixture('Synthetic fault parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $trainer = $this->trainer($actor, 'Primary', GroupCalendar::addDays($today, -7));

        return [
            'activityId' => (int) $parent->id, 'name' => 'Synthetic fault group', 'capacity' => 10,
            'startDate' => $start, 'endDate' => GroupCalendar::addDays($start, 7),
            'trainerIds' => [$trainer], 'schedules' => [['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']],
        ];
    }

    private function trainer(int $actor, string $name, string $start): int
    {
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic fault job '.$name]);
        $id = (int) DB::table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic fault trainer '.$name, 'attendance_type' => 2]);
        DB::table('employment_contracts')->insert([
            'employee_id' => $id, 'compensation_type' => 1, 'monthly_salary' => '100.00',
            'start_date' => $start, 'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['activities', 'employees', 'employment_contracts', 'activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $result;
    }

    private function rolledBack(AuthenticationHttpResponse $response, int $status): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('rolled_back', $response->header('X-Test-Activity-Outcome'));
        $this->assertSame('2', $response->header('X-Test-Activity-Timeout-Statements'));
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        if ($status === 500) {
            $this->assertSame(['success' => false, 'message' => __('api.errors.internal'), 'errors' => []], $response->json());
            $this->assertSame('1', $response->header('X-Test-Activity-Outcome-Reported'));
        } elseif ($status === 503) {
            $this->assertSame(['success' => false, 'message' => __('api.errors.unavailable'), 'errors' => []], $response->json());
        }
        $this->assertStringNotContainsString('synthetic-redaction-sentinel', $response->body);
        $this->assertStringNotContainsString('SQLSTATE', $response->body);
    }

    private function inspect(string $mode, ?string $barrier = null): array
    {
        $headers = ['X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Inspect' => '1'];
        if ($barrier !== null) {
            $headers['X-Identity-Test-Barrier'] = $barrier;
        }

        return ['headers' => $headers];
    }
}

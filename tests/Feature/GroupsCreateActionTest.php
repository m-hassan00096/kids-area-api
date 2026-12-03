<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Services\ActivityConstraintErrors;
use Modules\Activities\Services\TrainerAssignmentGuard;
use Modules\Activities\Support\GroupCalendar;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;

class GroupsCreateActionTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures;

    public function test_real_create_generates_atomic_multi_trainer_configuration_and_classes(): void
    {
        $actor = $this->user('Groups.Create.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $activity = $this->activityFixture('Synthetic subscription', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $start = $this->futureSunday();
        $end = GroupCalendar::addDays($start, 7);
        $first = $this->trainer((int) $actor->id, 'First', $start, $end, 1);
        $second = $this->trainer((int) $actor->id, 'Second', $start, $end, 3);
        $fields = $this->fields((int) $activity->id, $start, $end, [$second, $first]);
        $response = $this->send($browser, $fields);
        $this->assertSame(201, $response->status, $response->body);
        $this->assertSame([], $response->json()['data']);
        $group = DB::table('activity_groups')->sole();
        $this->assertSame((int) $activity->id, (int) $group->activity_id);
        $this->assertSame($start, $group->start_date);
        $this->assertSame($end, $group->end_date);
        $this->assertSame(2, DB::table('activity_group_trainers')->count());
        $slot = DB::table('activity_group_schedules')->sole();
        $this->assertSame($start, $slot->effective_from);
        $this->assertNull($slot->effective_to);
        $classes = DB::table('activity_classes')->orderBy('starts_at')->get();
        $this->assertCount(2, $classes);
        $clock = GroupCalendar::capture();
        foreach ([$start, $end] as $i => $date) {
            $class = $classes[$i];
            $this->assertSame($date, $class->occurrence_week);
            $this->assertSame($slot->slot_key, $class->slot_key);
            $this->assertSame((int) $slot->id, (int) $class->schedule_id);
            $this->assertSame($clock->resolve($date, '09:00')->format('Y-m-d H:i:s'), $class->starts_at);
            $this->assertSame(0, (int) $class->status);
            $this->assertSame([$first, $second], DB::table('activity_class_trainers')->where('class_id', $class->id)->orderBy('employee_id')->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all());
        }
        $this->assertSame(4, DB::table('activity_class_trainers')->count());
        $this->assertCode($this->send($browser, array_replace($fields, ['name' => strtolower($fields['name']), 'isActive' => false])), 'GROUP_NAME_ALREADY_EXISTS');
        $this->assertSame(1, DB::table('activity_groups')->count());
        $this->assertCode($this->send($browser, array_replace($fields, ['name' => 'Conflicting group'])), 'TRAINER_SCHEDULE_CONFLICT');
        $this->assertSame(1, DB::table('activity_groups')->count());
    }

    public function test_real_create_rejections_zero_occurrence_and_full_transaction_rollback(): void
    {
        $actor = $this->user('Groups.Create.Founder');
        $staff = $this->user('Groups.Create.Reception', 'reception');
        $manager = $this->browser($this->server());
        $reception = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $this->assertSame(200, $reception->login($staff->username)->status);
        $start = $this->futureSunday();
        $end = GroupCalendar::addDays($start, 7);
        $activity = $this->activityFixture('Synthetic group parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $inactive = $this->activityFixture('Synthetic inactive parent', ['supports_subscription' => true, 'monthly_price' => '100.00', 'is_active' => false]);
        $hourly = $this->activityFixture('Synthetic hourly parent');
        $trainer = $this->trainer((int) $actor->id, 'Covered', $start, null, 2);
        $short = $this->trainer((int) $actor->id, 'Short', $start, $start, 1);
        $future = $this->trainer((int) $actor->id, 'Future', GroupCalendar::addDays($end, 1), null, 3);
        $fields = $this->fields((int) $activity->id, $start, $end, [$trainer]);
        $this->assertSame(403, $this->send($reception, $fields)->status);
        $this->assertSame(422, $this->send($manager, array_replace($fields, ['activityId' => 999999]))->status);
        $this->assertSame(422, $this->send($manager, array_replace($fields, ['trainerIds' => [999999]]))->status);
        $this->assertCode($this->send($manager, array_replace($fields, ['activityId' => (int) $inactive->id])), 'ACTIVITY_INACTIVE');
        $this->assertCode($this->send($manager, array_replace($fields, ['activityId' => (int) $hourly->id])), 'ACTIVITY_NOT_SUBSCRIPTION_ENABLED');
        $this->assertCode($this->send($manager, array_replace($fields, ['trainerIds' => [$short]])), 'TRAINER_CONTRACT_NOT_COVERED');
        $this->assertCode($this->send($manager, array_replace($fields, ['trainerIds' => [$future]])), 'TRAINER_CONTRACT_NOT_COVERED');
        $this->assertSame(422, $this->send($manager, array_replace($fields, ['startDate' => GroupCalendar::addDays(GroupCalendar::capture()->today(), -1)]))->status);
        $this->assertSame(422, $this->send($manager, array_replace($fields, ['startDate' => GroupCalendar::addDays(GroupCalendar::capture()->planningLimit(), 1), 'endDate' => null]))->status);

        $response = $this->send($manager, $fields, 'groups-create-action-fault');
        $this->assertSame(500, $response->status, $response->body);
        foreach (['activity_groups', 'activity_group_schedules', 'activity_group_trainers', 'activity_classes', 'activity_class_trainers'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame(200, $manager->me()->status);
        $none = array_replace($fields, [
            'name' => 'Zero occurrence group',
            'endDate' => $start,
            'trainerIds' => [$future],
            'schedules' => [['dayOfWeek' => 1, 'startTime' => '09:00', 'endTime' => '10:00']],
        ]);
        $this->assertSame(201, $this->send($manager, $none)->status);
        $this->assertSame(1, DB::table('activity_groups')->count());
        $this->assertSame(0, DB::table('activity_classes')->count());
        $this->assertSame(201, $this->send($manager, $fields)->status);
        $this->assertSame(2, DB::table('activity_groups')->count());
        $this->assertSame(2, DB::table('activity_classes')->count());
    }

    public function test_real_group_delete_and_catalogue_guard_preserve_protected_facts_and_rollback(): void
    {
        $actor = $this->user('Groups.Delete.Manager');
        $staff = $this->user('Groups.Delete.Reception', 'reception');
        $manager = $this->browser($this->server());
        $reception = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $this->assertSame(200, $reception->login($staff->username)->status);
        $activity = $this->activityFixture('Synthetic delete parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $start = $this->futureSunday();
        $end = GroupCalendar::addDays($start, 7);
        $trainer = $this->trainer((int) $actor->id, 'Delete', $start, $end, 1);
        $this->assertSame(201, $this->send($manager, $this->fields((int) $activity->id, $start, $end, [$trainer]))->status);
        $group = DB::table('activity_groups')->sole();
        $path = '/api/v1/__fixture-groups-delete/'.$group->id;
        $parent = '/api/v1/activities/'.$activity->id;
        $headers = ['headers' => ['X-Identity-Test-Mode' => 'groups-delete-action']];
        $this->assertSame(403, $reception->request('DELETE', $path, null, $headers)->status);
        $this->assertCode($manager->request('DELETE', $parent), 'ACTIVITY_IN_USE');

        // Real dependencies are protected even before grant activation.
        $marker = DB::table('identity_feature_provisions')->where('feature_key', 'activities.groups.v1')->sole();
        DB::table('identity_feature_provisions')->where('feature_key', 'activities.groups.v1')->delete();
        $this->assertCode($manager->request('DELETE', $parent), 'ACTIVITY_IN_USE');
        DB::table('identity_feature_provisions')->insert((array) $marker);

        // A native restrictive FK is also enforced outside the Action.
        try {
            DB::table('activities')->where('id', $activity->id)->delete();
            $this->fail('Expected the real group foreign key to reject deletion.');
        } catch (QueryException $error) {
            $this->assertSame(1451, (int) $error->errorInfo[1]);
            $mapped = app(ActivityConstraintErrors::class)->translate($error);
            $this->assertInstanceOf(BusinessException::class, $mapped);
            $this->assertSame('ACTIVITY_IN_USE', $mapped->errorCode);
        }

        $class = DB::table('activity_classes')->orderBy('id')->first();
        DB::table('activity_classes')->where('id', $class->id)->update(['status' => 2]);
        $this->assertCode($manager->request('DELETE', $path, null, $headers), 'GROUP_HAS_DEPENDENCIES');
        $this->assertSame(2, DB::table('activity_classes')->count());
        DB::table('activity_classes')->where('id', $class->id)->update(['status' => 0]);
        DB::table('activity_classes')->where('id', $class->id)->update(['ends_at' => GroupCalendar::capture()->resolve($start, '10:30')->format('Y-m-d H:i:s')]);
        $this->assertCode($manager->request('DELETE', $path, null, $headers), 'GROUP_HAS_DEPENDENCIES');
        DB::table('activity_classes')->where('id', $class->id)->update(['ends_at' => $class->ends_at]);

        $tables = ['activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $fault = ['headers' => ['X-Identity-Test-Mode' => 'groups-delete-action-fault']];
        $this->assertSame(500, $manager->request('DELETE', $path, null, $fault)->status);
        foreach ($tables as $table) {
            $this->assertSame($before[$table], DB::table($table)->orderBy('id')->get()->toJson());
        }
        $response = $manager->request('DELETE', $path, null, $headers);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(['success' => true, 'message' => __('activities.group_deleted'), 'data' => []], $response->json());
        foreach ($tables as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame(404, $manager->request('DELETE', $path, null, $headers)->status);
        $this->assertSame(1, DB::table('employees')->where('id', $trainer)->count());
        $this->assertSame(1, DB::table('employment_contracts')->where('employee_id', $trainer)->count());
        $this->assertSame(200, $manager->request('DELETE', $parent)->status);
    }

    public function test_group_delete_rejects_expected_elapsed_history_without_materialized_classes(): void
    {
        $actor = $this->user('Groups.Delete.History');
        $manager = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $activity = $this->activityFixture('Synthetic elapsed parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $start = $this->futureSunday();
        $trainer = $this->trainer((int) $actor->id, 'History', $start, null, 1);
        $fields = $this->fields((int) $activity->id, $start, $start, [$trainer]);
        $fields['schedules'][0]['dayOfWeek'] = 1;
        $this->assertSame(201, $this->send($manager, $fields)->status);
        $this->assertSame(0, DB::table('activity_classes')->count());
        $group = DB::table('activity_groups')->sole();
        // Synthetic historical setup only, not an application mutation.
        $past = GroupCalendar::addDays(GroupCalendar::occurrenceWeek(GroupCalendar::capture()->today()), -7);
        DB::table('activity_groups')->where('id', $group->id)->update(['start_date' => $past, 'end_date' => GroupCalendar::addDays($past, 1)]);
        DB::table('activity_group_schedules')->where('group_id', $group->id)->update(['effective_from' => $past]);
        DB::table('activity_group_trainers')->where('group_id', $group->id)->update(['effective_from' => $past]);
        $response = $manager->request('DELETE', '/api/v1/__fixture-groups-delete/'.$group->id, null, ['headers' => ['X-Identity-Test-Mode' => 'groups-delete-action']]);
        $this->assertCode($response, 'GROUP_HAS_DEPENDENCIES');
        $this->assertSame(1, DB::table('activity_groups')->count());
        $this->assertSame(1, DB::table('activity_group_schedules')->count());
        $this->assertSame(1, DB::table('activity_group_trainers')->count());
        $this->assertSame(0, DB::table('activity_classes')->count());
    }

    public function test_real_update_retains_class_identity_replaces_pending_versions_and_rolls_back(): void
    {
        $actor = $this->user('Groups.Update.Manager');
        $staff = $this->user('Groups.Update.Reception', 'reception');
        $manager = $this->browser($this->server());
        $reception = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $this->assertSame(200, $reception->login($staff->username)->status);
        $activity = $this->activityFixture('Synthetic update parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $start = $this->futureSunday();
        $cutoff = GroupCalendar::addDays($start, 7);
        $end = GroupCalendar::addDays($start, 14);
        $first = $this->trainer((int) $actor->id, 'Update First', $start, $end, 1);
        $second = $this->trainer((int) $actor->id, 'Update Second', $start, $end, 2);
        $third = $this->trainer((int) $actor->id, 'Update Third', $start, $end, 3);
        $fields = $this->fields((int) $activity->id, $start, $end, [$first]);
        $this->assertSame(201, $this->send($manager, $fields)->status);
        $group = DB::table('activity_groups')->sole();
        $slot = DB::table('activity_group_schedules')->sole();
        $classes = DB::table('activity_classes')->orderBy('occurrence_week')->get();
        $ids = $classes->pluck('id')->all();
        $this->assertCount(3, $classes);
        $path = '/api/v1/__fixture-groups-update/'.$group->id;
        $headers = ['headers' => ['X-Identity-Test-Mode' => 'groups-update-action']];
        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['schedules'][0]['slotKey'] = $slot->slot_key;
        $this->assertSame(403, $reception->request('PUT', $path, $fields, $headers)->status);
        $this->assertSame(422, $manager->request('PUT', $path, $fields + ['activityId' => (int) $activity->id], $headers)->status);

        // Metadata/no-op must not generate or mutate template/class rows.
        $snapshot = $this->groupDomainSnapshot();
        $metadata = array_replace($fields, ['name' => 'Renamed group', 'isActive' => false, 'capacity' => null]);
        $response = $manager->request('PUT', $path, $metadata, $headers);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(['success' => true, 'message' => __('activities.group_updated'), 'data' => []], $response->json());
        $after = $this->groupDomainSnapshot();
        unset($snapshot['activity_groups'], $after['activity_groups']);
        $this->assertSame($snapshot, $after);

        // Existing disabled parent/group may still be safely edited.
        DB::table('activities')->where('id', $activity->id)->update(['is_active' => false]);
        $update = array_replace($metadata, [
            'effectiveFrom' => $cutoff, 'trainerIds' => [$second],
            'schedules' => [['slotKey' => $slot->slot_key, 'dayOfWeek' => 0, 'startTime' => '11:00', 'endTime' => '12:00']],
        ]);
        $response = $manager->request('PUT', $path, $update, $headers);
        $this->assertSame(200, $response->status, $response->body);
        $after = DB::table('activity_classes')->orderBy('occurrence_week')->get();
        $this->assertSame($ids, $after->pluck('id')->all());
        $this->assertEquals($classes[0], $after[0]);
        $this->assertSame($cutoff, DB::table('activity_group_schedules')->where('id', $slot->id)->value('effective_to'));
        $pending = DB::table('activity_group_schedules')->where('effective_from', $cutoff)->sole();
        $this->assertSame((int) $pending->id, (int) $after[1]->schedule_id);
        $this->assertSame(GroupCalendar::capture()->resolve($cutoff, '11:00')->format('Y-m-d H:i:s'), $after[1]->starts_at);
        $this->assertSame([$second], DB::table('activity_class_trainers')->where('class_id', $after[1]->id)->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all());
        $snapshot = $this->groupDomainSnapshot();
        $this->assertSame(200, $manager->request('PUT', $path, $update, $headers)->status);
        $this->assertSame($snapshot, $this->groupDomainSnapshot());

        // Replace a pending configuration at the same unique boundary,
        // retaining class IDs and rolling back every row on a late failure.
        $replacement = array_replace($update, [
            'trainerIds' => [$third],
            'schedules' => [['slotKey' => $slot->slot_key, 'dayOfWeek' => 0, 'startTime' => '13:00', 'endTime' => '14:00']],
        ]);
        $fault = ['headers' => ['X-Identity-Test-Mode' => 'groups-update-action-fault']];
        $this->assertSame(500, $manager->request('PUT', $path, $replacement, $fault)->status);
        $this->assertSame($snapshot, $this->groupDomainSnapshot());
        $response = $manager->request('PUT', $path, $replacement, $headers);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(2, DB::table('activity_group_schedules')->count());
        $this->assertSame((int) $pending->id, (int) DB::table('activity_group_schedules')->where('effective_from', $cutoff)->value('id'));
        $this->assertSame($ids, DB::table('activity_classes')->orderBy('occurrence_week')->pluck('id')->all());
        $this->assertSame([$third], DB::table('activity_class_trainers')->where('class_id', $ids[1])->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all());

        // Cancelled facts cannot be overwritten by another pending revision.
        DB::table('activity_classes')->where('id', $ids[1])->update(['status' => 2]);
        $snapshot = $this->groupDomainSnapshot();
        $this->assertCode($manager->request('PUT', $path, $update, $headers), 'GROUP_HAS_DEPENDENCIES');
        $this->assertSame($snapshot, $this->groupDomainSnapshot());
    }

    public function test_real_update_removes_only_disposable_future_classes_and_preserves_expired_metadata(): void
    {
        $actor = $this->user('Groups.Update.History');
        $manager = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $activity = $this->activityFixture('Synthetic update history parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $start = $this->futureSunday();
        $end = GroupCalendar::addDays($start, 14);
        $trainer = $this->trainer((int) $actor->id, 'Update History', $start, $end, 1);
        $fields = $this->fields((int) $activity->id, $start, $end, [$trainer]);
        $this->assertSame(201, $this->send($manager, $fields)->status);
        $group = DB::table('activity_groups')->sole();
        $slot = DB::table('activity_group_schedules')->sole();
        $classes = DB::table('activity_classes')->orderBy('occurrence_week')->get();
        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['schedules'][0]['slotKey'] = $slot->slot_key;
        $path = '/api/v1/__fixture-groups-update/'.$group->id;
        $headers = ['headers' => ['X-Identity-Test-Mode' => 'groups-update-action']];

        $shorten = array_replace($fields, ['endDate' => GroupCalendar::addDays($start, 7)]);
        DB::table('activity_classes')->where('id', $classes[2]->id)->update(['status' => 2]);
        $snapshot = $this->groupDomainSnapshot();
        $this->assertCode($manager->request('PUT', $path, $shorten, $headers), 'GROUP_HAS_DEPENDENCIES');
        $this->assertSame($snapshot, $this->groupDomainSnapshot());
        DB::table('activity_classes')->where('id', $classes[2]->id)->update(['status' => 0]);
        $response = $manager->request('PUT', $path, $shorten, $headers);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame([$classes[0]->id, $classes[1]->id], DB::table('activity_classes')->orderBy('occurrence_week')->pluck('id')->all());
        $this->assertSame(2, DB::table('activity_class_trainers')->count());

        // Synthetic prior history with no materialized rows: only final
        // effective metadata is editable; its start/templates stay intact.
        DB::table('activity_class_trainers')->delete();
        DB::table('activity_classes')->delete();
        $past = GroupCalendar::addDays(GroupCalendar::occurrenceWeek(GroupCalendar::capture()->today()), -14);
        $pastEnd = GroupCalendar::addDays($past, 7);
        DB::table('activity_groups')->where('id', $group->id)->update(['start_date' => $past, 'end_date' => $pastEnd]);
        DB::table('activity_group_schedules')->where('group_id', $group->id)->update(['effective_from' => $past]);
        DB::table('activity_group_trainers')->where('group_id', $group->id)->update(['effective_from' => $past]);
        $expired = array_replace($fields, ['startDate' => $past, 'endDate' => $pastEnd, 'name' => 'Expired renamed', 'isActive' => false]);
        $response = $manager->request('PUT', $path, $expired, $headers);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(0, DB::table('activity_classes')->count());
        $snapshot = $this->groupDomainSnapshot();
        $changed = array_replace($expired, ['schedules' => [['slotKey' => $slot->slot_key, 'dayOfWeek' => 0, 'startTime' => '11:00', 'endTime' => '12:00']]]);
        $this->assertCode($manager->request('PUT', $path, $changed, $headers), 'GROUP_EFFECTIVE_DATE_CONFLICT');
        $this->assertSame($snapshot, $this->groupDomainSnapshot());
    }

    public function test_trainer_lifecycle_rejects_lost_coverage_beyond_horizon_and_allows_explicit_resolution(): void
    {
        $actor = $this->user('Groups.Trainer.Manager');
        $manager = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $clock = GroupCalendar::capture();
        $today = $clock->today();
        $start = $this->futureSunday();
        $cutoff = GroupCalendar::addDays($start, 70);
        $activity = $this->activityFixture('Synthetic trainer guard parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $trainer = $this->trainer((int) $actor->id, 'Guard First', GroupCalendar::addDays($today, -7), null, 1);
        $alternate = $this->trainer((int) $actor->id, 'Guard Second', $start, null, 2);
        $fields = $this->fields((int) $activity->id, $start, $start, [$trainer]);
        $fields['endDate'] = null;
        $this->assertSame(201, $this->send($manager, $fields)->status);
        $group = DB::table('activity_groups')->sole();
        $slot = DB::table('activity_group_schedules')->sole();
        $before = $this->groupDomainSnapshot();
        $this->assertLessThan($clock->resolve($cutoff, '09:00')->format('Y-m-d H:i:s'), DB::table('activity_classes')->max('starts_at'));

        $employee = DB::table('employees')->where('id', $trainer)->sole();
        $employeePath = '/api/v1/employees/'.$trainer;
        $employeeFields = ['name' => $employee->name, 'jobId' => (int) $employee->job_id, 'attendanceType' => 2, 'isActive' => 1];
        $this->assertCode($manager->request('PUT', $employeePath, array_replace($employeeFields, ['isActive' => 0])), 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
        $this->assertCode($manager->request('PUT', $employeePath, array_replace($employeeFields, ['attendanceType' => 1])), 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
        $this->assertEquals($employee, DB::table('employees')->where('id', $trainer)->sole());

        // Guard real dependencies before feature grant activation and fail
        // closed on an inconsistent migration record (synthetic only).
        $marker = DB::table('identity_feature_provisions')->where('feature_key', 'activities.groups.v1')->sole();
        DB::table('identity_feature_provisions')->where('feature_key', 'activities.groups.v1')->delete();
        try {
            $this->assertCode($manager->request('PUT', $employeePath, array_replace($employeeFields, ['isActive' => 0])), 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
            $migration = DB::table('migrations')->where('migration', '2026_12_02_000021_create_activity_class_trainers_table')->sole();
            DB::table('migrations')->where('id', $migration->id)->delete();
            try {
                $this->assertCode($manager->request('PUT', $employeePath, array_replace($employeeFields, ['isActive' => 0])), 'IDENTITY_SEED_REQUIRED');
            } finally {
                DB::table('migrations')->insert((array) $migration);
            }
        } finally {
            DB::table('identity_feature_provisions')->insert((array) $marker);
        }

        // A job title and notes never determine training eligibility.
        $otherJob = (int) DB::table('employees')->where('id', $alternate)->value('job_id');
        $employeeFields['jobId'] = $otherJob;
        $employeeFields['notes'] = 'Synthetic unrelated notes';
        $this->assertSame(200, $manager->request('PUT', $employeePath, $employeeFields)->status);
        $this->assertSame($otherJob, (int) DB::table('employees')->where('id', $trainer)->value('job_id'));

        $contracts = $employeePath.'/contracts';
        $old = DB::table('employment_contracts')->where('employee_id', $trainer)->sole();
        $oldPath = $contracts.'/'.$old->id;
        // Terminating after the last materialized class is still unsafe:
        // the open group has later previously covered recurring obligations.
        $this->assertCode($manager->request('POST', $oldPath.'/terminate', [
            'endDate' => $cutoff, 'reason' => 'Synthetic termination', 'version' => 1,
        ]), 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
        $this->assertEquals($old, DB::table('employment_contracts')->where('id', $old->id)->sole());
        $terms = [
            'compensationType' => 1, 'monthlySalary' => '200.00', 'classRate' => null,
            'startDate' => $cutoff, 'endDate' => null, 'notes' => 'Synthetic new terms',
        ];
        $confirmation = ['closePreviousContract' => ['id' => (int) $old->id, 'version' => 1, 'reason' => 'Synthetic renewal']];
        $this->assertCode($manager->request('POST', $contracts, array_replace($terms, ['endDate' => GroupCalendar::addDays($cutoff, 7)]) + $confirmation), 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
        $this->assertSame(1, DB::table('employment_contracts')->where('employee_id', $trainer)->count());
        $this->assertEquals($old, DB::table('employment_contracts')->where('id', $old->id)->sole());

        // Gap-free atomic replacement may change pay terms but preserves
        // the full union of date coverage.
        $response = $manager->request('POST', $contracts, $terms + $confirmation);
        $this->assertSame(201, $response->status, $response->body);
        $next = DB::table('employment_contracts')->where('employee_id', $trainer)->where('start_date', $cutoff)->sole();
        $nextPath = $contracts.'/'.$next->id;
        $this->assertSame(GroupCalendar::addDays($cutoff, -1), DB::table('employment_contracts')->where('id', $old->id)->value('end_date'));
        $this->assertCode($manager->request('PUT', $nextPath, array_replace($terms, ['startDate' => GroupCalendar::addDays($cutoff, 7)]) + ['version' => 1]), 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
        $this->assertCode($manager->request('DELETE', $nextPath.'?version=1'), 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
        $this->assertSame(200, $manager->request('PUT', $nextPath, array_replace($terms, ['monthlySalary' => '300.00']) + ['version' => 1])->status);
        $this->assertSame(200, $manager->request('PUT', $nextPath, ['notes' => 'Synthetic note only', 'version' => 2])->status);
        $this->assertSame($before, $this->groupDomainSnapshot());

        // Explicit prospective trainer replacement is the approved remedy.
        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['trainerIds'] = [$alternate];
        $fields['schedules'][0]['slotKey'] = $slot->slot_key;
        $response = $manager->request('PUT', '/api/v1/__fixture-groups-update/'.$group->id, $fields, ['headers' => ['X-Identity-Test-Mode' => 'groups-update-action']]);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(0, DB::table('activity_class_trainers')->where('employee_id', $trainer)->count());
        $this->assertSame(200, $manager->request('DELETE', $nextPath.'?version=3')->status);
        $this->assertSame(200, $manager->request('PUT', $employeePath, array_replace($employeeFields, ['isActive' => 0, 'attendanceType' => 1]))->status);
        $this->assertSame(0, (int) DB::table('employees')->where('id', $trainer)->value('is_active'));
    }

    public function test_employee_delete_protects_real_group_reference_without_a_contract_or_occurrence(): void
    {
        $actor = $this->user('Groups.Trainer.Delete');
        $manager = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $activity = $this->activityFixture('Synthetic zero occurrence parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $start = $this->futureSunday();
        $trainer = $this->trainer((int) $actor->id, 'Guard Zero', $start, null, 1);
        $fields = $this->fields((int) $activity->id, $start, $start, [$trainer]);
        $fields['schedules'][0]['dayOfWeek'] = 1;
        $this->assertSame(201, $this->send($manager, $fields)->status);
        $this->assertSame(0, DB::table('activity_classes')->count());
        $employeePath = '/api/v1/employees/'.$trainer;
        $contract = DB::table('employment_contracts')->where('employee_id', $trainer)->sole();
        $this->assertSame(200, $manager->request('DELETE', $employeePath.'/contracts/'.$contract->id.'?version=1')->status);
        $this->assertCode($manager->request('DELETE', $employeePath), 'EMPLOYEE_REFERENCED');
        $this->assertSame(1, DB::table('activity_group_trainers')->where('employee_id', $trainer)->count());
        $group = DB::table('activity_groups')->sole();
        $response = $manager->request('DELETE', '/api/v1/__fixture-groups-delete/'.$group->id, null, ['headers' => ['X-Identity-Test-Mode' => 'groups-delete-action']]);
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(200, $manager->request('DELETE', $employeePath)->status);
    }

    public function test_trainer_coverage_difference_preserves_gaps_and_inclusive_open_boundaries(): void
    {
        $before = [['from' => '2026-01-01', 'through' => null]];
        $this->assertSame([], TrainerAssignmentGuard::lostCoverage($before, [
            ['from' => '2026-01-01', 'through' => '2026-02-28'],
            ['from' => '2026-03-01', 'through' => null],
        ], '2026-02-01'));
        $this->assertSame([
            ['from' => '2026-02-01', 'through' => '2026-02-02'],
            ['from' => '2026-03-01', 'through' => '2026-03-01'],
            ['from' => '2026-03-03', 'through' => null],
        ], TrainerAssignmentGuard::lostCoverage($before, [
            ['from' => '2026-02-03', 'through' => '2026-02-28'],
            ['from' => '2026-03-02', 'through' => '2026-03-02'],
        ], '2026-02-01'));
        $gap = [['from' => '2026-01-01', 'through' => '2026-01-10'], ['from' => '2026-02-01', 'through' => null]];
        $this->assertSame([], TrainerAssignmentGuard::lostCoverage($gap, $gap, '2026-01-05'));
        $this->assertSame([['from' => '9999-12-31', 'through' => null]], TrainerAssignmentGuard::lostCoverage(
            [['from' => '9999-12-30', 'through' => null]],
            [['from' => '9999-12-30', 'through' => '9999-12-30']],
            '9999-12-30',
        ));
    }

    private function groupDomainSnapshot(): array
    {
        $result = [];
        foreach (['activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $result;
    }

    private function fields(int $activity, string $start, string $end, array $trainers): array
    {
        return [
            'activityId' => $activity, 'name' => 'Synthetic group', 'capacity' => 10,
            'startDate' => $start, 'endDate' => $end, 'trainerIds' => $trainers,
            'schedules' => [['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']],
        ];
    }

    private function futureSunday(): string
    {
        $tomorrow = GroupCalendar::addDays(GroupCalendar::capture()->today(), 1);

        return GroupCalendar::firstWeekday($tomorrow, null, 0);
    }

    private function trainer(int $actor, string $name, string $start, ?string $end, int $type): int
    {
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic unrelated '.$name]);
        $id = DB::table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic '.$name, 'attendance_type' => 2]);
        DB::table('employment_contracts')->insert([
            'employee_id' => $id, 'compensation_type' => $type, 'start_date' => $start, 'end_date' => $end,
            'monthly_salary' => $type === 2 ? null : '100.00',
            'class_rate' => $type === 1 ? null : '10.00',
            'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $id;
    }

    private function send(AuthenticationBrowser $browser, array $fields, string $mode = 'groups-create-action'): AuthenticationHttpResponse
    {
        return $browser->request('POST', '/api/v1/__fixture-groups-create', $fields, ['headers' => ['X-Identity-Test-Mode' => $mode]]);
    }

    private function assertCode(AuthenticationHttpResponse $response, string $code): void
    {
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame($code, $response->json()['errors']['code']);
    }
}

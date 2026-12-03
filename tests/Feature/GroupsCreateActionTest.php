<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Services\ActivityConstraintErrors;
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

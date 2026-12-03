<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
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

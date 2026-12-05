<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Activities\Http\Middleware\RequireActivityGroupsCapability;
use Modules\Activities\Support\GroupCalendar;
use Modules\Identity\Http\Middleware\RequireStaffSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;
use Modules\Identity\Models\Role;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationHttpResponse;

class GroupsApiHttpTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures;

    private const URL = '/api/v1/activity-groups';

    public function test_registered_crud_uses_atomic_actions_and_exact_public_resources(): void
    {
        $actor = $this->user('Groups.Api.Manager');
        $staff = $this->user('Groups.Api.Reception', 'reception');
        $server = $this->server();
        $manager = $this->browser($server);
        $reception = $this->browser($server);
        $anonymous = $this->browser($server);
        $this->assertSame(200, $manager->login($actor->username)->status);
        $this->assertSame(200, $reception->login($staff->username)->status);
        $this->assertSame(401, $anonymous->request('GET', self::URL)->status);
        $this->assertSame(['items' => [], 'pagination' => ['total' => 0, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1]], $this->data($reception->request('GET', self::URL)));
        $parent = $this->activityFixture('API swimming', ['supports_subscription' => true, 'monthly_price' => '12345.67']);
        $start = $this->futureSunday();
        $end = GroupCalendar::addDays($start, 7);
        $trainer = $this->trainer((int) $actor->id, 'API trainer', $start, null);
        $fields = $this->fields((int) $parent->id, $start, $end, [$trainer]);
        $this->assertSame(403, $reception->request('POST', self::URL, $fields)->status);
        $this->assertSame(419, $manager->request('POST', self::URL, $fields, ['csrf' => 'bad'])->status);
        foreach ([['capacity' => 0], ['trainerIds' => []], ['isActive' => 1], ['activityId' => '1'], ['monthlySalary' => '123']] as $invalid) {
            $this->assertSame(422, $manager->request('POST', self::URL, array_replace($fields, $invalid))->status);
        }
        $this->assertSame(0, DB::table('activity_groups')->count());

        $response = $manager->request('POST', self::URL, $fields);
        $this->assertWrite($response, 201, 'activities.group_created');
        $group = DB::table('activity_groups')->sole();
        $slot = DB::table('activity_group_schedules')->sole();
        $classIds = DB::table('activity_classes')->orderBy('occurrence_week')->pluck('id')->all();
        $this->assertCount(2, $classIds);
        $path = self::URL.'/'.$group->id;
        $expected = [
            'id' => (int) $group->id, 'activity' => ['id' => (int) $parent->id, 'name' => $parent->name],
            'name' => $fields['name'], 'capacity' => 12, 'startDate' => $start, 'endDate' => $end, 'isActive' => true,
        ];
        $detail = $expected + [
            'trainers' => [['employeeId' => $trainer, 'name' => 'API trainer', 'effectiveFrom' => $start, 'effectiveTo' => null]],
            'schedules' => [['slotKey' => $slot->slot_key, 'dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00', 'effectiveFrom' => $start, 'effectiveTo' => null]],
        ];
        $before = $this->snapshot();
        $this->assertSame([$expected], $this->data($reception->request('GET', self::URL))['items']);
        $response = $reception->request('GET', $path);
        $this->assertSame($detail, $this->data($response));
        foreach (['monthlySalary', 'classRate', '12345.67', '45678.90', '98765.43', 'phone', 'contractId', 'createdAt', 'updatedAt', 'classes', 'userId'] as $private) {
            $this->assertStringNotContainsString($private, $response->body);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(422, $manager->request('GET', $path.'?include=classes')->status);
        $this->assertSame(422, $manager->request('DELETE', $path.'?extra=1')->status);
        foreach (['0', '01', '-1', 'abc', PHP_INT_MAX.'0', '999999'] as $id) {
            $this->assertSame(404, $manager->request('GET', self::URL.'/'.$id)->status);
        }

        unset($fields['activityId']);
        $fields['isActive'] = false;
        $fields['capacity'] = null;
        $fields['schedules'][0] = ['slotKey' => $slot->slot_key, 'dayOfWeek' => 0, 'startTime' => '11:00', 'endTime' => '12:00'];
        $this->assertSame(403, $reception->request('PUT', $path, $fields)->status);
        $this->assertSame(403, $reception->request('DELETE', $path)->status);
        $this->assertSame(422, $manager->request('PUT', $path, $fields + ['activityId' => (int) $parent->id])->status);
        $this->assertWrite($manager->request('PUT', $path, $fields), 200, 'activities.group_updated');
        $this->assertSame($classIds, DB::table('activity_classes')->orderBy('occurrence_week')->pluck('id')->all());
        $changed = $this->data($manager->request('GET', $path));
        $this->assertNull($changed['capacity']);
        $this->assertFalse($changed['isActive']);
        $this->assertSame($slot->slot_key, $changed['schedules'][0]['slotKey']);
        $this->assertSame('11:00', $changed['schedules'][0]['startTime']);
        $this->assertWrite($manager->request('DELETE', $path), 200, 'activities.group_deleted');
        foreach (array_keys($before) as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
        }
        $this->assertSame(404, $manager->request('DELETE', $path)->status);
        $this->assertSame(404, $reception->request('GET', $path)->status);
        $this->assertSame(1, DB::table('employees')->where('id', $trainer)->count());
    }

    public function test_registered_start_and_slot_revisions_preserve_logical_identity_and_history(): void
    {
        $actor = $this->user('Groups.Final.Revisions');
        $manager = $this->browser($this->server());
        $this->assertSame(200, $manager->login($actor->username)->status);
        $clock = GroupCalendar::capture();
        $earlier = $this->futureSunday();
        $start = GroupCalendar::addDays($earlier, 7);
        $end = GroupCalendar::addDays($start, 13);
        $parent = $this->activityFixture('Final revision parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $otherParent = $this->activityFixture('Final revision other parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $trainer = $this->trainer((int) $actor->id, 'Final revision trainer', $earlier, null);
        $otherTrainer = $this->trainer((int) $actor->id, 'Final revision other trainer', $earlier, null);

        $fields = $this->fields((int) $parent->id, $start, $end, [$trainer]);
        $fields['capacity'] = null;
        $fields['schedules'][] = ['dayOfWeek' => 1, 'startTime' => '09:00', 'endTime' => '10:00'];
        $this->assertWrite($manager->request('POST', self::URL, $fields), 201, 'activities.group_created');
        $other = array_replace($fields, ['activityId' => (int) $otherParent->id, 'trainerIds' => [$otherTrainer], 'schedules' => [$fields['schedules'][0]]]);
        $this->assertWrite($manager->request('POST', self::URL, $other), 201, 'activities.group_created');
        $group = DB::table('activity_groups')->where('activity_id', $parent->id)->sole();
        $otherGroup = DB::table('activity_groups')->where('activity_id', $otherParent->id)->sole();
        $this->assertSame($group->name, $otherGroup->name);
        $this->assertNull($group->capacity);
        $slots = DB::table('activity_group_schedules')->where('group_id', $group->id)->orderBy('day_of_week')->get();
        $this->assertCount(2, $slots);
        $key = $slots[0]->slot_key;
        $removedKey = $slots[1]->slot_key;
        $original = DB::table('activity_classes')->where('group_id', $group->id)->orderBy('occurrence_week')->orderBy('slot_key')->get();
        $this->assertCount(4, $original);
        $path = self::URL.'/'.$group->id;
        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['startDate'] = $earlier;
        $fields['schedules'][0]['slotKey'] = $key;
        $fields['schedules'][1]['slotKey'] = $removedKey;

        // The proposed start is still future, before any actual or expected
        // operation. Existing original-week identities must survive the move.
        $this->assertWrite($manager->request('PUT', $path, $fields), 200, 'activities.group_updated');
        $this->assertSame($earlier, DB::table('activity_groups')->where('id', $group->id)->value('start_date'));
        $after = DB::table('activity_classes')->where('group_id', $group->id)->get();
        $this->assertCount(6, $after);
        foreach ($original as $class) {
            $current = $after->first(fn ($row) => $row->slot_key === $class->slot_key && $row->occurrence_week === $class->occurrence_week);
            $this->assertNotNull($current);
            $this->assertSame((int) $class->id, (int) $current->id);
            $this->assertSame($class->starts_at, $current->starts_at);
        }

        // Move one existing slot to a different future weekday, remove the
        // other, and introduce a truly new UUID in the same full replacement.
        $fields['schedules'] = [
            ['slotKey' => $key, 'dayOfWeek' => 2, 'startTime' => '11:00', 'endTime' => '12:00'],
            ['dayOfWeek' => 4, 'startTime' => '11:00', 'endTime' => '12:00'],
        ];
        $this->assertWrite($manager->request('PUT', $path, $fields), 200, 'activities.group_updated');
        $versions = DB::table('activity_group_schedules')->where('group_id', $group->id)->orderBy('day_of_week')->get();
        $this->assertCount(2, $versions);
        $this->assertSame($key, $versions[0]->slot_key);
        $newKey = $versions[1]->slot_key;
        $this->assertNotContains($newKey, [$key, $removedKey]);
        $this->assertSame(0, DB::table('activity_classes')->where('group_id', $group->id)->where('slot_key', $removedKey)->count());
        $classes = DB::table('activity_classes')->where('group_id', $group->id)->get();
        $this->assertCount(6, $classes);
        foreach ($classes as $class) {
            $this->assertContains($class->slot_key, [$key, $newKey]);
            $date = GroupCalendar::addDays($class->occurrence_week, $class->slot_key === $key ? 2 : 4);
            $this->assertSame($clock->resolve($date, '11:00')->format('Y-m-d H:i:s'), $class->starts_at);
            $this->assertSame($clock->resolve($date, '12:00')->format('Y-m-d H:i:s'), $class->ends_at);
            $this->assertSame(0, (int) $class->status);
            if ($class->slot_key === $key) {
                $previous = $after->first(fn ($row) => $row->slot_key === $key && $row->occurrence_week === $class->occurrence_week);
                $this->assertNotNull($previous);
                $this->assertSame((int) $previous->id, (int) $class->id);
            }
            $this->assertSame([$trainer], DB::table('activity_class_trainers')->where('class_id', $class->id)->pluck('employee_id')->map(static fn ($id): int => (int) $id)->all());
        }
        $fields['schedules'][1]['slotKey'] = $newKey;
        $before = $this->snapshot();
        $this->assertWrite($manager->request('PUT', $path, $fields), 200, 'activities.group_updated');
        $this->assertSame($before, $this->snapshot());

        // A cancelled class is a protected fact even while it is future.
        DB::table('activity_classes')->where('id', $classes->first()->id)->update(['status' => 2]);
        $before = $this->snapshot();
        $response = $manager->request('PUT', $path, array_replace($fields, ['startDate' => $start]));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('GROUP_HAS_DEPENDENCIES', $response->json()['errors']['code']);
        $this->assertSame($before, $this->snapshot());

        // Synthetic earlier operating history with no materialized classes:
        // moving the stored start forward would still erase expected history.
        $otherIds = DB::table('activity_classes')->where('group_id', $otherGroup->id)->pluck('id');
        DB::table('activity_class_trainers')->whereIn('class_id', $otherIds)->delete();
        DB::table('activity_classes')->where('group_id', $otherGroup->id)->delete();
        $past = GroupCalendar::addDays(GroupCalendar::occurrenceWeek($clock->today()), -7);
        DB::table('activity_groups')->where('id', $otherGroup->id)->update(['start_date' => $past]);
        DB::table('activity_group_schedules')->where('group_id', $otherGroup->id)->update(['effective_from' => $past]);
        DB::table('activity_group_trainers')->where('group_id', $otherGroup->id)->update(['effective_from' => $past]);
        $otherKey = DB::table('activity_group_schedules')->where('group_id', $otherGroup->id)->sole()->slot_key;
        unset($other['activityId']);
        $other['isActive'] = true;
        $other['schedules'][0]['slotKey'] = $otherKey;
        $before = $this->snapshot();
        $response = $manager->request('PUT', self::URL.'/'.$otherGroup->id, $other);
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('GROUP_HAS_DEPENDENCIES', $response->json()['errors']['code']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_read_filters_paging_period_projection_and_bounded_queries_are_read_only(): void
    {
        $actor = $this->user('Groups.Read.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $today = GroupCalendar::capture()->today();
        $past = GroupCalendar::addDays($today, -14);
        $expired = GroupCalendar::addDays($today, -1);
        $future = GroupCalendar::addDays($today, 14);
        $later = GroupCalendar::addDays($future, 14);
        $a = $this->activityFixture('First parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $b = $this->activityFixture('Second parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $first = $this->trainer((int) $actor->id, 'First current name', $past, null);
        $second = $this->trainer((int) $actor->id, 'Second current name', $past, null);
        $special = 'Fixture %_!\\,alpha';
        $current = $this->group((int) $a->id, $special, $past, null);
        $old = $this->group((int) $a->id, 'Expired', $past, $expired);
        $upcoming = $this->group((int) $b->id, $special, $future, $later, false);
        $key = (string) Str::uuid();
        $this->membership($current, $first, $past, $today);
        $this->membership($current, $second, $today, $future);
        $this->membership($current, $first, $future);
        $this->slot($current, $key, $past, $today, 0, '09:00:00', '10:00:00');
        $this->slot($current, $key, $today, $future, 2, '10:00:00', '11:00:00');
        $this->slot($current, $key, $future, null, 3, '11:00:00', '12:00:00');
        $this->membership($old, $first, $past);
        $this->slot($old, (string) Str::uuid(), $past);
        $this->membership($upcoming, $second, $future);
        $this->slot($upcoming, (string) Str::uuid(), $future);
        // Retained history and out-of-window membership do not match the
        // current/future membership filter, regardless of Employee status.
        $this->membership($upcoming, $first, $past, $today);
        $this->membership($upcoming, $first, GroupCalendar::addDays($later, 1));
        $before = $this->snapshot();
        $response = $browser->request('GET', self::URL.'/'.$current);
        $detail = $this->data($response);
        $this->assertSame([
            ['employeeId' => $second, 'name' => 'Second current name', 'effectiveFrom' => $today, 'effectiveTo' => $future],
            ['employeeId' => $first, 'name' => 'First current name', 'effectiveFrom' => $future, 'effectiveTo' => null],
        ], $detail['trainers']);
        $this->assertSame([
            ['slotKey' => $key, 'dayOfWeek' => 2, 'startTime' => '10:00', 'endTime' => '11:00', 'effectiveFrom' => $today, 'effectiveTo' => $future],
            ['slotKey' => $key, 'dayOfWeek' => 3, 'startTime' => '11:00', 'endTime' => '12:00', 'effectiveFrom' => $future, 'effectiveTo' => null],
        ], $detail['schedules']);
        $this->assertSame('3', $response->header('X-Test-Group-Reads'));
        $this->assertSame('1', $response->header('X-Test-Activity-Reads'));
        $this->assertSame('0', $response->header('X-Test-Group-Writes'));
        $detail = $this->data($browser->request('GET', self::URL.'/'.$old));
        $this->assertSame([$first], array_column($detail['trainers'], 'employeeId'));
        $this->assertCount(1, $detail['schedules']);

        foreach ([
            [[], [$upcoming, $old, $current]],
            [['search' => ''], [$upcoming, $old, $current]],
            [['search' => '%'], [$upcoming, $current]],
            [['search' => '_'], [$upcoming, $current]],
            [['search' => '!'], [$upcoming, $current]],
            [['search' => '\\'], [$upcoming, $current]],
            [['search' => ',alpha'], [$upcoming, $current]],
            [['search' => "' OR 1=1 --"], []],
            [['activityId' => (string) $a->id], [$old, $current]],
            [['trainerId' => (string) $first], [$current]],
            [['trainerId' => (string) $second], [$upcoming, $current]],
            [['isActive' => '0'], [$upcoming]],
            [['isActive' => '1'], [$old, $current]],
            [['trainerId' => (string) $second, 'isActive' => '1', 'search' => 'Fixture'], [$current]],
        ] as [$filter, $ids]) {
            $response = $browser->request('GET', self::URL.'?'.http_build_query(['filter' => $filter]));
            $data = $this->data($response);
            $this->assertSame($ids, array_column($data['items'], 'id'), json_encode($filter, JSON_UNESCAPED_UNICODE));
            $this->assertSame(['total' => count($ids), 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1], $data['pagination']);
            $this->assertSame($ids === [] ? '1' : '2', $response->header('X-Test-Group-Reads'));
            $this->assertSame($ids === [] ? '0' : '1', $response->header('X-Test-Activity-Reads'));
        }
        foreach (['id', '-id', 'name', '-name'] as $sort) {
            $expected = DB::table('activity_groups')->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc');
            if (str_contains($sort, 'name')) {
                $expected->orderBy('id');
            }
            $this->assertSame($expected->pluck('id')->all(), array_column($this->data($browser->request('GET', self::URL.'?sort='.$sort))['items'], 'id'));
        }
        $this->assertSame($before, $this->snapshot());
        foreach (['?include=activity', '?sort=name,id', '?filter[trainerId]=1,2', '?filter[activityId]=01', '?filter[isActive]=true', '?filter[search][]=x', '?page=0', '?perPage=0'] as $invalid) {
            $response = $browser->request('GET', self::URL.$invalid);
            $this->assertSame(422, $response->status, $invalid);
            $this->assertSame('0', $response->header('X-Test-Group-Reads'));
        }

        $rows = [];
        for ($i = 1; $i <= 120; $i++) {
            $rows[] = ['activity_id' => $a->id, 'name' => 'Synthetic read scale '.$i, 'start_date' => $future];
        }
        DB::table('activity_groups')->insert($rows);
        foreach ([['', 15, 1, 15], ['?perPage=500', 100, 1, 100], ['?perPage=100&page=002', 100, 2, 23]] as [$params, $size, $page, $count]) {
            $response = $browser->request('GET', self::URL.$params);
            $data = $this->data($response);
            $this->assertSame(['total' => 123, 'currentPage' => $page, 'perPage' => $size, 'lastPage' => (int) ceil(123 / $size)], $data['pagination']);
            $this->assertCount($count, $data['items']);
            $this->assertSame('2', $response->header('X-Test-Group-Reads'));
            $this->assertSame('1', $response->header('X-Test-Activity-Reads'));
        }
        $response = $browser->request('GET', self::URL.'?page='.PHP_INT_MAX.'&perPage='.PHP_INT_MAX);
        $this->assertSame(['items' => [], 'pagination' => ['total' => 123, 'currentPage' => PHP_INT_MAX, 'perPage' => 100, 'lastPage' => 2]], $this->data($response));
        $this->assertSame('1', $response->header('X-Test-Group-Reads'));
    }

    public function test_registered_selects_enforce_shared_readiness_and_return_all_eligible_options(): void
    {
        $actor = $this->user('Groups.Select.Manager');
        $staff = $this->user('Groups.Select.Reception', 'reception');
        $server = $this->server();
        $manager = $this->browser($server);
        $reception = $this->browser($server);
        $this->assertSame(200, $manager->login($actor->username)->status);
        $this->assertSame(200, $reception->login($staff->username)->status);
        $url = '/api/v1/selects?selects=groups,activeGroups,trainers';
        $empty = [
            ['label' => 'groups', 'options' => []], ['label' => 'activeGroups', 'options' => []], ['label' => 'trainers', 'options' => []],
        ];
        $this->assertSame($empty, $this->data($reception->request('GET', $url)));
        $today = GroupCalendar::capture()->today();
        $future = GroupCalendar::addDays($today, 14);
        $past = GroupCalendar::addDays($today, -14);
        $a = $this->activityFixture('Active parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $b = $this->activityFixture('Disabled parent', ['supports_subscription' => true, 'monthly_price' => '100.00', 'is_active' => false]);
        $c = $this->activityFixture('Hourly only');
        $upcoming = $this->group((int) $a->id, 'Upcoming', $future, null);
        $this->group((int) $a->id, 'Disabled', $future, null, false);
        $this->group((int) $a->id, 'Expired', $past, GroupCalendar::addDays($today, -1));
        $this->group((int) $b->id, 'Parent disabled', $future, null);
        $this->group((int) $c->id, 'Mode disabled', $future, null);
        $current = $this->trainer((int) $actor->id, 'Current eligible', $past, $today);
        $next = $this->trainer((int) $actor->id, 'Future eligible', $future, null);
        $expired = $this->trainer((int) $actor->id, 'Expired contract', $past, GroupCalendar::addDays($today, -1));
        $inactive = $this->trainer((int) $actor->id, 'Inactive trainer', $future, null);
        DB::table('employees')->where('id', $inactive)->update(['is_active' => 0]);
        $shift = $this->trainer((int) $actor->id, 'Shift employee', $future, null);
        DB::table('employees')->where('id', $shift)->update(['attendance_type' => 1]);
        $job = (int) DB::table('employees')->where('id', $shift)->value('job_id');
        DB::table('employees')->insert(['job_id' => $job, 'name' => 'Without contract', 'attendance_type' => 2]);
        $response = $reception->request('GET', $url);
        $data = $this->data($response);
        $this->assertCount(5, $data[0]['options']);
        $this->assertSame([['value' => $upcoming, 'label' => 'Active parent - Upcoming']], $data[1]['options']);
        $this->assertSame([['value' => $current, 'label' => 'Current eligible'], ['value' => $next, 'label' => 'Future eligible']], $data[2]['options']);
        $this->assertNotContains($expired, array_column($data[2]['options'], 'value'));
        $this->assertSame('3', $response->header('X-Test-Select-Reads'));
        $this->assertSame('1', $response->header('X-Test-Group-Ready-Checks'));
        $this->assertSame('0', $response->header('X-Test-Select-Has-Limit'));
        $this->assertSame(422, $manager->request('GET', '/api/v1/selects?selects=groups,groups')->status);
        $this->assertSame(422, $manager->request('GET', $url.'&page=1')->status);
        // Test growth beyond the old 200-row failure class without adding a
        // provider row cap. These are isolated read-only synthetic fixtures.
        $groups = $employees = [];
        for ($i = 1; $i <= 205; $i++) {
            $groups[] = ['activity_id' => $a->id, 'name' => 'Select scale '.$i, 'start_date' => $future];
            $employees[] = ['job_id' => $job, 'name' => 'Select eligible '.$i, 'attendance_type' => 2];
        }
        DB::table('activity_groups')->insert($groups);
        DB::table('employees')->insert($employees);
        $contracts = [];
        foreach (DB::table('employees')->where('name', 'like', 'Select eligible %')->pluck('id') as $id) {
            $contracts[] = ['employee_id' => $id, 'compensation_type' => 1, 'monthly_salary' => '45678.90', 'start_date' => $future, 'created_by_user_id' => $actor->id, 'created_at' => now(), 'updated_at' => now()];
        }
        DB::table('employment_contracts')->insert($contracts);
        $response = $manager->request('GET', $url);
        $data = $this->data($response);
        $this->assertCount(210, $data[0]['options']);
        $this->assertCount(206, $data[1]['options']);
        $this->assertCount(207, $data[2]['options']);
        $expectedGroups = DB::table('activity_groups as g')->join('activities as a', 'a.id', '=', 'g.activity_id')
            ->orderBy('g.name')->orderBy('a.name')->orderBy('g.id')
            ->get(['g.id', 'g.name', 'a.name as activity_name'])->map(static fn ($row): array => [
                'value' => (int) $row->id, 'label' => $row->activity_name.' - '.$row->name,
            ])->all();
        $this->assertSame($expectedGroups, $data[0]['options']);
        $this->assertSame(DB::table('employees')->whereIn('id', array_column($data[2]['options'], 'value'))
            ->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(static fn ($row): array => ['value' => (int) $row->id, 'label' => $row->name])->all(), $data[2]['options']);
        $this->assertSame('3', $response->header('X-Test-Select-Reads'));
        $this->assertSame('0', $response->header('X-Test-Select-Has-Limit'));
        $this->assertStringNotContainsString('45678.90', $response->body);

        // All permissions are checked before any provider/readiness query.
        $role = Role::create(['name' => 'Groups select writer', 'guard_name' => 'web']);
        $role->givePermissionTo('activities.groups.store');
        $writer = $this->user('Groups.Select.Writer', $role->name);
        $browser = $this->browser($server);
        $this->assertSame(200, $browser->login($writer->username)->status);
        $this->assertSame($data[2]['options'], $this->data($browser->request('GET', '/api/v1/selects?selects=trainers'))[0]['options']);
        foreach (['trainers,groups', 'groups,trainers', 'trainers,activeGroups'] as $keys) {
            $response = $browser->request('GET', '/api/v1/selects?selects='.$keys);
            $this->assertSame(403, $response->status);
            $this->assertSame('0', $response->header('X-Test-Select-Reads'));
            $this->assertSame('0', $response->header('X-Test-Group-Ready-Checks'));
        }
        $marker = DB::table('identity_feature_provisions')->where('feature_key', ActivitiesGroupsActivation::FEATURE_KEY)->sole();
        DB::table('identity_feature_provisions')->where('feature_key', ActivitiesGroupsActivation::FEATURE_KEY)->delete();
        try {
            $response = $manager->request('GET', $url);
            $this->assertSame(409, $response->status);
            $this->assertSame('IDENTITY_SEED_REQUIRED', $response->json()['errors']['code']);
            $this->assertSame('0', $response->header('X-Test-Select-Reads'));
            $this->assertSame(403, $browser->request('GET', '/api/v1/selects?selects=groups,trainers')->status);
        } finally {
            DB::table('identity_feature_provisions')->insert((array) $marker);
        }
        $this->assertSame(200, $manager->request('GET', $url)->status);
    }

    public function test_independent_permissions_activation_and_stale_sessions_guard_exact_routes(): void
    {
        $server = $this->server();
        $actor = $this->user('Groups.Access.Manager');
        $manager = $this->browser($server);
        $this->assertSame(200, $manager->login($actor->username)->status);
        $parent = $this->activityFixture('Boundary parent', ['supports_subscription' => true, 'monthly_price' => '100.00']);
        $start = $this->futureSunday();
        foreach (['index', 'show', 'store', 'update', 'delete'] as $capability) {
            $role = Role::create(['name' => 'Groups '.$capability, 'guard_name' => 'web']);
            $role->givePermissionTo('activities.groups.'.$capability);
            $user = $this->user('Groups.Only.'.$capability, $role->name);
            $browser = $this->browser($server);
            $this->assertSame(200, $browser->login($user->username)->status);
            $trainer = $this->trainer((int) $actor->id, 'Boundary '.$capability, $start, null);
            $fields = $this->fields((int) $parent->id, $start, $start, [$trainer]);
            $fields['name'] = 'Target '.$capability;
            $this->assertWrite($manager->request('POST', self::URL, $fields), 201, 'activities.group_created');
            $id = (int) DB::table('activity_groups')->where('name', $fields['name'])->value('id');
            $slot = DB::table('activity_group_schedules')->where('group_id', $id)->sole();
            $create = array_replace($fields, ['name' => 'Created '.$capability, 'schedules' => [['dayOfWeek' => 0, 'startTime' => '11:00', 'endTime' => '12:00']]]);
            $update = $fields;
            unset($update['activityId']);
            $update['name'] = 'Updated '.$capability;
            $update['isActive'] = true;
            $update['schedules'][0]['slotKey'] = $slot->slot_key;
            $path = self::URL.'/'.$id;
            foreach ([
                ['index', 'GET', self::URL, null, 200],
                ['show', 'GET', $path, null, 200],
                ['store', 'POST', self::URL, $create, 201],
                ['update', 'PUT', $path, $update, 200],
                ['delete', 'DELETE', $path, null, 200],
            ] as [$required, $method, $url, $body, $success]) {
                $response = $browser->request($method, $url, $body);
                $this->assertSame($required === $capability ? $success : 403, $response->status, $capability.' '.$required.' '.$response->body);
                if ($required !== $capability) {
                    $this->assertSame('0', $response->header('X-Test-Group-Reads'));
                    $this->assertSame('0', $response->header('X-Test-Group-Writes'));
                    $this->assertSame('0', $response->header('X-Test-Group-Ready-Checks'));
                    $this->assertArrayNotHasKey('data', $response->json());
                }
            }
            foreach (['show' => 'GET', 'update' => 'PUT', 'delete' => 'DELETE'] as $required => $method) {
                $response = $browser->request($method, self::URL.'/999999', $method === 'PUT' ? $update : null);
                $this->assertSame($required === $capability ? 404 : 403, $response->status);
            }
            $this->assertSame($capability === 'index' ? 200 : 403, $browser->request('GET', '/api/v1/selects?selects=groups,activeGroups')->status);
            $this->assertSame(in_array($capability, ['index', 'store', 'update'], true) ? 200 : 403, $browser->request('GET', '/api/v1/selects?selects=trainers')->status);

            $role->revokePermissionTo('activities.groups.'.$capability);
            $before = $this->snapshot();
            $this->assertSame(403, $browser->request('GET', self::URL)->status);
            $this->assertSame($before, $this->snapshot());
            DB::table('users')->where('id', $user->id)->increment('auth_version');
            $response = $browser->request('GET', self::URL);
            $this->assertSame(401, $response->status);
            $this->assertSame('0', $response->header('X-Test-Group-Reads'));
        }

        $expected = [
            'GET api/v1/activity-groups' => 'activities.groups.index',
            'GET api/v1/activity-groups/{group}' => 'activities.groups.show',
            'POST api/v1/activity-groups' => 'activities.groups.store',
            'PUT api/v1/activity-groups/{group}' => 'activities.groups.update',
            'DELETE api/v1/activity-groups/{group}' => 'activities.groups.delete',
        ];
        foreach (Route::getRoutes() as $route) {
            $key = $route->methods()[0].' '.$route->uri();
            if (! isset($expected[$key])) {
                continue;
            }
            foreach ([RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class, RequireActivityGroupsCapability::class.':'.$expected[$key]] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
            unset($expected[$key]);
        }
        $this->assertSame([], $expected);

        $marker = DB::table('identity_feature_provisions')->where('feature_key', ActivitiesGroupsActivation::FEATURE_KEY)->sole();
        DB::table('identity_feature_provisions')->where('feature_key', ActivitiesGroupsActivation::FEATURE_KEY)->delete();
        try {
            foreach ([['GET', self::URL, null], ['GET', self::URL.'/999999', null], ['POST', self::URL, []], ['PUT', self::URL.'/999999', []], ['DELETE', self::URL.'/999999', null]] as [$method, $url, $body]) {
                $response = $manager->request($method, $url, $body);
                $this->assertSame(409, $response->status);
                $this->assertSame('IDENTITY_SEED_REQUIRED', $response->json()['errors']['code']);
                $this->assertSame('0', $response->header('X-Test-Group-Reads'));
                $this->assertSame('0', $response->header('X-Test-Group-Writes'));
            }
        } finally {
            DB::table('identity_feature_provisions')->insert((array) $marker);
        }
    }

    private function data(AuthenticationHttpResponse $response): array
    {
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(['success', 'message', 'data'], array_keys($response->json()));
        $this->assertTrue($response->json()['success']);
        $this->assertSame('', $response->json()['message']);
        $this->assertStringContainsString('private', $response->header('Cache-Control') ?? '');
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');

        return $response->json()['data'];
    }

    private function assertWrite(AuthenticationHttpResponse $response, int $status, string $message): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame(['success' => true, 'message' => __($message), 'data' => []], $response->json());
        $this->assertStringContainsString('private', $response->header('Cache-Control') ?? '');
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $result;
    }

    private function futureSunday(): string
    {
        return GroupCalendar::firstWeekday(GroupCalendar::addDays(GroupCalendar::capture()->today(), 1), null, 0);
    }

    private function fields(int $activity, string $start, string $end, array $trainers): array
    {
        return ['activityId' => $activity, 'name' => 'Synthetic API group', 'capacity' => 12, 'startDate' => $start, 'endDate' => $end,
            'trainerIds' => $trainers, 'schedules' => [['dayOfWeek' => 0, 'startTime' => '09:00', 'endTime' => '10:00']]];
    }

    private function trainer(int $actor, string $name, string $start, ?string $end): int
    {
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic unrelated job '.$name]);
        $id = DB::table('employees')->insertGetId(['job_id' => $job, 'name' => $name, 'attendance_type' => 2]);
        DB::table('employment_contracts')->insert(['employee_id' => $id, 'compensation_type' => 3, 'monthly_salary' => '45678.90', 'class_rate' => '98765.43',
            'start_date' => $start, 'end_date' => $end, 'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    private function group(int $activity, string $name, string $start, ?string $end, bool $active = true): int
    {
        return (int) DB::table('activity_groups')->insertGetId(['activity_id' => $activity, 'name' => $name, 'start_date' => $start, 'end_date' => $end, 'is_active' => $active]);
    }

    private function membership(int $group, int $employee, string $from, ?string $to = null): void
    {
        DB::table('activity_group_trainers')->insert(['group_id' => $group, 'employee_id' => $employee, 'effective_from' => $from, 'effective_to' => $to]);
    }

    private function slot(int $group, string $key, string $from, ?string $to = null, int $day = 0, string $start = '09:00:00', string $end = '10:00:00'): void
    {
        DB::table('activity_group_schedules')->insert(['group_id' => $group, 'slot_key' => $key, 'day_of_week' => $day, 'start_time' => $start, 'end_time' => $end, 'effective_from' => $from, 'effective_to' => $to]);
    }
}

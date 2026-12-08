<?php

namespace Tests\Feature;

use App\Support\ApiResponse;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\Activities\Http\Middleware\RequireActivityClassesCapability;
use Modules\Activities\Support\GroupCalendar;
use Modules\Identity\Http\Middleware\RequireStaffSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;
use Modules\Identity\Models\Role;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\EmployeeHttpFixtures;

final class ClassesApiHttpTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures, AuthenticationRaceHarness, EmployeeHttpFixtures;

    private const URL = '/api/v1/activity-classes';

    private const RANGE = 'filter%5BdateFrom%5D=2027-01-03&filter%5BdateTo%5D=2027-01-09';

    private const INSPECT = ['headers' => ['X-Identity-Test-Inspect' => '1']];

    public function test_registered_calendar_pages_actual_and_expected_rows_without_domain_writes_or_private_data(): void
    {
        $actor = $this->user('Classes.Read.Reception', 'reception');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        [$activity, $group, $other, $trainers, $schedule, $slot] = $this->fixture();
        $moved = $this->ordinary($group, $schedule, $slot, '2027-05-01 06:00:00');
        $monday = $this->slot($group, 1);
        $wednesday = $this->slot($group, 3);
        $otherMonday = $this->slot($other, 1);
        $this->membership($group, $trainers[0], '2027-01-03', '2027-01-05');
        $this->membership($group, $trainers[1], '2027-01-05');
        $this->membership($other, $trainers[0], '2027-01-03');

        $early = $this->exceptional($other, '2027-01-03 05:00:00', 1);
        $tie = $this->exceptional($group, '2027-01-04 06:00:00', 0);
        foreach ([$moved, $early, $tie] as $id) {
            DB::table('activity_class_trainers')->insert(['class_id' => $id, 'employee_id' => $trainers[1]]);
        }
        $before = $this->snapshot();
        $base = self::URL.'?'.self::RANGE;

        $response = $browser->request('GET', $base, options: self::INSPECT);
        $all = $this->data($response, 8);
        $this->assertSame(['total' => 5, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1], $all['pagination']);
        $this->assertSame([$early, $tie, null, null, null], array_column($all['items'], 'id'));
        $this->assertSame([null, null, $monday, $otherMonday, $wednesday], array_column($all['items'], 'slotKey'));
        $this->assertSame([
            'id' => null,
            'activity' => ['id' => $activity, 'name' => 'Synthetic disabled calendar activity'],
            'group' => ['id' => $group, 'name' => 'Synthetic disabled calendar group'],
            'trainers' => [['id' => $trainers[0], 'name' => 'Synthetic trainer A']],
            'startsAt' => '2027-01-04T06:00:00Z',
            'endsAt' => '2027-01-04T07:00:00Z',
            'status' => null, 'isExceptional' => false, 'isMaterialized' => false,
            'slotKey' => $monday, 'occurrenceWeek' => '2027-01-03',
        ], $all['items'][2]);
        $this->assertSame([['id' => $trainers[1], 'name' => 'Synthetic trainer B']], $all['items'][4]['trainers']);
        $this->assertTrue($all['items'][1]['isExceptional']);
        $this->assertTrue($all['items'][1]['isMaterialized']);
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        foreach (['scheduleId', 'schedule_id', 'employee_id', 'phone', 'email', 'salary', 'monthlyPrice', 'hourlyRate', '12345.67', '45678.90', 'createdAt', 'updatedAt', 'created_at', 'userId', 'contractId'] as $private) {
            $this->assertStringNotContainsString($private, $response->body);
        }

        $items = [];
        foreach ([1, 2, 3] as $page) {
            $response = $browser->request('GET', $base.'&perPage=2&page='.$page);
            $data = $this->data($response);
            $this->assertLessThanOrEqual(8, (int) $response->header('X-Test-Class-Domain-Reads'));
            $this->assertSame(['total' => 5, 'currentPage' => $page, 'perPage' => 2, 'lastPage' => 3], $data['pagination']);
            array_push($items, ...$data['items']);
        }
        $this->assertSame($all['items'], $items);
        $this->assertSame(array_slice($items, 2), $this->data($browser->request('GET', $base.'&filter%5BisMaterialized%5D=0'), 5)['items']);
        $this->assertSame(array_slice($items, 0, 2), $this->data($browser->request('GET', $base.'&filter%5BisMaterialized%5D=1'), 3)['items']);
        $this->assertSame(array_slice($items, 2, 2), $this->data($browser->request('GET', $base.'&filter%5BtrainerId%5D='.$trainers[0]), 6)['items']);
        $this->assertSame([$items[0], $items[1], $items[4]], $this->data($browser->request('GET', $base.'&filter%5BtrainerId%5D='.$trainers[1]))['items']);
        $this->assertSame([$items[0]], $this->data($browser->request('GET', $base.'&filter%5Bstatus%5D=1'), 3)['items']);
        $this->assertSame([], $this->data($browser->request('GET', $base.'&filter%5Bstatus%5D=0&filter%5BisMaterialized%5D=0'), 0)['items']);
        $this->assertSame([], $this->data($browser->request('GET', $base.'&filter%5BisMaterialized%5D=1&filter%5BgroupId%5D='.PHP_INT_MAX), 1)['items']);
        $this->assertSame([], $this->data($browser->request('GET', $base.'&page='.PHP_INT_MAX), 5)['items']);

        $this->assertSame($items[0], $this->data($browser->request('GET', self::URL.'/'.$early), 2));
        $cancelled = $this->data($browser->request('GET', self::URL.'/'.$moved, options: self::INSPECT), 2);
        $this->assertSame(2, $cancelled['status']);
        $this->assertSame($slot, $cancelled['slotKey']);
        $this->assertSame('2027-01-03', $cancelled['occurrenceWeek']);
        $this->assertSame('2027-05-01T06:00:00Z', $cancelled['startsAt']);
        $this->assertSame([['id' => $trainers[1], 'name' => 'Synthetic trainer B']], $cancelled['trainers']);

        $this->assertSame($before, $this->snapshot());
    }

    public function test_registered_reads_enforce_independent_capabilities_live_sessions_readiness_and_exact_transport(): void
    {
        $server = $this->server();
        $manager = $this->browser($server);
        $actor = $this->user('Classes.Access.Manager');
        $this->assertSame(200, $manager->login($actor->username)->status);
        [, $group, , $trainers, $schedule, $slot] = $this->fixture();
        $this->membership($group, $trainers[0], '2027-01-03');
        $id = $this->ordinary($group, $schedule, $slot, '2027-01-03 06:00:00');
        $base = self::URL.'?'.self::RANGE;
        $detail = self::URL.'/'.$id;
        $before = $this->snapshot();
        $anonymous = $this->browser($server);
        $this->error($anonymous->request('GET', $base), 401, 0);
        $this->error($anonymous->request('GET', $detail), 401, 0);
        $this->error($manager->request('GET', $base, options: ['headers' => ['Origin' => 'https://untrusted.example.test']]), 403, 0);
        foreach (['index', 'show', 'store', 'synchronize'] as $capability) {
            $role = Role::create(['name' => 'Classes only '.$capability, 'guard_name' => 'web']);
            $role->givePermissionTo('activities.classes.'.$capability);
            $staff = $this->user('Classes.Only.'.$capability, $role->name);
            $browser = $this->browser($server);
            $this->assertSame(200, $browser->login($staff->username)->status);
            foreach (['index' => $base, 'show' => $detail] as $required => $path) {
                $response = $browser->request('GET', $path);
                if ($required === $capability) {
                    $this->data($response);
                } else {
                    $this->error($response, 403, 0);
                    $this->assertSame('0', $response->header('X-Test-Group-Ready-Checks'));
                }
            }
            $this->error($browser->request('GET', self::URL.'/999999'), $capability === 'show' ? 404 : 403, $capability === 'show' ? 1 : 0);
            $role->revokePermissionTo('activities.classes.'.$capability);
            $this->error($browser->request('GET', $base), 403, 0);
            DB::table('users')->where('id', $staff->id)->increment('auth_version');
            $this->error($browser->request('GET', $detail), 401, 0);
        }

        foreach ([
            self::URL, $base.'&page=1&%70age=2', $base.'&filter%5BgroupId%5D%5B%5D=1',
            $base.'&filter%5BtrainerId%5D=1%2C2', $base.'&filter%5Bstatus%5D=01', $base.'&sort=id',
            self::URL.'?filter%5BdateFrom%5D=2027-01-01&filter%5BdateTo%5D=2027-02-01',
            $base.'&filter%5BgroupId%5D=01', $base.'&page='.PHP_INT_MAX.'0', $detail.'?include=group',
        ] as $path) {
            $this->error($manager->request('GET', $path), 422, 0);
        }
        $this->error($manager->request('GET', $base, options: ['raw' => '{}']), 422, 0);
        $this->error($manager->request('GET', $detail, options: ['raw' => '{}']), 422, 0);
        $this->error($manager->request('GET', $base, options: ['headers' => ['X-HTTP-Method-Override' => 'GET']]), 422, 0);
        foreach (['0', '01', '-1', 'abc', PHP_INT_MAX.'0'] as $invalid) {
            $this->error($manager->request('GET', self::URL.'/'.$invalid), 404, 0);
        }

        $marker = DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassesActivation::FEATURE_KEY)->sole();
        DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassesActivation::FEATURE_KEY)->delete();
        try {
            foreach ([$base, self::URL.'/999999'] as $path) {
                $response = $manager->request('GET', $path, options: self::INSPECT);
                $this->error($response, 409, 0);
                $this->assertSame('IDENTITY_SEED_REQUIRED', $response->json()['errors']['code']);
                $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
            }
        } finally {
            DB::table('identity_feature_provisions')->insert((array) $marker);
        }
        $this->data($manager->request('GET', $detail), 2);
        $this->assertSame($before, $this->snapshot());

        $expected = [
            'GET api/v1/activity-classes' => 'activities.classes.index',
            'GET api/v1/activity-classes/{class}' => 'activities.classes.show',
            'POST api/v1/activity-classes' => 'activities.classes.store',
            'POST api/v1/activity-groups/{group}/synchronize' => 'activities.classes.synchronize',
        ];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'api/v1/activity-classes') && $route->uri() !== 'api/v1/activity-groups/{group}/synchronize') {
                continue;
            }
            $key = $route->methods()[0].' '.$route->uri();
            $this->assertArrayHasKey($key, $expected);
            $this->assertSame(str_starts_with($key, 'GET ') ? ['GET', 'HEAD'] : ['POST'], $route->methods());
            foreach ([RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class, RequireActivityClassesCapability::class.':'.$expected[$key]] as $middleware) {
                $this->assertContains($middleware, $route->gatherMiddleware());
            }
            unset($expected[$key]);
        }
        $this->assertSame([], $expected);
    }

    public function test_registered_calendar_limit_is_explicit_and_narrowing_preserves_exact_total(): void
    {
        $actor = $this->user('Classes.Limit.Reception', 'reception');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        [$activity, $group, , $trainers] = $this->fixture();
        $this->membership($group, $trainers[0], '2027-01-03');
        $groups = [];
        for ($i = 0; $i < 500; $i++) {
            $groups[] = ['activity_id' => $activity, 'name' => 'Synthetic native limit '.$i, 'start_date' => '2027-01-03'];
        }
        DB::table('activity_groups')->insert($groups);
        $slots = [];
        foreach (DB::table('activity_groups')->where('name', 'like', 'Synthetic native limit %')->pluck('id') as $id) {
            $slots[] = [
                'group_id' => $id, 'slot_key' => (string) Str::uuid(), 'day_of_week' => 0,
                'start_time' => '08:00:00', 'end_time' => '09:00:00', 'effective_from' => '2027-01-03',
            ];
        }
        DB::table('activity_group_schedules')->insert($slots);

        $base = self::URL.'?'.self::RANGE.'&filter%5BisMaterialized%5D=0';
        $before = $this->snapshot();
        $response = $browser->request('GET', $base, options: self::INSPECT);
        $this->error($response, 409, 1);
        $this->assertSame('CLASS_CALENDAR_LIMIT', $response->json()['errors']['code']);
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $narrow = $this->data($browser->request('GET', $base.'&filter%5BgroupId%5D='.$group), 5);
        $this->assertSame(['total' => 1, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1], $narrow['pagination']);
        $this->assertNull($narrow['items'][0]['id']);
        $this->assertSame($before, $this->snapshot());
    }

    public function test_registered_materialization_inserts_exact_missing_identity_and_replays_unchanged(): void
    {
        $role = Role::create(['name' => 'Classes materialize only', 'guard_name' => 'web']);
        $role->givePermissionTo('activities.classes.store');
        $actor = $this->user('Classes.Materialize.Only', $role->name);
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($browser->timeMs, 1000)), config('app.business_timezone'));
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $end = GroupCalendar::addDays($start, 14);
        [$group, $trainer, $schedule, $slot] = $this->writeFixture((int) $actor->id, $start, $end);
        $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $start];
        $before = $this->snapshot();
        $this->error($browser->request('POST', self::URL, $fields + ['startsAt' => '2027-01-03T09:00:00Z']), 422, 0);
        $this->error($browser->request('POST', self::URL.'?extra=1', $fields), 422, 0);
        $this->error($browser->request('POST', self::URL, $fields, ['csrf' => 'bad']), 419, 0);
        $this->error($browser->request('POST', self::URL, array_replace($fields, ['groupId' => PHP_INT_MAX])), 404, 1);
        $response = $browser->request('POST', self::URL, array_replace($fields, ['slotKey' => (string) Str::uuid()]));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('CLASS_OCCURRENCE_UNAVAILABLE', $response->json()['errors']['code']);
        $response = $browser->request('POST', self::URL, array_replace($fields, ['occurrenceWeek' => GroupCalendar::addDays($start, 21)]));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('CLASS_OCCURRENCE_UNAVAILABLE', $response->json()['errors']['code']);
        $this->assertSame($before, $this->snapshot());

        $response = $browser->request('POST', self::URL, $fields, self::INSPECT);
        $created = $this->writeData($response, 201, 'activities.class_created');
        $class = DB::table('activity_classes')->sole();
        $id = (int) $class->id;
        $this->assertSame(['id' => $id, 'created' => true], $created);
        $interval = $clock->interval($start, '09:00', '10:00');
        $this->assertSame($group, (int) $class->group_id);
        $this->assertSame($schedule, (int) $class->schedule_id);
        $this->assertSame($slot, $class->slot_key);
        $this->assertSame($start, $class->occurrence_week);
        $this->assertSame($interval['startsAt']->format('Y-m-d H:i:s'), $class->starts_at);
        $this->assertSame($interval['endsAt']->format('Y-m-d H:i:s'), $class->ends_at);
        $this->assertSame(0, (int) $class->status);
        $this->assertSame(0, (int) $class->is_exceptional);
        $this->assertSame([$trainer], DB::table('activity_class_trainers')->where('class_id', $id)->pluck('employee_id')->map(fn ($value) => (int) $value)->all());
        $this->assertSame('1', $response->header('X-Test-Class-Writes'));
        $this->assertSame('1', $response->header('X-Test-Class-Trainer-Writes'));
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        $after = $this->snapshot();
        foreach (array_diff(array_keys($before), ['activity_classes', 'activity_class_trainers']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame(['id' => $id, 'created' => false], $this->writeData($browser->request('POST', self::URL, $fields), 200, 'activities.class_already_materialized'));
        $this->assertSame($after, $this->snapshot());
        $this->error($browser->request('GET', self::URL.'/'.$id), 403, 0);
        $this->error($browser->request('POST', '/api/v1/activity-groups/'.$group.'/synchronize'), 403, 0);

        // A retained moved/cancelled identity outside the current window
        // remains a replay even after its configured trainer is ineligible.
        $moved = GroupCalendar::addDays($end, 90);
        DB::table('activity_classes')->where('id', $id)->update([
            'starts_at' => $moved.' 06:00:00', 'ends_at' => $moved.' 07:00:00', 'status' => 2,
        ]);
        DB::table('employees')->where('id', $trainer)->update(['is_active' => false]);
        $beforeReplay = $this->snapshot();
        $response = $browser->request('POST', self::URL, $fields, self::INSPECT);
        $this->assertSame(['id' => $id, 'created' => false], $this->writeData($response, 200, 'activities.class_already_materialized'));
        $this->assertSame('0', $response->header('X-Test-Group-Writes'));
        $this->assertSame($beforeReplay, $this->snapshot());
        $response = $browser->request('POST', self::URL, array_replace($fields, ['occurrenceWeek' => GroupCalendar::addDays($start, 7)]));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('TRAINER_NOT_ELIGIBLE', $response->json()['errors']['code']);
        $this->assertSame($beforeReplay, $this->snapshot());
    }

    public function test_registered_synchronization_is_atomic_counts_only_missing_and_preserves_retained_facts(): void
    {
        $role = Role::create(['name' => 'Classes synchronize only', 'guard_name' => 'web']);
        $role->givePermissionTo('activities.classes.synchronize');
        $actor = $this->user('Classes.Sync.Only', $role->name);
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($browser->timeMs, 1000)), config('app.business_timezone'));
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $end = GroupCalendar::addDays($start, 14);
        [$group, $trainer, $schedule, $slot, $activity] = $this->writeFixture((int) $actor->id, $start, $end);
        $path = '/api/v1/activity-groups/'.$group.'/synchronize';
        $moved = GroupCalendar::addDays($end, 90);
        $existing = DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => $start,
            'starts_at' => $moved.' 06:00:00', 'ends_at' => $moved.' 07:00:00', 'status' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('activity_class_trainers')->insert(['class_id' => $existing, 'employee_id' => $trainer, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('employment_contracts')->where('employee_id', $trainer)->update(['end_date' => GroupCalendar::addDays($end, -1)]);
        $before = $this->snapshot();
        $this->error($browser->request('POST', $path, []), 422, 0);
        $this->error($browser->request('POST', $path, options: ['raw' => '{}']), 422, 0);
        $this->error($browser->request('POST', $path.'?dateFrom='.$start), 422, 0);
        $this->error($browser->request('POST', self::URL, ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $start]), 403, 0);
        $response = $browser->request('POST', $path);
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('TRAINER_CONTRACT_NOT_COVERED', $response->json()['errors']['code']);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('0', $response->header('X-Test-Group-Writes'));

        DB::table('employment_contracts')->where('employee_id', $trainer)->update(['end_date' => null]);
        $other = DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity, 'name' => 'Synthetic conflicting actual group',
            'start_date' => $start, 'end_date' => $end, 'is_active' => false,
        ]);
        $interval = $clock->interval($end, '09:30', '10:30');
        $blocking = DB::table('activity_classes')->insertGetId([
            'group_id' => $other, 'is_exceptional' => true,
            'starts_at' => $interval['startsAt']->format('Y-m-d H:i:s'), 'ends_at' => $interval['endsAt']->format('Y-m-d H:i:s'),
        ]);
        DB::table('activity_class_trainers')->insert(['class_id' => $blocking, 'employee_id' => $trainer]);
        $before = $this->snapshot();
        $response = $browser->request('POST', $path, options: self::INSPECT);
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('TRAINER_SCHEDULE_CONFLICT', $response->json()['errors']['code']);
        $this->assertSame('0', $response->header('X-Test-Group-Writes'));
        $this->assertSame($before, $this->snapshot());

        DB::table('activity_classes')->where('id', $blocking)->update(['status' => 2]);
        $oldClass = DB::table('activity_classes')->where('id', $existing)->first();
        $oldLink = DB::table('activity_class_trainers')->where('class_id', $existing)->first();
        $oldOther = DB::table('activity_classes')->where('id', $blocking)->first();
        $before = $this->snapshot();
        $response = $browser->request('POST', $path, options: self::INSPECT);
        $this->assertSame([
            'groupId' => $group, 'dateFrom' => $start, 'dateTo' => $end,
            'expectedCount' => 3, 'existingCount' => 1, 'createdCount' => 2,
        ], $this->writeData($response, 200, 'activities.classes_synchronized'));
        $this->assertSame('1', $response->header('X-Test-Class-Writes'));
        $this->assertSame('1', $response->header('X-Test-Class-Trainer-Writes'));
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $this->assertSame($start, $oldClass->occurrence_week);
        $this->assertEquals($oldClass, DB::table('activity_classes')->where('id', $existing)->first());
        $this->assertEquals($oldLink, DB::table('activity_class_trainers')->where('class_id', $existing)->first());
        $this->assertEquals($oldOther, DB::table('activity_classes')->where('id', $blocking)->first());
        $this->assertSame([$start, GroupCalendar::addDays($start, 7), $end], DB::table('activity_classes')->where('group_id', $group)->orderBy('occurrence_week')->pluck('occurrence_week')->all());
        $this->assertSame(4, DB::table('activity_class_trainers')->count());
        $after = $this->snapshot();
        foreach (array_diff(array_keys($before), ['activity_classes', 'activity_class_trainers']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        DB::table('employees')->where('id', $trainer)->update(['is_active' => false]);
        $beforeNoop = $this->snapshot();
        $response = $browser->request('POST', $path);
        $this->assertSame([
            'groupId' => $group, 'dateFrom' => $start, 'dateTo' => $end,
            'expectedCount' => 3, 'existingCount' => 3, 'createdCount' => 0,
        ], $this->writeData($response, 200, 'activities.classes_synchronized'));
        $this->assertSame('0', $response->header('X-Test-Group-Writes'));
        $this->assertSame($beforeNoop, $this->snapshot());

        $past = GroupCalendar::addDays($clock->today(), -1);
        $expired = DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity, 'name' => 'Synthetic expired sync group', 'start_date' => $past, 'end_date' => $past,
        ]);
        $before = $this->snapshot();
        $response = $browser->request('POST', '/api/v1/activity-groups/'.$expired.'/synchronize');
        $this->assertSame([
            'groupId' => $expired, 'dateFrom' => null, 'dateTo' => null,
            'expectedCount' => 0, 'existingCount' => 0, 'createdCount' => 0,
        ], $this->writeData($response, 200, 'activities.classes_synchronized'));
        $this->assertSame('0', $response->header('X-Test-Group-Writes'));
        $this->assertSame($before, $this->snapshot());
    }

    public function test_registered_rolling_sync_skips_elapsed_starts_and_inactivity_without_backfill(): void
    {
        $actor = $this->user('Classes.Rolling.Manager');
        $server = $this->server();
        $browser = $this->browser($server, false);
        $browser->timeMs = (new DateTimeImmutable('2027-01-03T07:00:00Z'))->getTimestamp() * 1000;
        $this->assertSame(204, $browser->handshake()->status);
        $this->assertSame(200, $browser->login($actor->username)->status);
        [$group, $trainer, $schedule, $slot] = $this->writeFixture((int) $actor->id, '2026-12-27', null);
        $job = DB::table('employees')->where('id', $trainer)->value('job_id');
        $trainers = [$trainer];
        foreach ([2, 3] as $type) {
            $employee = (int) DB::table('employees')->insertGetId([
                'job_id' => $job, 'name' => 'Synthetic rolling trainer '.$type, 'attendance_type' => 2,
            ]);
            DB::table('employment_contracts')->insert([
                'employee_id' => $employee, 'compensation_type' => $type,
                'monthly_salary' => $type === 2 ? null : '100.00', 'class_rate' => '10.00',
                'start_date' => '2026-12-27', 'end_date' => null, 'created_by_user_id' => $actor->id,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->membership($group, $employee, '2026-12-27');
            $trainers[] = $employee;
        }
        sort($trainers, SORT_NUMERIC);
        $past = DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => '2026-12-27',
            'starts_at' => '2026-12-27 07:00:00', 'ends_at' => '2026-12-27 08:00:00', 'status' => 2,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('activity_class_trainers')->insert(['class_id' => $past, 'employee_id' => $trainer, 'created_at' => now(), 'updated_at' => now()]);
        $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => '2026-12-27'];
        $before = $this->snapshot();
        $this->assertSame(['id' => (int) $past, 'created' => false], $this->writeData($browser->request('POST', self::URL, $fields), 200, 'activities.class_already_materialized'));
        // Strict future: 09:00 local exactly equals the captured instant.
        $response = $browser->request('POST', self::URL, array_replace($fields, ['occurrenceWeek' => '2027-01-03']));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('CLASS_OCCURRENCE_UNAVAILABLE', $response->json()['errors']['code']);
        $this->assertSame($before, $this->snapshot());

        $path = '/api/v1/activity-groups/'.$group.'/synchronize';
        $firstWeeks = ['2027-01-10', '2027-01-17', '2027-01-24', '2027-01-31', '2027-02-07', '2027-02-14', '2027-02-21', '2027-02-28'];
        $this->assertSame([
            'groupId' => $group, 'dateFrom' => '2027-01-03', 'dateTo' => '2027-03-03',
            'expectedCount' => 8, 'existingCount' => 0, 'createdCount' => 8,
        ], $this->writeData($browser->request('POST', $path), 200, 'activities.classes_synchronized'));
        $this->assertSame(['2026-12-27', ...$firstWeeks], DB::table('activity_classes')->orderBy('occurrence_week')->pluck('occurrence_week')->all());
        $classRows = DB::table('activity_classes')->orderBy('id')->get()->all();
        $linkRows = DB::table('activity_class_trainers')->orderBy('id')->get()->all();
        $this->assertCount(25, $linkRows);
        foreach ($classRows as $class) {
            if ((int) $class->id === (int) $past) {
                continue;
            }
            $this->assertSame($trainers, DB::table('activity_class_trainers')->where('class_id', $class->id)->orderBy('employee_id')->pluck('employee_id')->map(fn ($id) => (int) $id)->all());
        }
        $after = $this->snapshot();
        foreach (array_diff(array_keys($before), ['activity_classes', 'activity_class_trainers']) as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame([
            'groupId' => $group, 'dateFrom' => '2027-01-03', 'dateTo' => '2027-03-03',
            'expectedCount' => 8, 'existingCount' => 8, 'createdCount' => 0,
        ], $this->writeData($browser->request('POST', $path), 200, 'activities.classes_synchronized'));
        $this->assertSame($after, $this->snapshot());

        // Advance the guarded native request clock and establish a fresh
        // authenticated session rather than bypassing idle/absolute expiry.
        $later = $this->browser($server, false);
        $later->timeMs = (new DateTimeImmutable('2027-05-02T06:00:00Z'))->getTimestamp() * 1000;
        $this->assertSame(204, $later->handshake()->status);
        $this->assertSame(200, $later->login($actor->username)->status);
        $response = $later->request('POST', self::URL, array_replace($fields, ['occurrenceWeek' => '2027-03-14']));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('CLASS_OCCURRENCE_UNAVAILABLE', $response->json()['errors']['code']);
        $this->assertSame($after, $this->snapshot());
        $this->assertSame([
            'groupId' => $group, 'dateFrom' => '2027-05-02', 'dateTo' => '2027-06-30',
            'expectedCount' => 8, 'existingCount' => 0, 'createdCount' => 8,
        ], $this->writeData($later->request('POST', $path), 200, 'activities.classes_synchronized'));
        $secondWeeks = ['2027-05-09', '2027-05-16', '2027-05-23', '2027-05-30', '2027-06-06', '2027-06-13', '2027-06-20', '2027-06-27'];
        $this->assertSame(['2026-12-27', ...$firstWeeks, ...$secondWeeks], DB::table('activity_classes')->orderBy('occurrence_week')->pluck('occurrence_week')->all());
        $this->assertEquals($classRows, DB::table('activity_classes')->whereIn('id', array_column($classRows, 'id'))->orderBy('id')->get()->all());
        $this->assertEquals($linkRows, DB::table('activity_class_trainers')->whereIn('id', array_column($linkRows, 'id'))->orderBy('id')->get()->all());
        $this->assertSame(49, DB::table('activity_class_trainers')->count());
        $final = $this->snapshot();
        foreach (array_diff(array_keys($after), ['activity_classes', 'activity_class_trainers']) as $table) {
            $this->assertSame($after[$table], $final[$table], $table);
        }
    }

    public function test_registered_missing_writes_refuse_foreign_slots_and_recurring_conflicts_atomically(): void
    {
        $actor = $this->user('Classes.Recurring.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($browser->timeMs, 1000)), config('app.business_timezone'));
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $end = GroupCalendar::addDays($start, 7);
        [$group, $trainer, , $slot, $activity] = $this->writeFixture((int) $actor->id, $start, $end);
        $other = (int) DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity, 'name' => 'Synthetic other recurring owner', 'start_date' => $end,
            'end_date' => $end, 'is_active' => false,
        ]);
        $otherSlot = (string) Str::uuid();
        DB::table('activity_group_schedules')->insert([
            'group_id' => $other, 'slot_key' => $otherSlot, 'day_of_week' => 0,
            'start_time' => '09:30:00', 'end_time' => '10:30:00', 'effective_from' => $end,
        ]);
        $this->membership($other, $trainer, $end);
        $path = '/api/v1/activity-groups/'.$group.'/synchronize';
        $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $end];
        $before = $this->snapshot();
        $response = $browser->request('POST', self::URL, array_replace($fields, ['slotKey' => $otherSlot]));
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('CLASS_OCCURRENCE_UNAVAILABLE', $response->json()['errors']['code']);
        foreach ([[$path, null], [self::URL, $fields]] as [$url, $body]) {
            $response = $browser->request('POST', $url, $body);
            $this->assertSame(409, $response->status, $response->body);
            $this->assertSame('TRAINER_SCHEDULE_CONFLICT', $response->json()['errors']['code']);
            $this->assertSame('0', $response->header('X-Test-Group-Writes'));
            $this->assertSame($before, $this->snapshot());
        }
        // The first occurrence has no conflict despite the later template.
        $this->assertTrue($this->writeData($browser->request('POST', self::URL, array_replace($fields, ['occurrenceWeek' => $start])), 201, 'activities.class_created')['created']);
        $this->assertSame(1, DB::table('activity_classes')->count());
        $after = $this->snapshot();
        $response = $browser->request('POST', $path);
        $this->assertSame(409, $response->status, $response->body);
        $this->assertSame('TRAINER_SCHEDULE_CONFLICT', $response->json()['errors']['code']);
        $this->assertSame($after, $this->snapshot());
    }

    public function test_registered_missing_writes_fail_closed_on_cairo_dst_gap_but_replay_existing_id(): void
    {
        // The native HTTP harness uses real cookie Max-Age semantics.
        // Select a future Cairo midnight gap so a synthetic past clock
        // cannot expire freshly issued session/CSRF cookies on the runner.
        $this->assertSame('Africa/Cairo', config('app.business_timezone'));
        $now = time();
        $zone = new DateTimeZone('Africa/Cairo');
        $transitions = $zone->getTransitions($now, $now + 2 * 366 * 86400);
        $this->assertIsArray($transitions);
        $previousOffset = null;
        $gapDate = null;
        foreach ($transitions as $transition) {
            if ($previousOffset !== null && $transition['offset'] - $previousOffset >= 3600
                && $transition['ts'] > $now + 7 * 86400
                && gmdate('H:i:s', $transition['ts'] + $previousOffset) === '00:00:00') {
                $gapDate = gmdate('Y-m-d', $transition['ts'] + $previousOffset);
                break;
            }
            $previousOffset = $transition['offset'];
        }
        $this->assertNotNull($gapDate, 'A future Cairo midnight DST gap is required, not a skipped test.');
        $this->assertSame(5, GroupCalendar::weekday($gapDate));
        $start = GroupCalendar::addDays($gapDate, -4);
        $week = GroupCalendar::occurrenceWeek($gapDate);
        $moved = GroupCalendar::addDays($gapDate, 7);
        $reference = new DateTimeImmutable($start.'T08:00:00Z');
        $this->assertGreaterThan($now, $reference->getTimestamp());

        $actor = $this->user('Classes.Dst.Manager');
        $browser = $this->browser($this->server(), false);
        $browser->timeMs = $reference->getTimestamp() * 1000;
        $this->assertSame(204, $browser->handshake()->status);
        $this->assertArrayHasKey('XSRF-TOKEN', $browser->cookies);
        $this->assertArrayHasKey(config('session.cookie'), $browser->cookies);
        $login = $browser->login($actor->username);
        $this->assertSame(200, $login->status, $login->body);
        [$group, $trainer, $schedule, $slot] = $this->writeFixture((int) $actor->id, $start, $gapDate);
        DB::table('activity_group_schedules')->where('id', $schedule)->update([
            'day_of_week' => 5, 'start_time' => '00:15:00', 'end_time' => '00:45:00',
        ]);
        $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $week];
        $before = $this->snapshot();
        foreach ([[self::URL, $fields], ['/api/v1/activity-groups/'.$group.'/synchronize', null]] as [$url, $body]) {
            $response = $browser->request('POST', $url, $body);
            $this->assertSame(409, $response->status, $response->body);
            $this->assertSame('GROUP_LOCAL_TIME_CONFLICT', $response->json()['errors']['code']);
            $this->assertSame('0', $response->header('X-Test-Group-Writes'));
            $this->assertSame($before, $this->snapshot());
        }
        $existing = (int) DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => $week,
            'starts_at' => $moved.' 06:00:00', 'ends_at' => $moved.' 07:00:00', 'status' => 2,
        ]);
        DB::table('activity_class_trainers')->insert(['class_id' => $existing, 'employee_id' => $trainer]);
        $beforeReplay = $this->snapshot();
        $this->assertSame(['id' => $existing, 'created' => false], $this->writeData($browser->request('POST', self::URL, $fields), 200, 'activities.class_already_materialized'));
        $this->assertSame($beforeReplay, $this->snapshot());
    }

    public function test_registered_four_route_security_matrix_rejects_before_readiness_and_target(): void
    {
        $actor = $this->user('Classes.Security.Manager');
        $server = $this->server();
        $manager = $this->browser($server);
        $this->assertSame(200, $manager->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($manager->timeMs, 1000)), config('app.business_timezone'));
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        [$group, $trainer, $schedule, $slot] = $this->writeFixture((int) $actor->id, $start, $start);
        $interval = $clock->interval($start, '09:00', '10:00');
        $id = (int) DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => $start,
            'starts_at' => $interval['startsAt']->format('Y-m-d H:i:s'),
            'ends_at' => $interval['endsAt']->format('Y-m-d H:i:s'), 'status' => 2,
        ]);
        DB::table('activity_class_trainers')->insert(['class_id' => $id, 'employee_id' => $trainer]);
        $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $start];
        $sync = '/api/v1/activity-groups/'.$group.'/synchronize';
        $routes = [
            'index' => ['GET', self::URL.'?filter%5BdateFrom%5D='.$start.'&filter%5BdateTo%5D='.$start, null],
            'show' => ['GET', self::URL.'/'.$id, null],
            'store' => ['POST', self::URL, $fields],
            'synchronize' => ['POST', $sync, null],
        ];
        $missing = [
            'index' => $routes['index'],
            'show' => ['GET', self::URL.'/'.PHP_INT_MAX, null],
            'store' => ['POST', self::URL, array_replace($fields, ['groupId' => PHP_INT_MAX])],
            'synchronize' => ['POST', '/api/v1/activity-groups/'.PHP_INT_MAX.'/synchronize', null],
        ];
        $anonymous = $this->browser($server);
        $before = $this->snapshot();
        foreach ($routes as [$method, $path, $body]) {
            $this->securityError($anonymous->request($method, $path, $body, self::INSPECT), 401, 0);
        }

        $browsers = [];
        foreach (array_keys($routes) as $granted) {
            $role = Role::create(['name' => 'Class security '.$granted, 'guard_name' => 'web']);
            $role->givePermissionTo('activities.classes.'.$granted);
            $staff = $this->user('Classes.Security.'.$granted, $role->name);
            $browser = $this->browser($server);
            $this->assertSame(200, $browser->login($staff->username)->status);
            $browsers[$granted] = $browser;
            foreach ($routes as $required => [$method, $path, $body]) {
                $response = $browser->request($method, $path, $body, self::INSPECT);
                if ($required !== $granted) {
                    $this->securityError($response, 403, 0);
                    [$missingMethod, $missingPath, $missingBody] = $missing[$required];
                    $this->securityError($browser->request($missingMethod, $missingPath, $missingBody, self::INSPECT), 403, 0);

                    continue;
                }
                if ($required === 'store') {
                    $this->assertSame(['id' => $id, 'created' => false], $this->writeData($response, 200, 'activities.class_already_materialized'));
                } elseif ($required === 'synchronize') {
                    $this->assertSame([
                        'groupId' => $group, 'dateFrom' => $start, 'dateTo' => $start,
                        'expectedCount' => 1, 'existingCount' => 1, 'createdCount' => 0,
                    ], $this->writeData($response, 200, 'activities.classes_synchronized'));
                } else {
                    $data = $this->data($response);
                    $this->assertSame($id, $required === 'show' ? $data['id'] : $data['items'][0]['id']);
                }
                $this->assertSame('0', $response->header('X-Test-Group-Writes'));
                $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
                $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
            }
        }

        foreach (['store', 'synchronize'] as $required) {
            [$method, $path, $body] = $routes[$required];
            $this->securityError($manager->request($method, $path, $body, ['csrf' => 'bad', ...self::INSPECT]), 419, 0);
        }
        $this->securityError($manager->request('POST', self::URL, options: ['raw' => '{"groupId":', ...self::INSPECT]), 400);
        $this->securityError($manager->request('POST', $sync, [], self::INSPECT), 422);
        $this->securityError($manager->request('POST', self::URL, $fields + ['status' => 0], self::INSPECT), 422);
        foreach (['show', 'store', 'synchronize'] as $required) {
            [$method, $path, $body] = $missing[$required];
            $response = $manager->request($method, $path, $body, self::INSPECT);
            $this->error($response, 404, 1);
            $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        }

        // Missing prerequisites cannot leak target existence or allow a role
        // with another capability through the admission boundary.
        foreach (['activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1'] as $key) {
            $marker = DB::table('identity_feature_provisions')->where('feature_key', $key)->sole();
            DB::table('identity_feature_provisions')->where('feature_key', $key)->delete();
            try {
                foreach ($missing as $required => [$method, $path, $body]) {
                    $response = $manager->request($method, $path, $body, self::INSPECT);
                    $this->securityError($response, 409);
                    $this->assertSame('IDENTITY_SEED_REQUIRED', $response->json()['errors']['code']);
                    $wrong = $required === 'index' ? $browsers['show'] : $browsers['index'];
                    $this->securityError($wrong->request($method, $path, $body, self::INSPECT), 403, 0);
                }
            } finally {
                DB::table('identity_feature_provisions')->insert((array) $marker);
            }
        }
        $this->assertSame($before, $this->snapshot());
    }

    public function test_registered_writes_recheck_revoked_permission_role_and_employee_account_after_manager_wait(): void
    {
        $founder = $this->user('Classes.Wait.Manager');
        $admin = $this->browser($this->server());
        $server = $this->server();
        $this->assertSame(200, $admin->login($founder->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($admin->timeMs, 1000)), config('app.business_timezone'));
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        [$group, , , $slot] = $this->writeFixture((int) $founder->id, $start, $start);
        $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $start];
        $job = $this->employeeJob('Synthetic class authority job');
        foreach (['store', 'synchronize'] as $operation) {
            $url = $operation === 'store' ? self::URL : '/api/v1/activity-groups/'.$group.'/synchronize';
            $body = $operation === 'store' ? $fields : null;
            $permission = 'activities.classes.'.$operation;
            foreach (['revoke', 'disable-role', 'stop-employee'] as $change) {
                $suffix = $operation.'-'.$change;
                $role = Role::create(['name' => 'class-wait-'.$suffix, 'guard_name' => 'web']);
                $role->givePermissionTo($permission);
                $staff = $this->user('Classes.Wait.'.$suffix, $role->name);
                $employee = $this->employeeRow($job, $staff->name, (int) $staff->id);
                $browser = $this->browser($server);
                $this->assertSame(200, $browser->login($staff->username)->status);
                $before = $this->classOwnerFacts();
                $generation = $staff->auth_version;
                $owner = $change === 'stop-employee'
                    ? $admin->prepare('PUT', '/api/v1/employees/'.$employee, $this->employeeFields($job, $staff->name) + ['isActive' => 0], $this->employeeMode('employees-real-hold-update', 'first'))
                    : $admin->prepare('PUT', '/api/v1/roles/'.$role->id, [
                        'name' => $change === 'revoke' ? 'class-revoked-'.$suffix : $role->name,
                        'isActive' => $change === 'revoke', 'permissions' => $change === 'revoke' ? [] : [$permission],
                    ], $this->employeeMode('hold-role-write', 'first'));
                [$first, $second] = $this->race(
                    $owner,
                    $browser->prepare('POST', $url, $body, $this->employeeMode('observe', 'second')),
                    'manager',
                    'Classes waiting '.$suffix,
                );
                $this->assertSame(200, $first->status, $first->body);
                $this->securityError($second, $change === 'revoke' ? 403 : 401, 1);
                $this->assertSame('rolled_back', $second->header('X-Test-Activity-Outcome'));
                $this->assertSame($before, $this->classOwnerFacts());
                if ($change === 'revoke') {
                    $this->assertSame($generation, $staff->fresh()->auth_version);
                    $this->assertSame(200, $browser->me()->status);
                } else {
                    $this->assertSame($generation + 1, $staff->fresh()->auth_version);
                    $this->assertSame(0, DB::table('sessions')->where('auth_user_id', $staff->id)->count());
                    $this->assertSame(401, $browser->me()->status);
                }
            }
        }
    }

    public function test_registered_writes_recheck_original_session_when_logout_wins_after_admission(): void
    {
        $actor = $this->user('Classes.Logout.Manager');
        $browser = $this->browser($this->server());
        $other = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($browser->timeMs, 1000)), config('app.business_timezone'));
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        [$group, , , $slot] = $this->writeFixture((int) $actor->id, $start, $start);
        $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $start];
        foreach ([[self::URL, $fields], ['/api/v1/activity-groups/'.$group.'/synchronize', null]] as [$url, $body]) {
            $other->cookies = $browser->cookies;
            $before = $this->classOwnerFacts();
            [$first, $second] = $this->race(
                $browser->prepare('POST', $url, $body, $this->employeeMode('hold-manager', 'first')),
                $other->prepare('POST', '/api/v1/auth/logout', options: $this->employeeMode('observe', 'second')),
                null,
                'Classes original session logout before recheck',
            );
            $this->assertSame(200, $second->status, $second->body);
            $this->securityError($first, 401, 1);
            $this->assertSame('rolled_back', $first->header('X-Test-Activity-Outcome'));
            $this->assertSame($before, $this->classOwnerFacts());
            $this->assertSame(401, $browser->me()->status);
            $this->assertSame(200, $browser->login($actor->username)->status);
        }
    }

    public function test_registered_read_snapshots_remain_coherent_when_class_post_commits_between_queries(): void
    {
        $actor = $this->user('Classes.Snapshot.Writer');
        $readerActor = $this->user('Classes.Snapshot.Reader', 'reception');
        $writer = $this->browser($this->server());
        $reader = $this->browser($this->server());
        $this->assertSame(200, $writer->login($actor->username)->status);
        $this->assertSame(200, $reader->login($readerActor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($writer->timeMs, 1000)), config('app.business_timezone'));
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        [$group, $trainer, , $slot] = $this->writeFixture((int) $actor->id, $start, GroupCalendar::addDays($start, 21));
        $cases = [
            ['classes-read-after-actual', '', 8],
            ['classes-read-before-identity', '&filter%5BisMaterialized%5D=0', 5],
            ['classes-read-before-page', '&filter%5BisMaterialized%5D=1&perPage=1', 3],
            ['classes-read-before-hydration', '', 8],
        ];
        foreach ($cases as $number => [$mode, $filter, $maximumReads]) {
            $week = GroupCalendar::addDays($start, 7 * $number);
            // The exceptional actual fact sorts AFTER the nominal class.
            // An actual-only count/page race can therefore expose a stale
            // total or the wrong selected row if the snapshot is broken.
            $late = $clock->interval($week, '13:00', '14:00');
            $lateId = (int) DB::table('activity_classes')->insertGetId([
                'group_id' => $group, 'is_exceptional' => true, 'status' => 0,
                'starts_at' => $late['startsAt']->format('Y-m-d H:i:s'),
                'ends_at' => $late['endsAt']->format('Y-m-d H:i:s'),
            ]);
            DB::table('activity_class_trainers')->insert(['class_id' => $lateId, 'employee_id' => $trainer]);
            $base = self::URL.'?filter%5BdateFrom%5D='.$week.'&filter%5BdateTo%5D='.$week.'&filter%5BgroupId%5D='.$group;
            $url = $base.$filter;
            $before = $this->snapshot();
            $baseline = $this->data($reader->request('GET', $url, options: self::INSPECT));
            $this->assertSame($before, $this->snapshot());
            $expectedOnly = $mode === 'classes-read-before-identity';
            $actualOnly = $mode === 'classes-read-before-page';
            $this->assertSame($expectedOnly || $actualOnly ? 1 : 2, $baseline['pagination']['total']);
            $this->assertSame($actualOnly ? [$lateId] : ($expectedOnly ? [null] : [null, $lateId]), array_column($baseline['items'], 'id'));
            $fields = ['groupId' => $group, 'slotKey' => $slot, 'occurrenceWeek' => $week];

            [$read, $write] = $this->race(
                $reader->prepare('GET', $url, options: ['headers' => [
                    'X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Barrier' => 'first', 'X-Identity-Test-Inspect' => '1',
                ]]),
                $writer->prepare('POST', self::URL, $fields, ['headers' => [
                    'X-Identity-Test-Mode' => 'observe', 'X-Identity-Test-Barrier' => 'second', 'X-Identity-Test-Inspect' => '1',
                ]]),
                null,
                'Class snapshot '.$mode,
                function () use ($before): void {
                    $this->assertSame($before, $this->snapshot());
                    // Reader must not take the global write mutex; a third
                    // native connection can acquire it NOWAIT immediately.
                    $manager = DB::transaction(fn () => DB::selectOne("SELECT id FROM roles WHERE name = 'manager' AND guard_name = 'web' FOR UPDATE NOWAIT"), 1);
                    $this->assertNotNull($manager);
                    $this->assertSame(0, DB::transactionLevel());
                },
            );
            $created = $this->writeData($write, 201, 'activities.class_created');
            $this->assertTrue($created['created']);
            $id = $created['id'];
            $this->assertIsInt($id);
            $this->assertSame('committed', $write->header('X-Test-Activity-Outcome'));
            $this->assertSame('1', $write->header('X-Test-Class-Writes'));
            $this->assertSame('1', $write->header('X-Test-Class-Trainer-Writes'));

            // Harness requires writer completion before reader release,
            // with separate MySQL connections. Entire held response must
            // still match the baseline (not just count or identity set).
            $held = $this->data($read);
            $this->assertSame($baseline, $held, $mode);
            $this->assertSame($mode, $read->header('X-Test-Classes-Read-Barrier'));
            $this->assertClassReadSnapshotBoundary($read, $maximumReads);
            $after = $this->snapshot();
            foreach (array_diff(array_keys($before), ['activity_classes', 'activity_class_trainers']) as $table) {
                $this->assertSame($before[$table], $after[$table], $table);
            }
            foreach (['activity_classes', 'activity_class_trainers'] as $table) {
                $old = collect(json_decode($before[$table], true, flags: JSON_THROW_ON_ERROR))->keyBy('id')->all();
                $new = collect(json_decode($after[$table], true, flags: JSON_THROW_ON_ERROR))->keyBy('id')->all();
                $this->assertSame($old, array_intersect_key($new, $old), $table);
                $this->assertCount(1, array_diff_key($new, $old), $table);
            }

            $freshResponse = $reader->request('GET', $url, options: self::INSPECT);
            $fresh = $this->data($freshResponse);
            $this->assertClassReadSnapshotBoundary($freshResponse, $maximumReads);
            if ($expectedOnly) {
                $this->assertSame(['items' => [], 'pagination' => ['total' => 0, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1]], $fresh);
            } elseif ($actualOnly) {
                $this->assertSame(['total' => 2, 'currentPage' => 1, 'perPage' => 1, 'lastPage' => 2], $fresh['pagination']);
                $this->assertSame([$id], array_column($fresh['items'], 'id'));
                $pageTwoResponse = $reader->request('GET', $url.'&page=2', options: self::INSPECT);
                $pageTwo = $this->data($pageTwoResponse, 3);
                $this->assertClassReadSnapshotBoundary($pageTwoResponse, 3);
                $this->assertSame(['total' => 2, 'currentPage' => 2, 'perPage' => 1, 'lastPage' => 2], $pageTwo['pagination']);
                $this->assertSame($baseline['items'], $pageTwo['items']);
            } else {
                $this->assertSame($baseline['pagination'], $fresh['pagination']);
                $this->assertSame([$id, $lateId], array_column($fresh['items'], 'id'));
                $this->assertSame(array_replace($baseline['items'][0], [
                    'id' => $id, 'status' => 0, 'isMaterialized' => true,
                ]), $fresh['items'][0]);
                $this->assertSame($baseline['items'][1], $fresh['items'][1]);
            }

            $detailResponse = $reader->request('GET', self::URL.'/'.$id, options: self::INSPECT);
            $detail = $this->data($detailResponse, 2);
            $this->assertClassReadSnapshotBoundary($detailResponse, 2);
            $this->assertSame($id, $detail['id']);
            $this->assertSame($slot, $detail['slotKey']);
            $this->assertSame($week, $detail['occurrenceWeek']);
            $this->assertSame([['id' => $trainer, 'name' => 'Synthetic class write trainer']], $detail['trainers']);
            $this->assertSame($after, $this->snapshot());
            $prefix = $this->barrierDir.DIRECTORY_SEPARATOR;
            $first = (int) json_decode(file_get_contents($prefix.'first.ready'), true, flags: JSON_THROW_ON_ERROR)['connection_id'];
            $second = (int) json_decode(file_get_contents($prefix.'second.ready'), true, flags: JSON_THROW_ON_ERROR)['connection_id'];
            fwrite(STDOUT, sprintf("\nKIDS_CLASSES_SNAPSHOT case=%s reader_connection=%d writer_connection=%d writer_committed_before_release=1 old_total=%d new_total=%d\n", $mode, $first, $second, $held['pagination']['total'], $fresh['pagination']['total']));
        }
    }

    public function test_registered_mixed_reference_cap_exact_and_plus_one_with_actual_only_and_narrowed_retry(): void
    {
        $actor = $this->user('Classes.Reference.Cap', 'reception');
        $reader = $this->browser($this->server());
        $this->assertSame(200, $reader->login($actor->username)->status);
        [, $group, $other, $trainers] = $this->fixture();
        $this->membership($group, $trainers[0], '2027-01-03');
        $row = [
            'group_id' => $other, 'is_exceptional' => true, 'status' => 2,
            'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-03 11:00:00',
        ];
        // 19,999 actual references and one expected reference exactly
        // reach the approved combined 20,000 limit. No unbounded hydration.
        for ($remaining = 19999; $remaining > 0; $remaining -= 500) {
            DB::table('activity_classes')->insert(array_fill(0, min(500, $remaining), $row));
        }
        $base = self::URL.'?'.self::RANGE;
        $before = $this->snapshot();
        $response = $reader->request('GET', $base.'&perPage=100&page=200', options: self::INSPECT);
        $exact = $this->data($response);
        $this->assertSame(['total' => 20000, 'currentPage' => 200, 'perPage' => 100, 'lastPage' => 200], $exact['pagination']);
        $this->assertCount(100, $exact['items']);
        $this->assertCount(100, array_unique(array_column($exact['items'], 'id')));
        $this->assertSame(array_fill(0, 100, true), array_column($exact['items'], 'isMaterialized'));
        $this->assertClassReadSnapshotBoundary($response, 8);
        $this->assertSame($before, $this->snapshot());
        DB::table('activity_classes')->insert($row);
        $before = $this->snapshot();
        $combined = $reader->request('GET', $base.'&perPage=100', options: self::INSPECT);
        $this->assertSame(409, $combined->status, $combined->body);
        $this->assertSame('CLASS_CALENDAR_LIMIT', $combined->json()['errors']['code']);
        $this->assertClassReadSnapshotBoundary($combined, 8);
        $this->assertSame($before, $this->snapshot());

        DB::table('activity_classes')->insert($row);
        $before = $this->snapshot();
        $over = $reader->request('GET', $base.'&perPage=100', options: self::INSPECT);
        $this->error($over, 409, 1);
        $this->assertSame('CLASS_CALENDAR_LIMIT', $over->json()['errors']['code']);
        $this->assertClassReadSnapshotBoundary($over, 1);
        $actualResponse = $reader->request('GET', $base.'&filter%5BisMaterialized%5D=1&perPage=100&page=201', options: self::INSPECT);
        $actual = $this->data($actualResponse, 3);
        $this->assertSame(['total' => 20001, 'currentPage' => 201, 'perPage' => 100, 'lastPage' => 201], $actual['pagination']);
        $this->assertCount(1, $actual['items']);
        $this->assertClassReadSnapshotBoundary($actualResponse, 3);
        $narrowResponse = $reader->request('GET', $base.'&filter%5BgroupId%5D='.$group, options: self::INSPECT);
        $narrow = $this->data($narrowResponse);
        $this->assertSame(['total' => 1, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1], $narrow['pagination']);
        $this->assertNull($narrow['items'][0]['id']);
        $this->assertClassReadSnapshotBoundary($narrowResponse, 6);
        $this->assertSame($before, $this->snapshot());
    }

    private function assertClassReadSnapshotBoundary(AuthenticationHttpResponse $response, int $maximumReads): void
    {
        $this->boundary($response, null);
        $this->assertSame('1', $response->header('X-Test-Users-Snapshot'));
        $this->assertSame('0', $response->header('X-Test-Classes-Read-Locks'));
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        $this->assertLessThanOrEqual($maximumReads, (int) $response->header('X-Test-Class-Domain-Reads'));
    }

    private function securityError(AuthenticationHttpResponse $response, int $status, ?int $readyChecks = null): void
    {
        $this->error($response, $status, 0);
        $this->assertMatchesRegularExpression('/\p{Arabic}/u', $response->json()['message']);
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        if ($readyChecks !== null) {
            $this->assertSame((string) $readyChecks, $response->header('X-Test-Group-Ready-Checks'));
        }
    }

    private function classOwnerFacts(): array
    {
        return array_intersect_key($this->snapshot(), array_flip([
            'activities', 'activity_groups', 'activity_group_schedules',
            'activity_group_trainers', 'activity_classes', 'activity_class_trainers',
        ]));
    }

    private function writeFixture(int $actor, string $start, ?string $end): array
    {
        $activity = $this->activityFixture('Synthetic missing class activity', [
            'supports_subscription' => true, 'monthly_price' => '100.00', 'is_active' => false,
        ]);
        $group = DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity->id, 'name' => 'Synthetic missing class group', 'start_date' => $start,
            'end_date' => $end, 'is_active' => false,
        ]);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic class write job']);
        $trainer = DB::table('employees')->insertGetId([
            'job_id' => $job, 'name' => 'Synthetic class write trainer', 'attendance_type' => 2, 'is_active' => true,
        ]);
        DB::table('employment_contracts')->insert([
            'employee_id' => $trainer, 'compensation_type' => 1, 'monthly_salary' => '12345.67',
            'start_date' => $start, 'end_date' => null, 'created_by_user_id' => $actor,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->membership($group, $trainer, $start);
        $slot = (string) Str::uuid();
        $schedule = DB::table('activity_group_schedules')->insertGetId([
            'group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 0,
            'start_time' => '09:00:00', 'end_time' => '10:00:00', 'effective_from' => $start,
        ]);

        return [(int) $group, (int) $trainer, (int) $schedule, $slot, (int) $activity->id];
    }

    private function writeData(AuthenticationHttpResponse $response, int $status, string $messageKey): array
    {
        $this->assertSame($status, $response->status, $response->body);
        $json = $response->json();
        $this->assertSame(['success', 'message', 'data'], array_keys($json));
        $this->assertTrue($json['success']);
        $this->assertSame(ApiResponse::text($messageKey), $json['message']);
        $this->assertStringContainsString('private', $response->header('Cache-Control') ?? '');
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
        $this->assertNotNull($response->header('X-Request-ID'));
        $this->assertSame('0', $response->header('X-Test-Activity-Writes'));

        return $json['data'];
    }

    private function fixture(): array
    {
        $activity = $this->activityFixture('Synthetic disabled calendar activity', [
            'supports_subscription' => true, 'monthly_price' => '12345.67', 'hourly_rate' => '45678.90', 'is_active' => false,
        ]);
        $group = DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity->id, 'name' => 'Synthetic disabled calendar group', 'start_date' => '2027-01-03', 'is_active' => false,
        ]);
        $other = DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity->id, 'name' => 'Synthetic expired calendar group', 'start_date' => '2027-01-03', 'end_date' => '2027-01-04', 'is_active' => false,
        ]);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic calendar job']);
        $trainers = [];
        foreach (['A', 'B'] as $label) {
            $trainers[] = DB::table('employees')->insertGetId([
                'job_id' => $job, 'name' => 'Synthetic trainer '.$label, 'attendance_type' => 2, 'is_active' => false,
            ]);
        }
        $slot = $this->slot($group, 0);
        $schedule = (int) DB::table('activity_group_schedules')->where('group_id', $group)->where('slot_key', $slot)->value('id');

        return [(int) $activity->id, $group, $other, $trainers, $schedule, $slot];
    }

    private function ordinary(int $group, int $schedule, string $slot, string $start): int
    {
        return DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => '2027-01-03',
            'starts_at' => $start, 'ends_at' => substr($start, 0, 10).' 07:00:00', 'status' => 2,
        ]);
    }

    private function exceptional(int $group, string $start, int $status): int
    {
        return DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'starts_at' => $start, 'ends_at' => substr($start, 0, 10).' 07:00:00', 'status' => $status, 'is_exceptional' => true,
        ]);
    }

    private function slot(int $group, int $day): string
    {
        $slot = (string) Str::uuid();
        $start = $day === 3 ? '10:00:00' : '08:00:00';
        $end = $day === 3 ? '11:00:00' : '09:00:00';
        DB::table('activity_group_schedules')->insert([
            'group_id' => $group, 'slot_key' => $slot, 'day_of_week' => $day,
            'start_time' => $start, 'end_time' => $end, 'effective_from' => '2027-01-03',
        ]);

        return $slot;
    }

    private function membership(int $group, int $trainer, string $from, ?string $to = null): void
    {
        DB::table('activity_group_trainers')->insert([
            'group_id' => $group, 'employee_id' => $trainer, 'effective_from' => $from, 'effective_to' => $to,
        ]);
    }

    private function data(AuthenticationHttpResponse $response, ?int $reads = null): array
    {
        $this->assertSame(200, $response->status, $response->body);
        $this->assertSame(['success', 'message', 'data'], array_keys($response->json()));
        $this->assertTrue($response->json()['success']);
        $this->assertSame('', $response->json()['message']);
        $this->boundary($response, $reads);

        return $response->json()['data'];
    }

    private function error(AuthenticationHttpResponse $response, int $status, int $reads): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame(['success', 'message', 'errors'], array_keys($response->json()));
        $this->assertFalse($response->json()['success']);
        $this->assertStringNotContainsString('SQLSTATE', $response->body);
        $this->boundary($response, $reads);
    }

    private function boundary(AuthenticationHttpResponse $response, ?int $reads): void
    {
        $this->assertStringContainsString('private', $response->header('Cache-Control') ?? '');
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
        $this->assertNotNull($response->header('X-Request-ID'));
        $this->assertSame('0', $response->header('X-Test-Group-Writes'));
        $this->assertSame('0', $response->header('X-Test-Activity-Writes'));
        if ($reads !== null) {
            $this->assertSame((string) $reads, $response->header('X-Test-Class-Domain-Reads'));
        }
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['activities', 'activity_groups', 'activity_group_schedules', 'activity_group_trainers', 'activity_classes', 'activity_class_trainers', 'employees', 'employment_contracts', 'permissions', 'identity_feature_provisions'] as $table) {
            $result[$table] = DB::table($table)->orderBy($table === 'identity_feature_provisions' ? 'feature_key' : 'id')->get()->toJson();
        }

        return $result;
    }
}

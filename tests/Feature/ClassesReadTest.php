<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Activities\Queries\ActivityClassesQuery;
use Modules\Activities\Support\ActivityClassInput;
use Modules\Activities\Support\ClassCalendarBudget;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

final class ClassesReadTest extends IdentityDatabaseTestCase
{
    private const URL = '/api/v1/activity-classes';

    private const RANGE = 'filter[dateFrom]=2027-01-03&filter[dateTo]=2027-01-09';

    public function test_actual_only_exact_sql_pagination_filters_and_minimal_detail(): void
    {
        [$activity, $group, $otherGroup, $trainers, $schedule, $slot] = $this->fixture();
        $actual = $this->ordinary($group, $schedule, $slot, '2027-01-03', '2027-01-03 06:00:00', 2);
        $outside = $this->ordinary($group, $schedule, $slot, '2027-01-10', '2027-01-02 21:59:59', 1);
        // Insert the higher group first at the same actual start. The fixed
        // group tie-breaker must precede the actual primary key.
        $other = $this->exceptional($otherGroup, '2027-01-03 06:00:00', 1);
        $tie = $this->exceptional($group, '2027-01-03 06:00:00', 0);
        $boundary = $this->exceptional($group, '2027-01-02 22:00:00', 0);
        $this->exceptional($group, '2027-01-09 22:00:00', 0);
        foreach ([[$actual, $trainers[1]], [$actual, $trainers[0]], [$outside, $trainers[0]], [$other, $trainers[1]], [$tie, $trainers[1]]] as [$classId, $employeeId]) {
            DB::table('activity_class_trainers')->insert(['class_id' => $classId, 'employee_id' => $employeeId]);
        }

        $beforeClasses = DB::table('activity_classes')->orderBy('id')->get()->toArray();
        $beforeTrainers = DB::table('activity_class_trainers')->orderBy('id')->get()->toArray();
        $query = app(ActivityClassesQuery::class);

        [$page, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[isMaterialized]=1&perPage=2'));
        $this->assertCount(3, $sql);
        $this->assertSame(['total' => 4, 'currentPage' => 1, 'perPage' => 2, 'lastPage' => 2], $page['pagination']);
        $this->assertSame([$boundary, $actual], array_column($page['items'], 'id'));
        $this->assertSame([
            'id' => $actual,
            'activity' => ['id' => $activity, 'name' => 'Synthetic inactive calendar activity'],
            'group' => ['id' => $group, 'name' => 'Synthetic inactive calendar group'],
            'trainers' => [
                ['id' => $trainers[0], 'name' => 'Synthetic calendar trainer A'],
                ['id' => $trainers[1], 'name' => 'Synthetic calendar trainer B'],
            ],
            'startsAt' => '2027-01-03T06:00:00Z',
            'endsAt' => '2027-01-03T07:00:00Z',
            'status' => 2,
            'isExceptional' => false,
            'isMaterialized' => true,
            'slotKey' => $slot,
            'occurrenceWeek' => '2027-01-03',
        ], $page['items'][1]);
        $this->assertStringContainsString('count(', $sql[0]);
        $this->assertStringContainsString('order by', $sql[1]);
        $this->assertStringContainsString('limit 2', $sql[1]);
        $this->assertStringContainsString('activity_class_trainers', $sql[2]);

        [$second, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[isMaterialized]=1&perPage=2&page=2'));
        $this->assertCount(3, $sql);
        $this->assertSame([$tie, $other], array_column($second['items'], 'id'));
        $this->assertTrue($second['items'][0]['isExceptional']);
        $this->assertNull($second['items'][0]['slotKey']);
        $this->assertNull($second['items'][0]['occurrenceWeek']);

        [$filtered, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[trainerId]='.$trainers[0].'&filter[activityId]='.$activity.'&filter[groupId]='.$group.'&filter[status]=2'));
        $this->assertCount(3, $sql);
        $this->assertStringContainsString('exists', $sql[0]);
        $this->assertSame(1, $filtered['pagination']['total']);
        $this->assertSame($page['items'][1], $filtered['items'][0]);
        [$scheduled, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[status]=0'));
        $this->assertCount(3, $sql);
        $this->assertSame([$boundary, $tie], array_column($scheduled['items'], 'id'));

        [$empty, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[isMaterialized]=1&filter[groupId]='.PHP_INT_MAX));
        $this->assertCount(1, $sql);
        $this->assertSame(['items' => [], 'pagination' => ['total' => 0, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1]], $empty);
        [$beyond, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[isMaterialized]=1&page='.PHP_INT_MAX.'&perPage=2'));
        $this->assertCount(1, $sql);
        $this->assertSame(['items' => [], 'pagination' => ['total' => 4, 'currentPage' => PHP_INT_MAX, 'perPage' => 2, 'lastPage' => 2]], $beyond);
        [$contradiction, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[status]=0&filter[isMaterialized]=0'));
        $this->assertSame([], $sql);
        $this->assertSame(0, $contradiction['pagination']['total']);

        [$detail, $sql] = $this->observed(fn () => $query->detail($actual, Request::create(self::URL.'/'.$actual)));
        $this->assertCount(2, $sql);
        $this->assertSame($page['items'][1], $detail);
        [$exceptional, $sql] = $this->observed(fn () => $query->detail($other, Request::create(self::URL.'/'.$other)));
        $this->assertCount(2, $sql);
        $this->assertSame($second['items'][1], $exceptional);
        try {
            $query->detail(PHP_INT_MAX, Request::create(self::URL.'/'.PHP_INT_MAX));
            $this->fail('Missing persisted class accepted.');
        } catch (HttpExceptionInterface $failure) {
            $this->assertSame(404, $failure->getStatusCode());
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertEquals($beforeClasses, DB::table('activity_classes')->orderBy('id')->get()->toArray());
        $this->assertEquals($beforeTrainers, DB::table('activity_class_trainers')->orderBy('id')->get()->toArray());
    }

    public function test_actual_only_total_exceeds_selector_cap_and_hydrates_page_only(): void
    {
        [, $group] = $this->fixture();
        $rows = array_fill(0, 237, [
            'group_id' => $group, 'starts_at' => '2027-01-03 06:00:00',
            'ends_at' => '2027-01-03 07:00:00', 'status' => 0, 'is_exceptional' => true,
        ]);
        DB::table('activity_classes')->insert($rows);
        [$data, $sql] = $this->observed(fn () => $this->index(self::RANGE.'&filter[isMaterialized]=1&perPage=999&page=3'));
        $this->assertCount(3, $sql);
        $this->assertSame(['total' => 237, 'currentPage' => 3, 'perPage' => 100, 'lastPage' => 3], $data['pagination']);
        $this->assertCount(37, $data['items']);
        $this->assertStringContainsString('limit 100 offset 200', $sql[1]);
        $this->assertSame(array_slice(DB::table('activity_classes')->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all(), 200), array_column($data['items'], 'id'));
    }

    public function test_transition_aware_actual_start_filters_use_half_open_utc_bounds(): void
    {
        [, $group] = $this->fixture();
        $this->exceptional($group, '2026-04-23 21:59:59', 0);
        $first = $this->exceptional($group, '2026-04-23 22:00:00', 0);
        $last = $this->exceptional($group, '2026-04-24 20:59:59', 0);
        $this->exceptional($group, '2026-04-24 21:00:00', 0);
        [$data, $sql] = $this->observed(fn () => $this->index('filter[dateFrom]=2026-04-24&filter[dateTo]=2026-04-24&filter[isMaterialized]=1'));
        $this->assertCount(3, $sql);
        $this->assertSame([$first, $last], array_column($data['items'], 'id'));

        config(['app.business_timezone' => 'Pacific/Apia']);
        [$empty, $sql] = $this->observed(fn () => $this->index('filter[dateFrom]=2011-12-30&filter[dateTo]=2011-12-30&filter[isMaterialized]=1'));
        $this->assertCount(1, $sql);
        $this->assertSame(0, $empty['pagination']['total']);

        config(['app.business_timezone' => 'America/St_Johns']);
        $this->exceptional($group, '2006-10-29 02:29:59', 0);
        $early = $this->exceptional($group, '2006-10-29 02:30:00', 0);
        $this->exceptional($group, '2006-10-29 02:31:00', 0);
        $late = $this->exceptional($group, '2006-10-29 03:30:00', 0);
        $this->exceptional($group, '2006-10-30 03:30:00', 0);
        [$disjoint, $sql] = $this->observed(fn () => $this->index('filter[dateFrom]=2006-10-29&filter[dateTo]=2006-10-29&filter[isMaterialized]=1'));
        $this->assertCount(3, $sql);
        $this->assertSame([$early, $late], array_column($disjoint['items'], 'id'));
    }

    public function test_actual_query_refuses_mixed_criteria_and_nested_snapshot(): void
    {
        $this->fixture();
        $request = Request::create(self::URL.'?'.self::RANGE);
        $criteria = ActivityClassInput::index($request);
        $query = app(ActivityClassesQuery::class);
        try {
            $query->actualIndex($criteria, $request);
            $this->fail('Mixed calendar accidentally routed to actual-only path.');
        } catch (LogicException $failure) {
            $this->assertSame('Actual-only query requires actual-only criteria.', $failure->getMessage());
        }
        DB::transaction(function () use ($query, $criteria, $request): void {
            try {
                $query->actualIndex(array_replace($criteria, ['isMaterialized' => true]), $request);
                $this->fail('Nested read snapshot accepted.');
            } catch (LogicException $failure) {
                $this->assertSame('Activity Classes read requires its own snapshot.', $failure->getMessage());
            }
            $this->assertSame(1, DB::transactionLevel());
        });
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_mixed_calendar_suppresses_moved_cancelled_identity_and_pages_global_order(): void
    {
        [$activity, $group, $other, $trainers, $schedule, $slot] = $this->fixture();
        $moved = $this->ordinary($group, $schedule, $slot, '2027-01-03', '2027-05-01 06:00:00', 2);
        $monday = $this->addSlot($group, 1, '08:00:00', '09:00:00', '2027-01-03');
        $wednesday = $this->addSlot($group, 3, '10:00:00', '11:00:00', '2027-01-03');
        $otherMonday = $this->addSlot($other, 1, '08:00:00', '09:00:00', '2027-01-03');
        DB::table('activity_groups')->where('id', $other)->update(['end_date' => '2027-01-04', 'is_active' => false]);
        $this->member($group, $trainers[0], '2027-01-03', '2027-01-05');
        $this->member($group, $trainers[1], '2027-01-05', null);
        $this->member($other, $trainers[0], '2027-01-03', null);

        $early = $this->exceptional($other, '2027-01-03 05:00:00', 1);
        $tie = $this->exceptional($group, '2027-01-04 06:00:00', 0);
        foreach ([$moved, $early, $tie] as $id) {
            DB::table('activity_class_trainers')->insert(['class_id' => $id, 'employee_id' => $trainers[1]]);
        }
        $beforeClasses = DB::table('activity_classes')->orderBy('id')->get()->toArray();
        $beforeTrainers = DB::table('activity_class_trainers')->orderBy('id')->get()->toArray();

        $base = self::RANGE;
        [$all, $sql] = $this->observed(fn () => $this->mixed($base), mixed: true);
        $this->assertCount(8, $sql);
        $this->assertSame(['total' => 5, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1], $all['pagination']);
        $this->assertSame([$early, $tie, null, null, null], array_column($all['items'], 'id'));
        $this->assertSame([null, null, $monday, $otherMonday, $wednesday], array_column($all['items'], 'slotKey'));
        $this->assertSame([
            'id' => null,
            'activity' => ['id' => $activity, 'name' => 'Synthetic inactive calendar activity'],
            'group' => ['id' => $group, 'name' => 'Synthetic inactive calendar group'],
            'trainers' => [['id' => $trainers[0], 'name' => 'Synthetic calendar trainer A']],
            'startsAt' => '2027-01-04T06:00:00Z',
            'endsAt' => '2027-01-04T07:00:00Z',
            'status' => null, 'isExceptional' => false, 'isMaterialized' => false,
            'slotKey' => $monday, 'occurrenceWeek' => '2027-01-03',
        ], $all['items'][2]);
        $this->assertSame($trainers[1], $all['items'][4]['trainers'][0]['id']);
        $this->assertStringContainsString('limit 20001', $sql[0]);
        $this->assertStringContainsString('limit 501', $sql[1]);
        $this->assertStringContainsString('limit 6001', $sql[2]);
        $this->assertStringContainsString('limit 12001', $sql[3]);
        $this->assertStringContainsString('occurrence_week', $sql[4]);
        $this->assertStringNotContainsString('starts_at', $sql[4]);
        $this->assertStringNotContainsString('status', $sql[4]);

        $pages = [];
        foreach ([1, 2, 3] as $page) {
            [$data, $sql] = $this->observed(fn () => $this->mixed($base.'&perPage=2&page='.$page), mixed: true);
            $this->assertLessThanOrEqual(8, count($sql));
            $this->assertSame(['total' => 5, 'currentPage' => $page, 'perPage' => 2, 'lastPage' => 3], $data['pagination']);
            array_push($pages, ...$data['items']);
        }
        $this->assertSame($all['items'], $pages);
        [$beyond, $sql] = $this->observed(fn () => $this->mixed($base.'&page='.PHP_INT_MAX), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(5, $beyond['pagination']['total']);
        $this->assertSame([], $beyond['items']);

        [$expected, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[isMaterialized]=0'), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(array_slice($all['items'], 2), $expected['items']);
        [$trainerA, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[trainerId]='.$trainers[0]), mixed: true);
        $this->assertCount(6, $sql);
        $this->assertSame(array_slice($all['items'], 2, 2), $trainerA['items']);
        [$trainerB, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[trainerId]='.$trainers[1]), mixed: true);
        $this->assertLessThanOrEqual(8, count($sql));
        $this->assertSame([$all['items'][0], $all['items'][1], $all['items'][4]], $trainerB['items']);
        [$status, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[status]=1'));
        $this->assertCount(3, $sql);
        $this->assertSame([$all['items'][0]], $status['items']);
        $this->assertEquals($beforeClasses, DB::table('activity_classes')->orderBy('id')->get()->toArray());
        $this->assertEquals($beforeTrainers, DB::table('activity_class_trainers')->orderBy('id')->get()->toArray());
    }

    public function test_projection_uses_full_original_week_and_retained_historical_configuration(): void
    {
        [, $group, , $trainers, $schedule, $slot] = $this->fixture();
        DB::table('activity_groups')->where('id', $group)->update(['start_date' => '2025-01-05', 'end_date' => '2025-01-12']);
        DB::table('activity_group_schedules')->where('id', $schedule)->update([
            'effective_from' => '2025-01-05', 'effective_to' => '2025-01-09',
        ]);
        DB::table('activity_group_schedules')->insert([
            'group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 5,
            'start_time' => '10:00:00', 'end_time' => '11:00:00', 'effective_from' => '2025-01-09',
        ]);
        $this->member($group, $trainers[0], '2025-01-05', '2025-01-09');
        $this->member($group, $trainers[1], '2025-01-09', null);

        $filter = '&filter[isMaterialized]=0&filter[groupId]='.$group;
        [$later, $sql] = $this->observed(fn () => $this->mixed('filter[dateFrom]=2025-01-10&filter[dateTo]=2025-01-10'.$filter), mixed: true);
        $this->assertCount(3, $sql);
        $this->assertSame([], $later['items']);
        [$past, $sql] = $this->observed(fn () => $this->mixed('filter[dateFrom]=2025-01-05&filter[dateTo]=2025-01-12'.$filter), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(1, $past['pagination']['total']);
        $this->assertSame($slot, $past['items'][0]['slotKey']);
        $this->assertSame('2025-01-05T06:00:00Z', $past['items'][0]['startsAt']);
        $this->assertSame($trainers[0], $past['items'][0]['trainers'][0]['id']);
        $this->assertSame(0, DB::table('activity_classes')->count());
    }

    public function test_projection_invalid_local_time_fails_unless_identity_already_persisted(): void
    {
        [, $group, , $trainers, $schedule, $slot] = $this->fixture();
        DB::table('activity_groups')->where('id', $group)->update(['start_date' => '2026-04-01']);
        DB::table('activity_group_schedules')->where('id', $schedule)->update([
            'day_of_week' => 5, 'start_time' => '00:15:00', 'end_time' => '00:45:00',
            'effective_from' => '2026-04-01',
        ]);
        $this->member($group, $trainers[0], '2026-04-01', null);
        $filter = 'filter[dateFrom]=2026-04-24&filter[dateTo]=2026-04-24&filter[isMaterialized]=0&filter[groupId]='.$group;
        $this->calendarConflict(fn () => $this->mixed($filter), 'GROUP_LOCAL_TIME_CONFLICT');
        $this->assertSame(0, DB::transactionLevel());
        $this->ordinary($group, $schedule, $slot, '2026-04-19', '2026-05-01 06:00:00', 2);
        [$data, $sql] = $this->observed(fn () => $this->mixed($filter), mixed: true);
        $this->assertCount(4, $sql);
        $this->assertSame([], $data['items']);
        $this->assertSame(1, DB::table('activity_classes')->count());
    }

    public function test_projection_group_sentinel_rejects_broad_scope_and_narrow_request_succeeds(): void
    {
        [$activity, $group, , $trainers] = $this->fixture();
        $this->member($group, $trainers[0], '2027-01-03', null);
        $groups = [];
        for ($i = 0; $i < ClassCalendarBudget::GROUPS; $i++) {
            $groups[] = ['activity_id' => $activity, 'name' => 'Synthetic projection limit '.$i, 'start_date' => '2027-01-03'];
        }
        DB::table('activity_groups')->insert($groups);
        $slots = [];
        foreach (DB::table('activity_groups')->where('name', 'like', 'Synthetic projection limit %')->pluck('id') as $id) {
            $slots[] = [
                'group_id' => $id, 'slot_key' => (string) Str::uuid(), 'day_of_week' => 0,
                'start_time' => '08:00:00', 'end_time' => '09:00:00', 'effective_from' => '2027-01-03',
            ];
        }
        DB::table('activity_group_schedules')->insert($slots);
        $base = self::RANGE.'&filter[isMaterialized]=0';
        $this->calendarConflict(fn () => $this->mixed($base), 'CLASS_CALENDAR_LIMIT');
        $this->assertSame(0, DB::transactionLevel());
        [$narrow, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[groupId]='.$group), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(1, $narrow['pagination']['total']);
        $this->assertSame(0, DB::table('activity_classes')->count());
    }

    public function test_actual_and_combined_reference_sentinels_never_cap_actual_only_total(): void
    {
        [, $group, , $trainers] = $this->fixture();
        $this->member($group, $trainers[0], '2027-01-03', null);
        $row = [
            'group_id' => $group, 'starts_at' => '2027-01-03 06:00:00',
            'ends_at' => '2027-01-03 07:00:00', 'status' => 0, 'is_exceptional' => true,
        ];
        for ($i = 0; $i < ClassCalendarBudget::REFERENCES; $i += 500) {
            DB::table('activity_classes')->insert(array_fill(0, 500, $row));
        }
        // Exactly 20,000 actual references plus one missing: combined cap
        // must fail, even for a page that would not contain the missing row.
        $this->calendarConflict(fn () => $this->mixed(self::RANGE.'&perPage=1'), 'CLASS_CALENDAR_LIMIT');
        [$missing, $sql] = $this->observed(fn () => $this->mixed(self::RANGE.'&filter[isMaterialized]=0'), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(1, $missing['pagination']['total']);
        DB::table('activity_classes')->insert($row);
        $this->calendarConflict(fn () => $this->mixed(self::RANGE), 'CLASS_CALENDAR_LIMIT');
        [$actual, $sql] = $this->observed(fn () => $this->mixed(self::RANGE.'&filter[isMaterialized]=1&perPage=100&page=201'));
        $this->assertCount(3, $sql);
        $this->assertSame(20001, $actual['pagination']['total']);
        $this->assertCount(1, $actual['items']);
        $this->assertSame(0, DB::transactionLevel());
    }

    public function test_schedule_scope_sentinel_rejects_6001_versions_and_narrow_scope_succeeds(): void
    {
        [$activity, $group, , $trainers] = $this->fixture();
        $this->member($group, $trainers[0], '2027-01-03', null);
        $this->projectionGroups($activity, 120, 50);
        $this->assertSame(6001, DB::table('activity_group_schedules')->count());
        $base = self::RANGE.'&filter[isMaterialized]=0';
        $this->calendarConflict(fn () => $this->mixed($base), 'CLASS_CALENDAR_LIMIT');
        $this->assertSame(0, DB::transactionLevel());
        [$narrow, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[groupId]='.$group), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(1, $narrow['pagination']['total']);
        $this->assertSame(0, DB::table('activity_classes')->count());
    }

    public function test_membership_scope_sentinel_rejects_12001_versions_and_narrow_scope_succeeds(): void
    {
        [$activity, $group, , $trainers] = $this->fixture();
        $this->member($group, $trainers[0], '2027-01-03', null);
        $ids = $this->projectionGroups($activity, 400, 1);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic membership scope job']);
        for ($i = 2; $i < 10; $i++) {
            $trainers[] = DB::table('employees')->insertGetId([
                'job_id' => $job, 'name' => 'Synthetic scope trainer '.$i, 'attendance_type' => 2,
            ]);
        }
        $memberships = [];
        foreach ($ids as $id) {
            foreach ($trainers as $trainer) {
                foreach ([['2027-01-03', '2027-01-10'], ['2027-01-10', '2027-01-17'], ['2027-01-17', null]] as [$from, $to]) {
                    $memberships[] = ['group_id' => $id, 'employee_id' => $trainer, 'effective_from' => $from, 'effective_to' => $to];
                }
            }
        }
        foreach (array_chunk($memberships, 500) as $chunk) {
            DB::table('activity_group_trainers')->insert($chunk);
        }
        unset($memberships);
        $this->assertSame(12001, DB::table('activity_group_trainers')->count());
        $base = 'filter[dateFrom]=2027-01-03&filter[dateTo]=2027-01-30&filter[isMaterialized]=0';
        $this->calendarConflict(fn () => $this->mixed($base), 'CLASS_CALENDAR_LIMIT');
        $this->assertSame(0, DB::transactionLevel());
        [$narrow, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[groupId]='.$group), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(4, $narrow['pagination']['total']);
        $this->assertSame(0, DB::table('activity_classes')->count());
    }

    public function test_nominal_identity_sentinel_refuses_before_suppression_and_hydration(): void
    {
        [$activity, $group, , $trainers] = $this->fixture();
        $this->member($group, $trainers[0], '2027-01-03', null);
        $ids = $this->projectionGroups($activity, 201, 25);
        $memberships = [];
        foreach ($ids as $id) {
            $memberships[] = ['group_id' => $id, 'employee_id' => $trainers[0], 'effective_from' => '2027-01-03'];
        }
        DB::table('activity_group_trainers')->insert($memberships);
        $this->assertSame(5026, DB::table('activity_group_schedules')->count());
        // Four full original weeks, 5,026 slots: 20,104 nominal identities,
        // with all group/schedule/membership sentinel limits still in range.
        $base = 'filter[dateFrom]=2027-01-03&filter[dateTo]=2027-01-30&filter[isMaterialized]=0';
        $connection = DB::connection();
        $connection->enableQueryLog();
        $before = count($connection->getQueryLog());
        try {
            $this->calendarConflict(fn () => $this->mixed($base), 'CLASS_CALENDAR_LIMIT');
            $sql = array_map(static fn (array $query): string => strtolower($query['query']), array_slice($connection->getQueryLog(), $before));
            $this->assertCount(4, $sql);
            foreach ($sql as $statement) {
                $this->assertStringNotContainsString('activity_classes', $statement);
                $this->assertStringNotContainsString('employees', $statement);
            }
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
        $this->assertSame(0, DB::transactionLevel());
        [$narrow, $sql] = $this->observed(fn () => $this->mixed($base.'&filter[groupId]='.$group), mixed: true);
        $this->assertCount(5, $sql);
        $this->assertSame(4, $narrow['pagination']['total']);
        $this->assertSame(0, DB::table('activity_classes')->count());
    }

    /** Bounded synthetic scope fixture; only used after the inherited CI guard. */
    private function projectionGroups(int $activity, int $count, int $slotsPerGroup): array
    {
        $groups = [];
        for ($i = 0; $i < $count; $i++) {
            $groups[] = ['activity_id' => $activity, 'name' => 'Synthetic expanded scope '.$i, 'start_date' => '2027-01-03'];
        }
        DB::table('activity_groups')->insert($groups);
        $ids = DB::table('activity_groups')->where('name', 'like', 'Synthetic expanded scope %')->orderBy('id')->pluck('id')->all();
        $this->assertCount($count, $ids);
        $slots = [];
        foreach ($ids as $id) {
            for ($i = 0; $i < $slotsPerGroup; $i++) {
                $slots[] = [
                    'group_id' => $id, 'slot_key' => (string) Str::uuid(), 'day_of_week' => intdiv($i, 8),
                    'start_time' => sprintf('%02d:00:00', 8 + $i % 8), 'end_time' => sprintf('%02d:00:00', 9 + $i % 8),
                    'effective_from' => '2027-01-03',
                ];
            }
        }
        foreach (array_chunk($slots, 500) as $chunk) {
            DB::table('activity_group_schedules')->insert($chunk);
        }

        return $ids;
    }

    public function test_calendar_budget_limits_are_inclusive_and_fail_at_plus_one(): void
    {
        $limits = [
            [ClassCalendarBudget::GROUPS, 500],
            [ClassCalendarBudget::SCHEDULES, 6000],
            [ClassCalendarBudget::MEMBERSHIPS, 12000],
            [ClassCalendarBudget::VERSION_WEEK_VISITS, 36000],
            [ClassCalendarBudget::MEMBERSHIP_CHECKS, 400000],
            [ClassCalendarBudget::IDENTITIES, 20000],
            [ClassCalendarBudget::REFERENCES, 20000],
            [ClassCalendarBudget::TRAINER_REFERENCES, 200000],
        ];
        foreach ($limits as [$limit, $expected]) {
            $this->assertSame($expected, $limit);
            ClassCalendarBudget::check($limit, $limit);
            $this->calendarConflict(fn () => ClassCalendarBudget::check($limit + 1, $limit), 'CLASS_CALENDAR_LIMIT');
        }
    }

    private function mixed(string $raw): array
    {
        $request = Request::create(self::URL.'?'.$raw);
        $request->server->set('QUERY_STRING', $raw);

        return app(ActivityClassesQuery::class)->index(ActivityClassInput::index($request), $request);
    }

    private function addSlot(int $group, int $day, string $start, string $end, string $from): string
    {
        $slot = (string) Str::uuid();
        DB::table('activity_group_schedules')->insert([
            'group_id' => $group, 'slot_key' => $slot, 'day_of_week' => $day,
            'start_time' => $start, 'end_time' => $end, 'effective_from' => $from,
        ]);

        return $slot;
    }

    private function member(int $group, int $trainer, string $from, ?string $to): void
    {
        DB::table('activity_group_trainers')->insert([
            'group_id' => $group, 'employee_id' => $trainer, 'effective_from' => $from, 'effective_to' => $to,
        ]);
    }

    private function calendarConflict(callable $operation, string $code): void
    {
        try {
            $operation();
            $this->fail('Expected calendar conflict.');
        } catch (BusinessException $failure) {
            $this->assertSame(409, $failure->httpStatus);
            $this->assertSame($code, $failure->errorCode);
        }
    }

    private function fixture(): array
    {
        config(['app.business_timezone' => 'Africa/Cairo']);
        app(SeedIdentityCatalogueAction::class)->execute();
        $activity = DB::table('activities')->insertGetId([
            'name' => 'Synthetic inactive calendar activity', 'supports_hourly' => false,
            'supports_subscription' => true, 'monthly_price' => '100.00', 'is_active' => false,
        ]);
        $group = DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity, 'name' => 'Synthetic inactive calendar group',
            'start_date' => '2027-01-03', 'is_active' => false,
        ]);
        $other = DB::table('activity_groups')->insertGetId([
            'activity_id' => $activity, 'name' => 'Synthetic calendar other group', 'start_date' => '2027-01-03',
        ]);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic calendar job']);
        $trainers = [];
        foreach (['A', 'B'] as $label) {
            $trainers[] = DB::table('employees')->insertGetId([
                'job_id' => $job, 'name' => 'Synthetic calendar trainer '.$label, 'attendance_type' => 2, 'is_active' => false,
            ]);
        }
        $slot = (string) Str::uuid();
        $schedule = DB::table('activity_group_schedules')->insertGetId([
            'group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 0,
            'start_time' => '08:00:00', 'end_time' => '09:00:00', 'effective_from' => '2027-01-03',
        ]);

        return [$activity, $group, $other, $trainers, $schedule, $slot];
    }

    private function ordinary(int $group, int $schedule, string $slot, string $week, string $start, int $status): int
    {
        return DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'schedule_id' => $schedule, 'slot_key' => $slot, 'occurrence_week' => $week,
            'starts_at' => $start, 'ends_at' => (new DateTimeImmutable($start))->modify('+1 hour')->format('Y-m-d H:i:s'), 'status' => $status,
        ]);
    }

    private function exceptional(int $group, string $start, int $status): int
    {
        return DB::table('activity_classes')->insertGetId([
            'group_id' => $group, 'starts_at' => $start,
            'ends_at' => (new DateTimeImmutable($start))->modify('+1 hour')->format('Y-m-d H:i:s'), 'status' => $status, 'is_exceptional' => true,
        ]);
    }

    private function index(string $raw): array
    {
        $request = Request::create(self::URL.'?'.$raw);
        $request->server->set('QUERY_STRING', $raw);

        return app(ActivityClassesQuery::class)->actualIndex(ActivityClassInput::index($request), $request);
    }

    private function observed(callable $operation, bool $mixed = false): array
    {
        $connection = DB::connection();
        $connection->enableQueryLog();
        $before = count($connection->getQueryLog());
        try {
            $result = $operation();
            $sql = array_map(static fn (array $query): string => strtolower($query['query']), array_slice($connection->getQueryLog(), $before));
            $this->assertSame('set transaction isolation level repeatable read, read only', array_shift($sql));
            foreach ($sql as $statement) {
                $this->assertStringStartsWith('select ', $statement);
                $this->assertStringNotContainsString('for update', $statement);
                if (! $mixed) {
                    $this->assertStringNotContainsString('activity_group_schedules', $statement);
                    $this->assertStringNotContainsString('activity_group_trainers', $statement);
                }
                $this->assertStringNotContainsString('employment_contracts', $statement);
            }
            $this->assertSame(0, DB::transactionLevel());

            return [$result, $sql];
        } finally {
            $connection->disableQueryLog();
            $connection->flushQueryLog();
        }
    }
}

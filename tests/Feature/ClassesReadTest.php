<?php

namespace Tests\Feature;

use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use Modules\Activities\Queries\ActivityClassesQuery;
use Modules\Activities\Support\ActivityClassInput;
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

    private function observed(callable $operation): array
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
                $this->assertStringNotContainsString('activity_group_schedules', $statement);
                $this->assertStringNotContainsString('activity_group_trainers', $statement);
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

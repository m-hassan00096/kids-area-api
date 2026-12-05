<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Queries\ActivityGroupsQuery;
use Modules\Activities\Services\ScheduleConflictService;
use Modules\Activities\Services\Select\ActivityGroupOptionsProvider;
use Modules\Activities\Support\ActivityGroupInput;
use Modules\Activities\Support\GroupCalendar;
use Modules\Employees\Services\Select\TrainerOptionsProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;

class GroupsPerformanceTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness;

    private const URL = '/api/v1/activity-groups';

    private bool $capture = false;

    private array $statements = [];

    public static function scales(): array
    {
        return [[20, 100, 5000], [100, 250, 25000], [200, 500, 100000]];
    }

    #[DataProvider('scales')]
    public function test_measure_registered_group_reads_conflicts_and_bulk_writes_at_approved_scales(int $activities, int $groups, int $classes): void
    {
        $actor = $this->user('Groups.Performance.Manager');
        $other = $this->user('Groups.Performance.Other');
        $admin = $this->browser($this->server());
        $second = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $this->assertSame(200, $second->login($other->username)->status);
        $clock = GroupCalendar::capture();
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 1), null, 0);
        $seedStart = hrtime(true);
        $this->seedPerformanceFixtures($activities, $groups, $classes, (int) $actor->id, $clock, $start);
        $this->assertSame($activities, DB::table('activities')->count());
        $this->assertSame($groups, DB::table('activity_groups')->count());
        $this->assertSame($classes, DB::table('activity_classes')->count());
        $this->assertGreaterThan($classes, DB::table('activity_class_trainers')->count());
        $scale = ['activities' => $activities, 'groups' => $groups, 'classes' => $classes];
        $this->emitPerformanceMetrics('GROUPS_PERF_ENV', $scale + [
            'mysql' => DB::selectOne('SELECT VERSION() AS version')->version,
            'php' => PHP_VERSION, 'fixture_ms' => $this->performanceElapsedMs($seedStart),
            'class_trainers' => DB::table('activity_class_trainers')->count(),
            'scope' => 'guarded synthetic MySQL; no production SLA',
        ]);

        // Capture actual executed SQL in this disposable parent process only.
        // beforeExecuting also sees the sensitive provider's scoped SELECT.
        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            if ($this->capture && str_starts_with(strtolower($sql), 'select ')) {
                $this->statements[] = ['sql' => $sql, 'bindings' => $bindings];
            }
        });
        $query = app(ActivityGroupsQuery::class);
        foreach ([
            ['default', [], '-id', 1, 15, 20, $groups],
            ['page100', [], 'name', 1, 100, 20, $groups],
            ['deep', [], 'id', intdiv($groups - 1, 15) + 1, 15, 3, $groups],
            ['parent', ['activityId' => '1'], '-id', 1, 15, 3, (int) ceil($groups / $activities)],
            ['trainer-skew', ['trainerId' => '1'], '-id', 1, 100, 20, 1],
            ['literal', ['search' => '%_!'], 'name', 1, 15, 3, intdiv($groups, 5)],
            ['combined', ['search' => '%_!', 'isActive' => '1'], '-name', 1, 15, 3, intdiv($groups, 5) - intdiv($groups, 30)],
            ['empty', ['search' => 'No synthetic match'], '-id', 1, 15, 3, 0],
            ['out-of-range', [], '-id', PHP_INT_MAX, 100, 3, $groups],
        ] as [$label, $filter, $sort, $page, $perPage, $samples, $total]) {
            $parameters = ['filter' => $filter, 'sort' => $sort, 'page' => (string) $page, 'perPage' => (string) $perPage];
            $url = self::URL.'?'.http_build_query($parameters);
            $criteria = ActivityGroupInput::index($parameters);
            $expectedCount = $total > 0 && $page <= (int) ceil($total / $perPage) ? min($perPage, $total - ($page - 1) * $perPage) : 0;
            $domain = $expectedCount === 0 ? 1 : 3;
            [$data, $plans, $directMs] = $this->measureSql(fn () => $query->index($criteria, Request::create($url)), $domain);
            $this->assertSame(['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => max(1, (int) ceil($total / $perPage))], $data['pagination']);
            $this->assertCount($expectedCount, $data['items']);
            $metrics = $this->sampleRead($admin, $url, $data, $samples, $domain, 0);
            $this->emitPerformanceMetrics('GROUPS_LIST_PERF', $scale + ['case' => $label, 'domain_selects' => $domain, 'direct_ms' => $directMs, 'plans' => $plans] + $metrics);
        }
        foreach ([1 => 'pending', 2 => 'expired', 10 => 'upcoming'] as $id => $label) {
            $url = self::URL.'/'.$id;
            [$data, $plans, $directMs] = $this->measureSql(fn () => $query->detail($id, Request::create($url)), 4);
            $this->assertSame($id, $data['id']);
            $this->assertCount($id === 1 ? 20 : 1, $data['trainers']);
            $this->assertCount($id === 1 ? 10 : 5, $data['schedules']);
            $metrics = $this->sampleRead($admin, $url, $data, $id === 1 ? 20 : 3, 4, 0);
            $this->emitPerformanceMetrics('GROUPS_DETAIL_PERF', $scale + ['case' => $label, 'domain_selects' => 4, 'direct_ms' => $directMs, 'plans' => $plans] + $metrics);
        }
        $batch = [];
        foreach ([
            'groups' => new ActivityGroupOptionsProvider(false),
            'activeGroups' => new ActivityGroupOptionsProvider(true),
            'trainers' => new TrainerOptionsProvider,
        ] as $key => $provider) {
            [$options, $plans, $directMs] = $this->measureSql(fn () => $provider->options(), 1);
            $this->assertNotEmpty($options);
            $this->assertDoesNotMatchRegularExpression('/\blimit\b/i', $plans[0]['sql']);
            if ($key === 'groups' || $key === 'trainers') {
                $this->assertCount($key === 'groups' ? $groups : $groups + 9, $options);
            }
            $batch[] = ['label' => $key, 'options' => $options];
            $this->emitPerformanceMetrics('GROUPS_PROVIDER_PERF', $scale + ['key' => $key, 'domain_selects' => 1, 'options' => count($options), 'direct_ms' => $directMs, 'plans' => $plans]);
        }
        $this->emitPerformanceMetrics('GROUPS_SELECT_PERF', $scale + $this->sampleRead($admin, '/api/v1/selects?selects=groups,activeGroups,trainers', $batch, 20, null, 3));
        $this->assertSame($classes, DB::table('activity_classes')->count());

        // Measure the actual conflict service's SELECT shapes, not an
        // unrelated handcrafted replacement query. All callers hold locks.
        $slot = ['dayOfWeek' => 0, 'startTime' => '12:00', 'endTime' => '12:25', 'effectiveFrom' => $start, 'effectiveTo' => null];
        $trainers = array_map(static fn (int $id): array => ['employeeId' => $id, 'effectiveFrom' => $start, 'effectiveTo' => null], range(1, 10));
        $candidate = $clock->interval($start, '12:00', '12:25') + ['trainerIds' => range(1, 10)];
        [, $plans, $directMs] = $this->measureSql(function () use ($clock, $start, $slot, $trainers, $candidate): void {
            DB::transaction(function () use ($clock, $start, $slot, $trainers, $candidate): void {
                DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
                DB::table('activities')->where('id', 1)->lockForUpdate()->first(['id']);
                DB::table('employees')->whereIn('id', range(1, 10))->orderBy('id')->lockForUpdate()->get(['id']);
                $conflicts = app(ScheduleConflictService::class);
                $conflicts->assertRecurringLocked(null, $start, null, [$slot], $trainers, $clock);
                $conflicts->assertActualLocked(null, [$candidate], [], $clock);
            }, 1);
        }, 5);
        $this->emitPerformanceMetrics('GROUPS_CONFLICT_PERF', $scale + ['direct_ms' => $directMs, 'plans' => $plans]);

        foreach ([[1, 1], [50, 10]] as [$slots, $members]) {
            $this->measureWrites($admin, $second, $clock, $start, $scale, $slots, $members);
        }
        $this->assertSame($groups, DB::table('activity_groups')->count());
        $this->assertSame($classes, DB::table('activity_classes')->count());
    }

    private function seedPerformanceFixtures(int $activities, int $groups, int $classes, int $actor, GroupCalendar $clock, string $next): void
    {
        $rows = [];
        for ($i = 1; $i <= $activities; $i++) {
            $rows[] = ['id' => $i, 'name' => 'Synthetic benchmark activity '.$i, 'supports_hourly' => false,
                'supports_subscription' => true, 'monthly_price' => '100.00', 'is_active' => $i % 7 !== 0];
        }
        DB::table('activities')->insert($rows);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic benchmark job']);
        $employees = $contracts = [];
        $weeks = intdiv($classes, $groups * 5);
        $contractStart = GroupCalendar::addDays($next, -(12 * (2 * $weeks + 1) + $weeks) * 7);
        for ($id = 1; $id <= $groups + 9; $id++) {
            $employees[] = ['id' => $id, 'job_id' => $job, 'name' => sprintf('Synthetic benchmark employee %05d', $id), 'attendance_type' => 2];
            $contracts[] = ['employee_id' => $id, 'compensation_type' => 1, 'monthly_salary' => '100.00',
                'start_date' => $contractStart, 'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now()];
        }
        $this->insertChunks('employees', $employees);
        $this->insertChunks('employment_contracts', $contracts);
        $groupRows = $members = $slots = [];
        $descriptions = [];
        $scheduleId = 0;
        $pending = GroupCalendar::addDays($next, 7);
        for ($id = 1; $id <= $groups; $id++) {
            // Preserve exact volume: each tenth group is upcoming with one
            // week; the previous expired group holds the surplus history.
            $count = $id % 10 === 0 ? 1 : ($id % 10 === 9 ? 2 * $weeks - 1 : $weeks);
            $expired = $id % 10 === 9 || ($id % 4 === 2 && $id % 10 !== 0);
            $upcoming = $id % 10 === 0;
            $last = $expired ? GroupCalendar::addDays($next, -14) : $pending;
            if ($id % 10 === 9 && $id <= 100) {
                // Non-overlapping historic obligations for the same trainer.
                $last = GroupCalendar::addDays($next, -(2 + (intdiv($id, 10) + 1) * (2 * $weeks + 1)) * 7);
            }
            $first = $upcoming ? $pending : GroupCalendar::addDays($last, -($count - 1) * 7);
            $end = $expired ? GroupCalendar::addDays($last, 6) : null;
            $name = sprintf('Synthetic benchmark %05d', $id).($id % 5 === 0 ? ' %_!' : '');
            $groupRows[] = ['id' => $id, 'activity_id' => ($id - 1) % $activities + 1, 'name' => $name,
                'start_date' => $first, 'end_date' => $end, 'is_active' => $id % 6 !== 0];
            $ids = $id === 1 ? range(1, 10) : [$id + 9];
            if ($id % 10 === 9 && $id <= 100) {
                $ids[] = 1;
            }
            foreach ($ids as $employee) {
                $members[] = ['group_id' => $id, 'employee_id' => $employee, 'effective_from' => $first, 'effective_to' => $id === 1 ? $pending : null];
                if ($id === 1) {
                    $members[] = ['group_id' => $id, 'employee_id' => $employee, 'effective_from' => $pending, 'effective_to' => null];
                }
            }
            $versions = [];
            for ($day = 0; $day < 5; $day++) {
                $key = sprintf('00000000-0000-4000-8000-%012d', ($id - 1) * 5 + $day + 1);
                $row = ['id' => ++$scheduleId, 'group_id' => $id, 'slot_key' => $key, 'day_of_week' => $day,
                    'start_time' => '09:00:00', 'end_time' => '10:00:00', 'effective_from' => $first, 'effective_to' => $id === 1 ? $pending : null];
                $slots[] = $row;
                $versions[$day][] = $row;
                if ($id === 1) {
                    $row = array_replace($row, ['id' => ++$scheduleId, 'effective_from' => $pending, 'effective_to' => null,
                        'start_time' => '10:00:00', 'end_time' => '11:00:00']);
                    $slots[] = $row;
                    $versions[$day][] = $row;
                }
            }
            $descriptions[$id] = ['first' => $first, 'weeks' => $count, 'members' => $ids, 'slots' => $versions];
        }
        $this->insertChunks('activity_groups', $groupRows);
        $this->insertChunks('activity_group_trainers', $members);
        $this->insertChunks('activity_group_schedules', $slots);
        $classId = 0;
        $resolved = [];
        foreach ($descriptions as $id => $description) {
            $rows = $links = [];
            for ($week = 0; $week < $description['weeks']; $week++) {
                $sunday = GroupCalendar::addDays($description['first'], $week * 7);
                for ($day = 0; $day < 5; $day++) {
                    $date = GroupCalendar::addDays($sunday, $day);
                    $slot = $description['slots'][$day][$id === 1 && $sunday >= $pending ? 1 : 0];
                    $key = $date.' '.$slot['start_time'];
                    $times = $resolved[$key] ??= $clock->interval($date, substr($slot['start_time'], 0, 5), substr($slot['end_time'], 0, 5));
                    $rows[] = ['id' => ++$classId, 'group_id' => $id, 'schedule_id' => $slot['id'], 'slot_key' => $slot['slot_key'],
                        'occurrence_week' => $sunday, 'starts_at' => $times['startsAt']->format('Y-m-d H:i:s'), 'ends_at' => $times['endsAt']->format('Y-m-d H:i:s'),
                        'status' => $clock->isFuture($times['endsAt']) ? 0 : 1];
                    foreach ($description['members'] as $employee) {
                        $links[] = ['class_id' => $classId, 'employee_id' => $employee];
                    }
                }
            }
            $this->insertChunks('activity_classes', $rows);
            $this->insertChunks('activity_class_trainers', $links);
        }
        $this->assertSame($classes, $classId);
    }

    private function measureWrites(AuthenticationBrowser $admin, AuthenticationBrowser $second, GroupCalendar $clock, string $start, array $scale, int $slots, int $members): void
    {
        $fields = ['activityId' => 1, 'name' => 'Synthetic measured group '.$slots, 'capacity' => 10,
            'startDate' => $start, 'endDate' => null, 'trainerIds' => range(1, $members), 'schedules' => []];
        for ($i = 0; $i < $slots; $i++) {
            $minute = 12 * 60 + ($i % 10) * 30;
            $fields['schedules'][] = ['dayOfWeek' => intdiv($i, 10), 'startTime' => $this->formatPerformanceTime($minute), 'endTime' => $this->formatPerformanceTime($minute + 25)];
        }
        $now = hrtime(true);
        $response = $admin->request('POST', self::URL, $fields, $this->performanceOptions());
        $create = $this->writeMetrics($response, 201, $now);
        $id = (int) DB::table('activity_groups')->where('name', $fields['name'])->sole()->id;
        $classCount = DB::table('activity_classes')->where('group_id', $id)->count();
        $expected = 0;
        $horizon = $clock->horizon($start, null);
        for ($i = 0; $i < 60; $i++) {
            $date = GroupCalendar::addDays($horizon['from'], $i);
            foreach ($fields['schedules'] as $slot) {
                $expected += GroupCalendar::weekday($date) === $slot['dayOfWeek'] ? 1 : 0;
            }
        }
        $this->assertSame($expected, $classCount);
        $this->assertSame((int) ceil($classCount / 500), $create['class_writes']);
        $this->assertSame((int) ceil($classCount * $members / 500), $create['class_trainer_writes']);
        $this->assertSame(3 + $create['class_writes'] + $create['class_trainer_writes'], $create['domain_writes']);
        $this->assertSame($classCount * $members, $this->assignmentCount($id));
        $this->emitPerformanceMetrics('GROUPS_WRITE_PERF', $scale + ['case' => 'create', 'slots' => $slots, 'trainers' => $members, 'affected_classes' => $classCount] + $create);

        $versions = DB::table('activity_group_schedules')->where('group_id', $id)->orderBy('day_of_week')->orderBy('start_time')->get();
        if ($slots === 50 && $scale['classes'] === 100000) {
            // Approved maximum reconciliation workload: previously
            // materialized pristine future keys beyond the rolling horizon.
            // Seed those facts explicitly; ordinary Create never generates
            // beyond its normal 60-day window.
            $this->extendToThousand($clock, $id, $versions, $start, $members);
            $classCount = 1000;
        }
        $ids = DB::table('activity_classes')->where('group_id', $id)->orderBy('id')->pluck('id')->all();
        $this->assertCount($classCount, $ids);
        $path = self::URL.'/'.$id;
        unset($fields['activityId']);
        $fields['isActive'] = true;
        $fields['schedules'] = [];
        foreach ($versions as $slot) {
            $fields['schedules'][] = ['slotKey' => $slot->slot_key, 'dayOfWeek' => (int) $slot->day_of_week,
                'startTime' => substr($slot->start_time, 0, 5), 'endTime' => substr($slot->end_time, 0, 5)];
        }
        $now = hrtime(true);
        $noop = $this->writeMetrics($admin->request('PUT', $path, $fields, $this->performanceOptions()), 200, $now);
        $this->assertSame(0, $noop['domain_writes']);
        $this->emitPerformanceMetrics('GROUPS_WRITE_PERF', $scale + ['case' => 'noop', 'slots' => $slots, 'trainers' => $members, 'affected_classes' => $classCount] + $noop);
        $changed = $this->shiftPerformanceSchedules($fields, 1);
        $now = hrtime(true);
        $update = $this->writeMetrics($admin->request('PUT', $path, $changed, $this->performanceOptions()), 200, $now);
        $this->assertSame((int) ceil($classCount / 500), $update['class_writes']);
        $this->assertSame(0, $update['class_trainer_writes']);
        $this->assertSame($ids, DB::table('activity_classes')->where('group_id', $id)->orderBy('id')->pluck('id')->all());
        $this->assertSame($classCount * $members, $this->assignmentCount($id));
        $this->emitPerformanceMetrics('GROUPS_WRITE_PERF', $scale + ['case' => 'update', 'slots' => $slots, 'trainers' => $members, 'affected_classes' => $classCount] + $update);

        if ($slots === 1) {
            $next = $this->shiftPerformanceSchedules($changed, 1);
            $now = hrtime(true);
            [$one, $two] = $this->race(
                $admin->prepare('PUT', $path, $next, $this->performanceOptions('activity-performance-hold-update', 'first')),
                $second->prepare('PUT', $path, $next, $this->performanceOptions('activity-performance', 'second')),
                'manager', 'Groups performance native contention',
            );
            $firstMetrics = $this->writeMetrics($one, 200, $now);
            $secondMetrics = $this->writeMetrics($two, 200, $now);
            // Shared outer wall time is not either individual request latency.
            unset($firstMetrics['wall_ms'], $secondMetrics['wall_ms']);
            $this->emitPerformanceMetrics('GROUPS_CONTENTION_PERF', $scale + ['barrier_elapsed_ms' => $this->performanceElapsedMs($now),
                'first' => $firstMetrics, 'second' => $secondMetrics, 'scope' => 'deliberate barrier; wall includes both requests']);
            $this->assertSame($ids, DB::table('activity_classes')->where('group_id', $id)->orderBy('id')->pluck('id')->all());
        }
        if ($slots === 50 && $scale['classes'] === 100000) {
            $this->measureMaxPending($admin, $clock, $id, $start, $scale);
            $this->assertSame($ids, DB::table('activity_classes')->where('group_id', $id)->orderBy('id')->pluck('id')->all());
            $this->assertSame($classCount * $members, $this->assignmentCount($id));
        }
        $now = hrtime(true);
        $delete = $this->writeMetrics($admin->request('DELETE', $path, null, $this->performanceOptions()), 200, $now);
        $this->assertSame((int) ceil($classCount / 500), $delete['class_writes']);
        $this->assertSame((int) ceil($classCount * $members / 500), $delete['class_trainer_writes']);
        $this->assertSame(0, DB::table('activity_classes')->where('group_id', $id)->count());
        $this->assertSame(0, DB::table('activity_groups')->where('id', $id)->count());
        $this->assertSame(0, DB::table('activity_class_trainers')->whereIn('class_id', $ids)->count());
        $this->emitPerformanceMetrics('GROUPS_WRITE_PERF', $scale + ['case' => 'delete', 'slots' => $slots, 'trainers' => $members, 'affected_classes' => $classCount] + $delete);
    }

    private function measureMaxPending(AuthenticationBrowser $admin, GroupCalendar $clock, int $id, string $start, array $scale): void
    {
        // The existing 1000 materialized occurrences finish before any of
        // these synthetic pending revisions. Alternate 10 eligible trainers
        // and slot times so consecutive versions are genuinely distinct.
        $boundary = GroupCalendar::addDays($start, 20 * 7);
        $this->assertLessThanOrEqual($clock->planningLimit(), GroupCalendar::addDays($boundary, 11 * 7));
        $base = DB::table('activity_group_schedules')->where('group_id', $id)->orderBy('id')->get();
        $this->assertCount(50, $base);
        $this->assertSame(50, DB::table('activity_group_schedules')->where('group_id', $id)->update(['effective_to' => $boundary]));
        $this->assertSame(10, DB::table('activity_group_trainers')->where('group_id', $id)->update(['effective_to' => $boundary]));
        $slots = $members = $expectedBoundaries = [];
        for ($revision = 0; $revision < 12; $revision++) {
            $from = GroupCalendar::addDays($boundary, $revision * 7);
            $to = $revision === 11 ? null : GroupCalendar::addDays($from, 7);
            $expectedBoundaries[] = $from;
            foreach ($revision % 2 === 0 ? range(11, 20) : range(1, 10) as $employee) {
                $members[] = ['group_id' => $id, 'employee_id' => $employee, 'effective_from' => $from, 'effective_to' => $to];
            }
            foreach ($base as $slot) {
                $time = static function (string $value) use ($revision): string {
                    [$hour, $minute] = explode(':', $value);

                    return sprintf('%02d:%02d:00', (int) $hour, (int) $minute + (1 - $revision % 2));
                };
                $slots[] = ['group_id' => $id, 'slot_key' => $slot->slot_key, 'day_of_week' => (int) $slot->day_of_week,
                    'start_time' => $time($slot->start_time), 'end_time' => $time($slot->end_time),
                    'effective_from' => $from, 'effective_to' => $to];
            }
        }
        $this->insertChunks('activity_group_schedules', $slots);
        $this->insertChunks('activity_group_trainers', $members);
        $url = self::URL.'/'.$id;
        [$data, $plans, $directMs] = $this->measureSql(fn () => app(ActivityGroupsQuery::class)->detail($id, Request::create($url)), 4);
        $this->assertCount(650, $data['schedules']);
        $this->assertCount(130, $data['trainers']);
        $this->assertSame([$start, ...$expectedBoundaries], array_values(array_unique(array_column($data['schedules'], 'effectiveFrom'))));
        $this->assertSame([$start, ...$expectedBoundaries], array_values(array_unique(array_column($data['trainers'], 'effectiveFrom'))));
        $this->emitPerformanceMetrics('GROUPS_MAX_PENDING_PERF', $scale + ['actual_groups' => DB::table('activity_groups')->count(),
            'actual_classes' => DB::table('activity_classes')->count(), 'schedule_rows' => 650, 'trainer_rows' => 130,
            'pending_boundaries' => 12, 'domain_selects' => 4, 'direct_ms' => $directMs, 'plans' => $plans]
            + $this->sampleRead($admin, $url, $data, 20, 4, 0));
    }

    private function extendToThousand(GroupCalendar $clock, int $id, iterable $versions, string $start, int $members): void
    {
        $known = DB::table('activity_classes')->where('group_id', $id)->get(['slot_key', 'occurrence_week'])
            ->mapWithKeys(static fn ($row): array => [$row->slot_key.'|'.$row->occurrence_week => true])->all();
        $lastId = (int) DB::table('activity_classes')->max('id');
        $rows = $links = [];
        for ($week = 0; $week < 20; $week++) {
            $sunday = GroupCalendar::addDays($start, $week * 7);
            foreach ($versions as $slot) {
                if (isset($known[$slot->slot_key.'|'.$sunday])) {
                    continue;
                }
                $date = GroupCalendar::addDays($sunday, (int) $slot->day_of_week);
                $interval = $clock->interval($date, substr($slot->start_time, 0, 5), substr($slot->end_time, 0, 5));
                $rows[] = ['id' => ++$lastId, 'group_id' => $id, 'schedule_id' => $slot->id, 'slot_key' => $slot->slot_key,
                    'occurrence_week' => $sunday, 'starts_at' => $interval['startsAt']->format('Y-m-d H:i:s'), 'ends_at' => $interval['endsAt']->format('Y-m-d H:i:s')];
                for ($employee = 1; $employee <= $members; $employee++) {
                    $links[] = ['class_id' => $lastId, 'employee_id' => $employee];
                }
            }
        }
        $this->insertChunks('activity_classes', $rows);
        $this->insertChunks('activity_class_trainers', $links);
        $this->assertSame(1000, DB::table('activity_classes')->where('group_id', $id)->count());
        $this->assertSame(1000 * $members, $this->assignmentCount($id));
    }

    private function assignmentCount(int $id): int
    {
        return DB::table('activity_class_trainers as t')->join('activity_classes as c', 'c.id', '=', 't.class_id')->where('c.group_id', $id)->count();
    }

    private function shiftPerformanceSchedules(array $fields, int $minutes): array
    {
        foreach ($fields['schedules'] as &$slot) {
            foreach (['startTime', 'endTime'] as $key) {
                [$hour, $minute] = explode(':', $slot[$key]);
                $slot[$key] = $this->formatPerformanceTime((int) $hour * 60 + (int) $minute + $minutes);
            }
        }
        unset($slot);

        return $fields;
    }

    private function formatPerformanceTime(int $minute): string
    {
        return sprintf('%02d:%02d', intdiv($minute, 60), $minute % 60);
    }

    private function insertChunks(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function measureSql(callable $read, int $expected): array
    {
        $this->statements = [];
        $this->capture = true;
        $start = hrtime(true);
        try {
            $result = $read();
            $elapsed = $this->performanceElapsedMs($start);
        } finally {
            $this->capture = false;
        }
        $this->assertCount($expected, $this->statements);
        $plans = [];
        foreach ($this->statements as $entry) {
            $explain = DB::select('EXPLAIN '.$entry['sql'], $entry['bindings']);
            $analyze = DB::select('EXPLAIN ANALYZE '.$entry['sql'], $entry['bindings']);
            $this->assertNotEmpty($explain);
            $this->assertNotEmpty($analyze);
            $plans[] = ['sql' => $entry['sql'],
                'explain' => array_map(static fn ($row): array => array_intersect_key((array) $row, array_flip(['table', 'type', 'possible_keys', 'key', 'rows', 'filtered', 'Extra'])), $explain),
                'analyze' => array_map(static fn ($row) => array_values((array) $row)[0], $analyze)];
        }
        $this->statements = [];

        return [$result, $plans, $elapsed];
    }

    private function sampleRead(AuthenticationBrowser $admin, string $url, array $expected, int $samples, ?int $domain, int $providers): array
    {
        $times = $queries = $readiness = $readinessReads = $authorityReads = $otherQueries = $peak = $rss = [];
        $bytes = 0;
        for ($i = 0; $i < $samples; $i++) {
            $now = hrtime(true);
            $response = $admin->request('GET', $url, options: $this->performanceOptions());
            $times[] = $this->performanceElapsedMs($now);
            $this->assertSame(200, $response->status, $response->body);
            $this->assertSame($expected, $response->json()['data']);
            $this->assertSame('0', $response->header('X-Test-Group-Writes'));
            $this->assertSame((string) $providers, $response->header('X-Test-Select-Reads'));
            if ($domain !== null) {
                $this->assertSame($domain, (int) $response->header('X-Test-Group-Reads') + (int) $response->header('X-Test-Activity-Reads'));
            }
            $readiness[] = (int) $response->header('X-Test-Group-Ready-Checks');
            $this->assertSame(1, end($readiness));
            $queries[] = (int) $response->header('X-Test-Query-Count');
            $readinessReads[] = (int) $response->header('X-Test-Readiness-Shape-Reads');
            $authorityReads[] = (int) $response->header('X-Test-Authority-Shape-Reads');
            $otherQueries[] = end($queries) - ($domain ?? $providers) - end($readinessReads) - end($authorityReads);
            $this->assertGreaterThanOrEqual(1, end($readinessReads));
            $this->assertGreaterThanOrEqual(1, end($authorityReads));
            $this->assertGreaterThanOrEqual(0, end($otherQueries));
            $peak[] = (int) $response->header('X-Test-Php-Peak-Bytes');
            $rss[] = (int) $response->header('X-Test-Process-Peak-Rss');
            $bytes = max($bytes, strlen($response->body));
            $this->assertGreaterThan(0, end($peak));
            $this->assertGreaterThan(0, end($rss));
        }

        return ['samples' => $samples, 'http_ms' => $this->summarizePerformanceSamples($times), 'http_queries' => $queries,
            'groups_readiness_checks' => $readiness, 'readiness_shape_selects' => $readinessReads, 'authority_shape_selects' => $authorityReads,
            'other_queries' => $otherQueries, 'php_peak_bytes' => max($peak), 'process_peak_rss_kib' => max($rss),
            'payload_bytes' => $bytes, 'provider_selects' => $providers];
    }

    private function writeMetrics(AuthenticationHttpResponse $response, int $status, int $start): array
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame('committed', $response->header('X-Test-Activity-Outcome'));
        $result = ['wall_ms' => $this->performanceElapsedMs($start), 'domain_writes' => (int) $response->header('X-Test-Group-Writes'),
            'class_writes' => (int) $response->header('X-Test-Class-Writes'), 'class_trainer_writes' => (int) $response->header('X-Test-Class-Trainer-Writes'),
            'readiness_shape_selects' => (int) $response->header('X-Test-Readiness-Shape-Reads'),
            'authority_shape_selects' => (int) $response->header('X-Test-Authority-Shape-Reads'),
            'http_queries' => (int) $response->header('X-Test-Query-Count'), 'php_peak_bytes' => (int) $response->header('X-Test-Php-Peak-Bytes'),
            'process_peak_rss_kib' => (int) $response->header('X-Test-Process-Peak-Rss'), 'payload_bytes' => strlen($response->body)];
        foreach (['manager_wait_ms' => 'Lock-Wait-Ms', 'manager_hold_ms' => 'Lock-Span-Ms', 'commit_ms' => 'Commit-Ms'] as $key => $header) {
            $value = $response->header('X-Test-Activity-'.$header);
            $this->assertNotNull($value);
            $this->assertGreaterThanOrEqual(0, (float) $value);
            $result[$key] = (float) $value;
        }
        $this->assertGreaterThan(0, $result['php_peak_bytes']);
        $this->assertGreaterThan(0, $result['process_peak_rss_kib']);

        return $result;
    }

    private function performanceOptions(string $mode = 'activity-performance', ?string $barrier = null): array
    {
        $headers = ['X-Identity-Test-Mode' => $mode];
        if ($barrier !== null) {
            $headers['X-Identity-Test-Barrier'] = $barrier;
        }

        return ['headers' => $headers];
    }

    private function summarizePerformanceSamples(array $values): array
    {
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $middle = intdiv($count, 2);
        $result = ['median' => $count % 2 ? $values[$middle] : ($values[$middle - 1] + $values[$middle]) / 2, 'max' => max($values)];
        if ($count >= 20) {
            $result['p95'] = $values[(int) ceil($count * 0.95) - 1];
        }

        return $result;
    }

    private function performanceElapsedMs(int $start): float
    {
        return round((hrtime(true) - $start) / 1000000, 3);
    }

    private function emitPerformanceMetrics(string $marker, array $metrics): void
    {
        fwrite(STDOUT, $marker.' '.json_encode($metrics, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }
}

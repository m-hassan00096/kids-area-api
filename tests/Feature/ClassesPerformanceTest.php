<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Queries\ActivityClassesQuery;
use Modules\Activities\Support\ActivityClassInput;
use Modules\Activities\Support\GroupCalendar;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuthenticationBrowser;

final class ClassesPerformanceTest extends AuthenticationHttpTestCase
{
    private const URL = '/api/v1/activity-classes';

    private bool $capture = false;

    private array $statements = [];

    public static function scales(): array
    {
        return [[20, 100, 5000], [100, 250, 25000], [200, 500, 100000]];
    }

    #[DataProvider('scales')]
    public function test_measure_registered_class_reads_at_approved_scales(int $activities, int $groups, int $classes): void
    {
        $actor = $this->user('Classes.Read.Performance', 'reception');
        $reader = $this->browser($this->server());
        $this->assertSame(200, $reader->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($reader->timeMs, 1000)), config('app.business_timezone'));
        $anchor = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $start = hrtime(true);
        $fixture = $this->seedScale($activities, $groups, $classes, $clock, $anchor);
        $scale = compact('activities', 'groups', 'classes');
        $before = $this->readInventory();
        $this->assertSame($activities, $before['activities']);
        $this->assertSame($groups, $before['activity_groups']);
        $this->assertSame($classes, $before['activity_classes']);
        $this->assertSame(12, DB::table('activity_group_schedules')->where('group_id', 1)->where('slot_key', $this->slotKey(1, 0))->where('effective_from', '>', $anchor)->count());
        $this->emit('CLASSES_READ_PERF_ENV', $scale + [
            'php' => PHP_VERSION, 'mysql' => DB::selectOne('SELECT VERSION() AS version')->version,
            'fixture_ms' => $this->elapsed($start), 'density' => $fixture['density'],
            'pending_boundaries' => 12, 'oldest_group_weeks' => 520,
            'links' => $before['activity_class_trainers'], 'scope' => 'guarded synthetic data; not production SLA',
        ]);
        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            if ($this->capture && str_starts_with(strtolower($sql), 'select ')) {
                $this->statements[] = ['sql' => $sql, 'bindings' => $bindings];
            }
        });

        $week = GroupCalendar::addDays($anchor, -7);
        $wideEnd = GroupCalendar::addDays($anchor, 23);
        $actualWeek = $fixture['active'] * 5;
        $expectedWide = $fixture['active'] * 18 + $fixture['upcoming'] * 13 - 1;
        $denseEnd = GroupCalendar::addDays($fixture['denseDate'], 2);
        $oneWeek = ['dateFrom' => $week, 'dateTo' => GroupCalendar::addDays($anchor, -1)];
        $wide = ['dateFrom' => $week, 'dateTo' => $wideEnd];
        $dense = ['dateFrom' => $fixture['denseDate'], 'dateTo' => $denseEnd];
        $narrow = $oneWeek + ['groupId' => 1];
        $narrowMixed = $wide + ['groupId' => 1];
        $actual31 = ['dateFrom' => GroupCalendar::addDays($anchor, -28), 'dateTo' => GroupCalendar::addDays($anchor, 2), 'isMaterialized' => 1];
        $actual31Total = $this->independentActualCount($clock, $actual31['dateFrom'], $actual31['dateTo']);
        $skewTotal = $this->independentActualCount($clock, $oneWeek['dateFrom'], $oneWeek['dateTo'], 1);
        $cases = [
            ['actual-week', $oneWeek + ['isMaterialized' => 1], 1, 15, 20, $actualWeek],
            ['actual-31-days', $actual31, 1, 100, 20, $actual31Total],
            ['actual-dense-middle', $dense + ['isMaterialized' => 1], max(1, intdiv((int) ceil($fixture['density'] / 100), 2)), 100, 20, $fixture['density']],
            ['actual-dense-last', $dense + ['isMaterialized' => 1], (int) ceil($fixture['density'] / 100), 100, 3, $fixture['density']],
            ['actual-out-of-range', $dense + ['isMaterialized' => 1], PHP_INT_MAX, 100, 3, $fixture['density']],
            ['actual-trainer-skew', $oneWeek + ['isMaterialized' => 1, 'trainerId' => 1], 1, 100, 20, $skewTotal],
            ['actual-activity-group', $narrow + ['isMaterialized' => 1, 'activityId' => 1, 'status' => 1], 1, 15, 3, 5],
            ['mixed-narrow', $narrowMixed, 1, 100, 20, 22],
            ['mixed-wide', $wide, 1, 100, 20, $actualWeek + $expectedWide],
            ['mixed-wide-middle', $wide, max(1, intdiv((int) ceil(($actualWeek + $expectedWide) / 100), 2)), 100, 3, $actualWeek + $expectedWide],
            ['mixed-wide-last', $wide, (int) ceil(($actualWeek + $expectedWide) / 100), 100, 3, $actualWeek + $expectedWide],
            ['mixed-out-of-range', $wide, PHP_INT_MAX, 100, 3, $actualWeek + $expectedWide],
            ['expected-narrow', $narrowMixed + ['isMaterialized' => 0], 1, 100, 20, 17],
            ['expected-wide', $wide + ['isMaterialized' => 0], 1, 100, 20, $expectedWide],
            ['expected-outside-window-suppression', ['dateFrom' => $anchor, 'dateTo' => GroupCalendar::addDays($anchor, 6), 'groupId' => 1, 'isMaterialized' => 0], 1, 15, 3, 4],
        ];
        if ($fixture['density'] === 20001) {
            $cases[] = ['mixed-exact-cap', ['dateFrom' => $fixture['denseDate'], 'dateTo' => GroupCalendar::addDays($fixture['denseDate'], 1), 'groupId' => 2], 200, 100, 20, 20000];
            $cases[] = ['mixed-cap-plus-one', $dense + ['groupId' => 2], 1, 100, 20, null];
            $cases[] = ['mixed-narrowed-after-cap', ['dateFrom' => $denseEnd, 'dateTo' => $denseEnd, 'groupId' => 2], 1, 100, 3, 1];
        }
        foreach ($cases as [$label, $filter, $page, $perPage, $samples, $total]) {
            $url = self::URL.'?'.http_build_query(['filter' => $filter, 'page' => $page, 'perPage' => $perPage]);
            $request = Request::create($url);
            $criteria = ActivityClassInput::index($request);
            [$data, $plans, $domain, $directMs] = $this->measure(fn () => app(ActivityClassesQuery::class)->index($criteria, $request), $total === null);
            if ($total === null) {
                $this->assertSame(['code' => 'CLASS_CALENDAR_LIMIT'], $data);
            } else {
                $last = max(1, (int) ceil($total / $perPage));
                $this->assertSame(['total' => $total, 'currentPage' => $page, 'perPage' => $perPage, 'lastPage' => $last], $data['pagination'], $label);
                $this->assertCount($page <= $last ? min($perPage, max(0, $total - ($page - 1) * $perPage)) : 0, $data['items']);
                if ($label === 'expected-outside-window-suppression') {
                    $this->assertNotContains($this->slotKey(1, 0), array_column($data['items'], 'slotKey'));
                    $this->assertSame([null, null, null, null], array_column($data['items'], 'id'));
                }
            }
            $actualOnly = ($filter['isMaterialized'] ?? null) === 1 || isset($filter['status']);
            $maximum = $actualOnly ? (($data['items'] ?? []) === [] ? 1 : 3) : 48;
            $this->assertLessThanOrEqual($maximum, $domain, $label);
            $metrics = $this->sample($reader, $url, $data, $samples, $domain, $total === null ? 409 : 200);
            $this->emit('CLASSES_READ_PERF', $scale + ['case' => $label, 'total' => $total, 'domain_selects' => $domain, 'direct_ms' => $directMs, 'plans' => $plans] + $metrics);
        }

        $id = $fixture['movedId'];
        $url = self::URL.'/'.$id;
        [$data, $plans, $domain, $directMs] = $this->measure(fn () => app(ActivityClassesQuery::class)->detail($id, Request::create($url)), false);
        $this->assertSame($id, $data['id']);
        $this->assertSame($anchor, $data['occurrenceWeek']);
        $this->assertCount(10, $data['trainers']);
        $this->assertSame(2, $domain);
        $this->emit('CLASSES_READ_PERF', $scale + ['case' => 'detail', 'total' => 1, 'domain_selects' => $domain, 'direct_ms' => $directMs, 'plans' => $plans] + $this->sample($reader, $url, $data, 20, $domain));
        $this->assertSame($before, $this->readInventory());
    }

    private function seedScale(int $activities, int $groups, int $classes, GroupCalendar $clock, string $anchor): array
    {
        for ($id = 1; $id <= $activities; $id++) {
            DB::table('activities')->insert([
                'id' => $id, 'name' => 'Synthetic calendar activity '.$id,
                'supports_hourly' => false, 'supports_subscription' => true, 'monthly_price' => '100.00', 'is_active' => $id % 7 !== 0,
            ]);
        }
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic calendar benchmark job']);
        $employees = [];
        for ($id = 1; $id <= $groups + 10; $id++) {
            $employees[] = ['id' => $id, 'job_id' => $job, 'name' => 'Synthetic calendar trainer '.$id, 'attendance_type' => 2, 'is_active' => $id % 13 !== 0];
        }
        $this->insertChunks('employees', $employees);
        $oldest = GroupCalendar::addDays($anchor, -520 * 7);
        $denseDate = GroupCalendar::addDays($anchor, -100 * 7);
        $density = min(20001, intdiv($classes, 3));
        $rows = $members = $schedules = $versions = $historical = [];
        $active = $upcoming = $scheduleId = 0;
        for ($group = 1; $group <= $groups; $group++) {
            $isUpcoming = $group % 10 === 0;
            $isExpired = $group % 4 === 0 && ! $isUpcoming;
            $first = $group === 2 ? $denseDate : ($isUpcoming ? GroupCalendar::addDays($anchor, 7) : $oldest);
            $end = $group === 2 ? GroupCalendar::addDays($denseDate, 2) : ($isExpired ? GroupCalendar::addDays($anchor, -8) : null);
            $rows[] = [
                'id' => $group, 'activity_id' => ($group - 1) % $activities + 1,
                'name' => 'Synthetic calendar group '.$group, 'start_date' => $first, 'end_date' => $end, 'is_active' => $group % 6 !== 0,
            ];
            if ($group !== 2) {
                if ($isUpcoming) {
                    $upcoming++;
                } else {
                    $historical[$group] = $isExpired ? 2 : 1;
                    if (! $isExpired) {
                        $active++;
                    }
                }
            }
            $trainerIds = $group === 1 ? range(1, 10) : [$group + 10];
            $boundaries = [$first];
            if ($group === 1) {
                $boundaries[] = GroupCalendar::addDays($anchor, -70 * 7);
                for ($i = 1; $i <= 12; $i++) {
                    $boundaries[] = GroupCalendar::addDays($anchor, $i * 7);
                }
            }
            foreach ($boundaries as $version => $from) {
                $to = $boundaries[$version + 1] ?? null;
                foreach ($trainerIds as $trainer) {
                    $members[] = ['group_id' => $group, 'employee_id' => $trainer, 'effective_from' => $from, 'effective_to' => $to];
                }
                foreach ($group === 2 ? [6] : range(0, 4) as $day) {
                    $schedule = [
                        'id' => ++$scheduleId, 'group_id' => $group, 'slot_key' => $this->slotKey($group, $day),
                        'day_of_week' => $day, 'start_time' => $version % 2 === 0 ? '09:00:00' : '10:00:00',
                        'end_time' => $version % 2 === 0 ? '10:00:00' : '11:00:00', 'effective_from' => $from, 'effective_to' => $to,
                    ];
                    $schedules[] = $schedule;
                    $versions[$group][$day][] = $schedule;
                }
            }
        }
        $this->insertChunks('activity_groups', $rows);
        $this->insertChunks('activity_group_trainers', $members);
        $this->insertChunks('activity_group_schedules', $schedules);

        // A compact dense historic exceptional fixture deliberately stresses
        // read cardinality. It is not a claim about feasible trainer loads.
        $id = 0;
        $resolved = [];
        for ($offset = 0; $offset < 3; $offset++) {
            $date = GroupCalendar::addDays($denseDate, $offset);
            $interval = $clock->interval($date, '13:00', '14:00');
            $count = $offset === 0 ? $density - 2 : 1;
            for ($remaining = $count; $remaining > 0; $remaining -= 500) {
                $batch = $links = [];
                for ($i = 0; $i < min(500, $remaining); $i++) {
                    $batch[] = [
                        'id' => ++$id, 'group_id' => 2, 'is_exceptional' => true, 'status' => 1,
                        'starts_at' => $interval['startsAt']->format('Y-m-d H:i:s'), 'ends_at' => $interval['endsAt']->format('Y-m-d H:i:s'),
                    ];
                    $links[] = ['class_id' => $id, 'employee_id' => 1];
                }
                $this->insertChunks('activity_classes', $batch);
                $this->insertChunks('activity_class_trainers', $links);
            }
        }
        $remaining = $classes - $density - 1;
        $each = intdiv($remaining, count($historical));
        $extra = $remaining % count($historical);
        foreach ($historical as $group => $lastOffset) {
            $count = $each + (int) ($extra-- > 0);
            $batch = $links = [];
            for ($i = 0; $i < $count; $i++) {
                $week = GroupCalendar::addDays($anchor, -7 * ($lastOffset + intdiv($i, 5) * ($group === 1 ? 7 : 1)));
                $day = $i % 5;
                $date = GroupCalendar::addDays($week, $day);
                $slot = $this->versionAt($versions[$group][$day], $date);
                $key = $date.' '.$slot['start_time'];
                $interval = $resolved[$key] ??= $clock->interval($date, substr($slot['start_time'], 0, 5), substr($slot['end_time'], 0, 5));
                $batch[] = [
                    'id' => ++$id, 'group_id' => $group, 'schedule_id' => $slot['id'], 'slot_key' => $slot['slot_key'],
                    'occurrence_week' => $week, 'starts_at' => $interval['startsAt']->format('Y-m-d H:i:s'),
                    'ends_at' => $interval['endsAt']->format('Y-m-d H:i:s'), 'status' => $i % 7 === 6 ? 2 : 1,
                ];
                foreach ($group === 1 ? range(1, 10) : ($i % 5 === 0 ? [1, $group + 10] : [$group + 10]) as $trainer) {
                    $links[] = ['class_id' => $id, 'employee_id' => $trainer];
                }
            }
            $this->insertChunks('activity_classes', $batch);
            $this->insertChunks('activity_class_trainers', $links);
        }
        // Stored identity wins even when its actual time lies outside the
        // requested nominal week and the wider calendar display range.
        $slot = $this->versionAt($versions[1][0], $anchor);
        $moved = $clock->interval(GroupCalendar::addDays($anchor, 40), '15:00', '16:00');
        $movedId = ++$id;
        DB::table('activity_classes')->insert([
            'id' => $movedId, 'group_id' => 1, 'schedule_id' => $slot['id'], 'slot_key' => $slot['slot_key'],
            'occurrence_week' => $anchor, 'starts_at' => $moved['startsAt']->format('Y-m-d H:i:s'),
            'ends_at' => $moved['endsAt']->format('Y-m-d H:i:s'), 'status' => 0,
        ]);
        $this->insertChunks('activity_class_trainers', array_map(static fn (int $trainer): array => ['class_id' => $movedId, 'employee_id' => $trainer], range(1, 10)));
        $this->assertSame($classes, $id);

        return compact('denseDate', 'density', 'active', 'upcoming', 'movedId');
    }

    private function slotKey(int $group, int $day): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $group * 10 + $day);
    }

    private function versionAt(array $versions, string $date): array
    {
        foreach ($versions as $version) {
            if ($version['effective_from'] <= $date && ($version['effective_to'] === null || $date < $version['effective_to'])) {
                return $version;
            }
        }
        $this->fail('Missing synthetic effective version.');
    }

    private function insertChunks(string $table, array $rows): void
    {
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table($table)->insert($chunk);
        }
    }

    private function independentActualCount(GroupCalendar $clock, string $from, string $to, ?int $trainer = null): int
    {
        $query = DB::table('activity_classes as c');
        $ranges = $clock->localDateRanges($from, $to);
        $query->where(function ($outer) use ($ranges): void {
            foreach ($ranges as $range) {
                $outer->orWhere(fn ($q) => $q->where('c.starts_at', '>=', $range['from']->format('Y-m-d H:i:s'))->where('c.starts_at', '<', $range['until']->format('Y-m-d H:i:s')));
            }
        });
        if ($trainer !== null) {
            $query->join('activity_class_trainers as t', 't.class_id', '=', 'c.id')->where('t.employee_id', $trainer);
        }

        return $query->count();
    }

    private function measure(callable $operation, bool $limit): array
    {
        $this->statements = [];
        $this->capture = true;
        $start = hrtime(true);
        try {
            $data = $operation();
            $this->assertFalse($limit, 'Expected calendar limit refusal.');
        } catch (BusinessException $failure) {
            $this->assertTrue($limit);
            $this->assertSame(409, $failure->httpStatus);
            $this->assertSame('CLASS_CALENDAR_LIMIT', $failure->errorCode);
            $data = ['code' => $failure->errorCode];
        } finally {
            $this->capture = false;
        }
        $elapsed = $this->elapsed($start);
        $plans = [];
        foreach ($this->statements as $entry) {
            // Exact captured SQL and bound synthetic parameters are executed,
            // never emitted. Report only safe plan metadata and row/loop
            // observations, not raw plan strings with embedded bindings.
            $explain = DB::select('EXPLAIN '.$entry['sql'], $entry['bindings']);
            $beforeHandlers = $this->handlerReads();
            $analyze = DB::select('EXPLAIN ANALYZE '.$entry['sql'], $entry['bindings']);
            $handlerOperations = $this->handlerReads() - $beforeHandlers;
            $this->assertGreaterThanOrEqual(0, $handlerOperations);
            $this->assertNotEmpty($explain);
            $this->assertNotEmpty($analyze);
            $nodes = [];
            foreach ($analyze as $row) {
                preg_match_all('/actual time=([0-9.eE+-]+)\.\.([0-9.eE+-]+) rows=([0-9.eE+-]+) loops=([0-9.eE+-]+)/', (string) array_values((array) $row)[0], $matches, PREG_SET_ORDER);
                foreach ($matches as $node) {
                    $nodes[] = ['last_ms' => (float) $node[2], 'rows_per_loop' => (float) $node[3], 'loops' => (float) $node[4]];
                }
            }
            // Condense repeated exact identity tuple plans; retain actual
            // physical iterator totals separately from estimated rows.
            $plans[] = [
                'bindings_count' => count($entry['bindings']),
                'estimated' => array_map(static fn ($row): array => array_intersect_key((array) $row, array_flip(['table', 'type', 'key', 'rows', 'filtered', 'Extra'])), $explain),
                'actual_nodes' => count($nodes),
                'analyze_handler_reads' => $handlerOperations,
                'iterator_rows_times_loops' => array_sum(array_map(static fn (array $node): float => $node['rows_per_loop'] * $node['loops'], $nodes)),
                'root' => $nodes[0] ?? null,
            ];
        }
        $domain = count($this->statements);
        $this->statements = [];

        return [$data, $plans, $domain, $elapsed];
    }

    private function handlerReads(): int
    {
        // Same session as the executed EXPLAIN ANALYZE, without logging
        // statement text, parameter values or native server diagnostics.
        $rows = DB::connection()->getPdo()->query("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_key', 'Handler_read_next', 'Handler_read_prev', 'Handler_read_rnd', 'Handler_read_rnd_next', 'Handler_read_first', 'Handler_read_last')")->fetchAll(PDO::FETCH_KEY_PAIR);

        return array_sum(array_map(static fn ($value): int => (int) $value, $rows));
    }

    private function sample(AuthenticationBrowser $reader, string $url, array $expected, int $samples, int $domain, int $status = 200): array
    {
        $wall = $queries = $readiness = $authority = $handlers = $peaks = $rss = $payload = $other = [];
        for ($i = 0; $i < $samples; $i++) {
            $start = hrtime(true);
            $response = $reader->request('GET', $url, options: ['headers' => ['X-Identity-Test-Mode' => 'classes-performance-read', 'X-Identity-Test-Inspect' => '1']]);
            $wall[] = $this->elapsed($start);
            $this->assertSame($status, $response->status, $response->body);
            $this->assertSame($expected, $response->json()[$status === 200 ? 'data' : 'errors']);
            $this->assertSame('0', $response->header('X-Test-Group-Writes'));
            $this->assertSame('0', $response->header('X-Test-Activity-Writes'));
            $this->assertSame('0', $response->header('X-Test-Classes-Read-Locks'));
            $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
            $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
            $this->assertSame('1', $response->header('X-Test-Users-Snapshot'));
            $this->assertSame('1', $response->header('X-Test-Group-Ready-Checks'));
            $this->assertSame((string) $domain, $response->header('X-Test-Class-Domain-Reads'));
            $this->assertSame('128M', $response->header('X-Test-Classes-Memory-Limit'));
            $queries[] = (int) $response->header('X-Test-Query-Count');
            $readiness[] = (int) $response->header('X-Test-Readiness-Shape-Reads');
            $authority[] = (int) $response->header('X-Test-Authority-Shape-Reads');
            $other[] = end($queries) - $domain - end($readiness) - end($authority);
            $this->assertGreaterThanOrEqual(0, end($other));
            $this->assertGreaterThan(0, end($readiness));
            $this->assertGreaterThan(0, end($authority));
            $handlers[] = (int) $response->header('X-Test-Classes-Handler-Reads');
            $peaks[] = (int) $response->header('X-Test-Php-Peak-Bytes');
            $rss[] = (int) $response->header('X-Test-Process-Peak-Rss');
            $payload[] = strlen($response->body);
            $this->assertGreaterThan(0, end($handlers));
            $this->assertGreaterThan(0, end($peaks));
            $this->assertGreaterThan(0, end($rss));
        }
        sort($wall, SORT_NUMERIC);
        $middle = intdiv($samples, 2);
        $latency = ['median' => $samples % 2 === 1 ? $wall[$middle] : ($wall[$middle - 1] + $wall[$middle]) / 2, 'max' => max($wall)];
        if ($samples >= 20) {
            $latency['p95'] = $wall[(int) ceil($samples * 0.95) - 1];
        }
        $peak = max($peaks);
        // Report even a missed proposed memory gate before the test fails.
        $this->emit('CLASSES_READ_MEMORY', ['case_status' => $status, 'peak_bytes' => $peak, 'target_bytes' => 96 * 1024 * 1024, 'limit_bytes' => 128 * 1024 * 1024]);
        $this->assertLessThanOrEqual(96 * 1024 * 1024, $peak, 'Proposed managed peak exceeded; review measured evidence rather than raise limits.');

        return [
            'samples' => $samples, 'http_ms' => $latency, 'http_queries' => $queries,
            'readiness_shape_selects' => $readiness, 'authority_shape_selects' => $authority, 'other_queries' => $other,
            'handler_reads_min' => min($handlers), 'handler_reads_max' => max($handlers),
            'php_peak_bytes' => $peak, 'process_peak_rss_kib' => max($rss), 'payload_bytes' => max($payload),
        ];
    }

    private function readInventory(): array
    {
        $counts = [];
        foreach (['activities', 'activity_groups', 'activity_group_schedules', 'activity_group_trainers', 'activity_classes', 'activity_class_trainers', 'employees', 'employment_contracts'] as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    private function elapsed(int $start): float
    {
        return round((hrtime(true) - $start) / 1000000, 3);
    }

    private function emit(string $marker, array $data): void
    {
        fwrite(STDOUT, "\n".$marker.' '.json_encode($data, JSON_THROW_ON_ERROR).PHP_EOL);
    }
}

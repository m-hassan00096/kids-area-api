<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Activities\Queries\ActivityClassesQuery;
use Modules\Activities\Services\ClassMutationContext;
use Modules\Activities\Services\ScheduleConflictService;
use Modules\Activities\Support\ActivityClassInput;
use Modules\Activities\Support\GroupCalendar;
use Modules\Identity\Services\IdentityMutex;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;

final class ClassesPerformanceTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness;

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

    #[DataProvider('scales')]
    public function test_measure_registered_class_writes_at_approved_scales(int $activities, int $groups, int $classes): void
    {
        $actor = $this->user('Classes.Write.Performance');
        $admin = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($admin->timeMs, 1000)), config('app.business_timezone'));
        $anchor = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $this->seedScale($activities, $groups, $classes, $clock, $anchor);
        $scale = compact('activities', 'groups', 'classes');
        $this->assertSame($activities, DB::table('activities')->count());
        $this->assertSame($groups, DB::table('activity_groups')->count());
        $this->assertSame($classes, DB::table('activity_classes')->count());
        $baseline = $this->writeBaseline();
        $this->emit('CLASSES_WRITE_PERF_ENV', $scale + [
            'php' => PHP_VERSION, 'mysql' => DB::selectOne('SELECT VERSION() AS version')->version,
            'scope' => 'exact background before additional isolated write owners; not production SLA',
        ]);
        DB::connection()->beforeExecuting(function (string $sql, array $bindings): void {
            if ($this->capture && str_starts_with(strtolower($sql), 'select ')) {
                $this->statements[] = ['sql' => $sql, 'bindings' => $bindings];
            }
        });

        $fixed = $this->writeOwner((int) $actor->id, $clock, $anchor, 'partial', 50, 10, false, 1);
        $this->assertCount(450, $fixed['expected']);
        $this->writePlans($fixed, $clock, $scale, 'fixed');
        $key = array_key_first($fixed['expected']);
        $fields = $this->writeFields($fixed, $key);
        $start = hrtime(true);
        $response = $admin->request('POST', self::URL, $fields, $this->writeOptions());
        $metrics = $this->writeMetrics($response, 201, 1, 1, 1, $this->elapsed($start));
        $single = $this->assertWriteFacts($fixed, [$key]);
        $id = (int) array_key_first($single['classes']);
        $this->assertSame(['id' => $id, 'created' => true], $response->json()['data']);
        $this->emit('CLASSES_WRITE_PERF', $scale + ['case' => 'single-new', 'created' => 1, 'links' => 10] + $metrics);

        $start = hrtime(true);
        $response = $admin->request('POST', self::URL, $fields, $this->writeOptions());
        $metrics = $this->writeMetrics($response, 200, 0, 0, 0, $this->elapsed($start));
        $this->assertSame(['id' => $id, 'created' => false], $response->json()['data']);
        $this->assertSame($single, $this->writeState($fixed['group']));
        $this->assertSame(0, $metrics['contract_selects'], 'Single replay must not repeat contract eligibility.');
        $this->emit('CLASSES_WRITE_PERF', $scale + ['case' => 'single-replay', 'created' => 0, 'links' => 0] + $metrics);

        $this->writeSync($admin, $fixed, $scale, 'partial', 1, 449);
        $complete = $this->assertWriteFacts($fixed);
        $this->assertSame($single['classes'], array_intersect_key($complete['classes'], $single['classes']));
        $this->assertSame($single['links'], array_intersect_key($complete['links'], $single['links']));
        $metrics = $this->writeSync($admin, $fixed, $scale, 'no-op', 450, 0);
        $this->assertSame(0, $metrics['contract_selects'], 'No-op sync must not repeat contract eligibility.');
        $this->assertSame($complete, $this->writeState($fixed['group']));

        $full = $this->writeOwner((int) $actor->id, $clock, $anchor, 'full', 50, 10, false);
        $this->assertCount(450, $full['expected']);
        $before = $this->writeState($full['group']);
        $start = hrtime(true);
        $response = $admin->request('POST', $this->writePath($full), null, $this->writeOptions('classes-fault-late-link'));
        $metrics = $this->writeMetrics($response, 500, 0, 1, 2, $this->elapsed($start), false);
        $this->assertFalse($response->json()['success']);
        $this->assertSame('classes-fault-late-link', $response->header('X-Test-Classes-Fault-Site'));
        $this->assertSame('450', $response->header('X-Test-Classes-Fault-Rows'));
        $this->assertSame('500', $response->header('X-Test-Classes-Fault-Links'));
        $this->assertSame($before, $this->writeState($full['group']));
        $this->emit('CLASSES_WRITE_PERF', $scale + ['case' => 'late-rollback', 'created' => 0, 'links' => 0, 'uncommitted_classes' => 450, 'uncommitted_links' => 500] + $metrics);
        $this->writeSync($admin, $full, $scale, 'full', 0, 450);
        $this->assertWriteFacts($full);

        $versioned = $this->writeOwner((int) $actor->id, $clock, $anchor, 'versioned', 50, 10, true, 2);
        $this->assertSame(12, DB::table('activity_group_schedules')->where('group_id', $versioned['group'])
            ->where('slot_key', $versioned['firstSlot'])->where('effective_from', '>', $anchor)->count());
        $this->assertGreaterThanOrEqual(400, count($versioned['expected']));
        $this->assertLessThanOrEqual(450, count($versioned['expected']));
        $this->writePlans($versioned, $clock, $scale, 'versioned');
        $this->writeSync($admin, $versioned, $scale, 'mixed-versions', 0, count($versioned['expected']));
        $this->assertWriteFacts($versioned);

        if ($classes === 100000) {
            $other = $this->user('Classes.Write.Performance.Second');
            $second = $this->browser($this->server());
            $this->assertSame(200, $second->login($other->username)->status);
            $this->measureWriteContention($admin, $second, (int) $actor->id, $clock, $anchor, $scale);
            $this->measureWriteTimeouts($admin, (int) $actor->id, $clock, $anchor, $scale);
        }
        // Check every pre-existing synthetic row, not just table counts.
        $this->assertSame($baseline, $this->writeBaseline($baseline));
    }

    private function writeOwner(int $actor, GroupCalendar $clock, string $anchor, string $label, int $slots, int $trainerCount, bool $versioned, ?int $sharedTrainer = null): array
    {
        $start = $versioned ? GroupCalendar::addDays($anchor, -520 * 7) : $anchor;
        $end = $versioned ? null : GroupCalendar::addDays($anchor, 59);
        $group = (int) DB::table('activity_groups')->insertGetId([
            'activity_id' => 1, 'name' => 'Synthetic class write '.$label, 'start_date' => $start, 'end_date' => $end,
        ]);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic class write job '.$label]);
        $trainers = $sharedTrainer === null ? [] : [$sharedTrainer];
        for ($i = count($trainers); $i < $trainerCount; $i++) {
            $trainers[] = (int) DB::table('employees')->insertGetId([
                'job_id' => $job, 'name' => 'Synthetic class write trainer '.$label.' '.$i, 'attendance_type' => 2,
            ]);
        }
        sort($trainers, SORT_NUMERIC);
        $contractStart = GroupCalendar::addDays($anchor, -14);
        foreach ($trainers as $employee) {
            $terms = ['employee_id' => $employee, 'compensation_type' => 1, 'monthly_salary' => '100.00',
                'created_by_user_id' => $actor, 'created_at' => now(), 'updated_at' => now()];
            if ($versioned || $employee === $sharedTrainer) {
                for ($i = 41; $i > 0; $i--) {
                    DB::table('employment_contracts')->insert($terms + [
                        'start_date' => GroupCalendar::addDays($contractStart, -90 * $i),
                        'end_date' => GroupCalendar::addDays($contractStart, -90 * ($i - 1) - 1),
                    ]);
                }
            }
            DB::table('employment_contracts')->insert($terms + ['start_date' => $contractStart]);
        }
        $boundaries = [$start];
        if ($versioned) {
            $boundaries[] = GroupCalendar::addDays($anchor, -100 * 7);
            for ($i = 1; $i <= 12; $i++) {
                $boundaries[] = GroupCalendar::addDays($anchor, $i * 7);
            }
        }
        $keys = [];
        for ($i = 0; $i < $slots; $i++) {
            $keys[] = (string) Str::uuid();
        }
        $firstSlot = $keys[0];
        $versions = [];
        foreach ($boundaries as $version => $from) {
            $to = $boundaries[$version + 1] ?? null;
            foreach ($trainers as $employee) {
                DB::table('activity_group_trainers')->insert([
                    'group_id' => $group, 'employee_id' => $employee, 'effective_from' => $from, 'effective_to' => $to,
                ]);
            }
            foreach ($keys as $i => $key) {
                // Nonoverlapping five-minute slots, separated from baseline
                // trainer 1/2's morning recurring obligations.
                $minute = 12 * 60 + $i * 5 + $version % 2;
                $startTime = sprintf('%02d:%02d:00', intdiv($minute, 60), $minute % 60);
                $finish = $minute + 5;
                $endTime = sprintf('%02d:%02d:00', intdiv($finish, 60), $finish % 60);
                $row = ['group_id' => $group, 'slot_key' => $key, 'day_of_week' => 0,
                    'start_time' => $startTime, 'end_time' => $endTime, 'effective_from' => $from, 'effective_to' => $to];
                $row['id'] = (int) DB::table('activity_group_schedules')->insertGetId($row);
                $versions[$key][] = $row;
            }
        }
        $from = max($clock->today(), $start);
        $to = min($end ?? GroupCalendar::addDays($from, 59), GroupCalendar::addDays($from, 59));
        $expected = [];
        // Independent finite date enumeration, not the endpoint's output.
        for ($date = $from; $date <= $to; $date = GroupCalendar::addDays($date, 1)) {
            if (GroupCalendar::weekday($date) !== 0) {
                continue;
            }
            foreach ($keys as $key) {
                $slot = $this->versionAt($versions[$key], $date);
                $times = $clock->interval($date, substr($slot['start_time'], 0, 5), substr($slot['end_time'], 0, 5));
                if (! $clock->isFuture($times['startsAt'])) {
                    continue;
                }
                $expected[$key.'|'.$date] = [
                    'slot_key' => $key, 'occurrence_week' => $date, 'schedule_id' => $slot['id'],
                    'starts_at' => $times['startsAt']->format('Y-m-d H:i:s'), 'ends_at' => $times['endsAt']->format('Y-m-d H:i:s'),
                ];
            }
        }

        return compact('group', 'from', 'to', 'trainers', 'expected', 'firstSlot');
    }

    private function writeFields(array $owner, string $key): array
    {
        $row = $owner['expected'][$key];

        return ['groupId' => $owner['group'], 'slotKey' => $row['slot_key'], 'occurrenceWeek' => $row['occurrence_week']];
    }

    private function writePath(array $owner): string
    {
        return '/api/v1/activity-groups/'.$owner['group'].'/synchronize';
    }

    private function writeOptions(string $mode = 'observe', ?string $barrier = null): array
    {
        $headers = ['X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Inspect' => '1', 'X-Identity-Test-Classes-Write-Performance' => '1'];
        if ($barrier !== null) {
            $headers['X-Identity-Test-Barrier'] = $barrier;
        }

        return ['headers' => $headers];
    }

    private function writeSync(AuthenticationBrowser $admin, array $owner, array $scale, string $label, int $existing, int $created): array
    {
        $start = hrtime(true);
        $response = $admin->request('POST', $this->writePath($owner), null, $this->writeOptions());
        $links = $created * count($owner['trainers']);
        $metrics = $this->writeMetrics($response, 200, $created, (int) ceil($created / 500), (int) ceil($links / 500), $this->elapsed($start));
        $this->assertSyncData($response, $owner, $existing, $created);
        $this->emit('CLASSES_WRITE_PERF', $scale + ['case' => $label, 'existing' => $existing, 'created' => $created, 'links' => $links] + $metrics);

        return $metrics;
    }

    private function assertSyncData(AuthenticationHttpResponse $response, array $owner, int $existing, int $created): void
    {
        $this->assertTrue($response->json()['success']);
        $this->assertSame([
            'groupId' => $owner['group'], 'dateFrom' => $owner['from'], 'dateTo' => $owner['to'],
            'expectedCount' => count($owner['expected']), 'existingCount' => $existing, 'createdCount' => $created,
        ], $response->json()['data']);
    }

    private function writeMetrics(AuthenticationHttpResponse $response, int $status, int $created, int $classWrites, int $linkWrites, ?float $wallMs, bool $committed = true): array
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame($committed ? 'committed' : 'rolled_back', $response->header('X-Test-Activity-Outcome'));
        $this->assertSame((string) $classWrites, $response->header('X-Test-Class-Writes'));
        $this->assertSame((string) $linkWrites, $response->header('X-Test-Class-Trainer-Writes'));
        $this->assertSame((string) ($classWrites + $linkWrites), $response->header('X-Test-Group-Writes'));
        $this->assertSame('0', $response->header('X-Test-Classes-Noninsert-Writes'));
        $this->assertSame('0', $response->header('X-Test-Activity-Writes'));
        $this->assertSame('0', $response->header('X-Test-Employees-Writes'));
        $this->assertSame('0', $response->header('X-Test-Contracts-Writes'));
        $this->assertSame('2', $response->header('X-Test-Activity-Timeout-Statements'));
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        $this->assertSame('128M', $response->header('X-Test-Classes-Memory-Limit'));
        $metrics = ['wall_ms' => $wallMs, 'committed_classes' => $created, 'class_insert_attempts' => $classWrites, 'link_insert_attempts' => $linkWrites];
        foreach (['http_queries' => 'Query-Count', 'class_domain_selects' => 'Class-Domain-Reads', 'activity_selects' => 'Activity-Reads',
            'employee_selects' => 'Employees-Reads', 'contract_selects' => 'Contracts-Reads', 'readiness_selects' => 'Readiness-Shape-Reads',
            'authority_selects' => 'Authority-Shape-Reads', 'php_peak_bytes' => 'Php-Peak-Bytes', 'rss_kib' => 'Process-Peak-Rss',
            'handler_reads' => 'Classes-Handler-Reads'] as $key => $header) {
            $value = $response->header('X-Test-'.$header);
            $this->assertNotNull($value, $header);
            $metrics[$key] = (int) $value;
        }
        foreach (['manager_wait_ms' => 'Activity-Lock-Wait-Ms', 'manager_hold_ms' => 'Activity-Lock-Span-Ms',
            'transaction_ms' => 'Classes-Transaction-Ms', ($committed ? 'commit_ms' : 'rollback_ms') => ($committed ? 'Activity-Commit-Ms' : 'Classes-Rollback-Ms')] as $key => $header) {
            $value = $response->header('X-Test-'.$header);
            $this->assertNotNull($value, $header);
            $this->assertGreaterThanOrEqual(0, (float) $value);
            $metrics[$key] = (float) $value;
        }
        if (! $committed) {
            $this->assertNull($response->header('X-Test-Activity-Commit-Ms'));
        }
        $this->assertGreaterThan(0, $metrics['php_peak_bytes']);
        $this->assertGreaterThan(0, $metrics['rss_kib']);
        $this->assertGreaterThan(0, $metrics['handler_reads']);
        $this->emit('CLASSES_WRITE_MEMORY', ['status' => $status, 'peak_bytes' => $metrics['php_peak_bytes'], 'target_bytes' => 96 * 1024 * 1024, 'limit_bytes' => 128 * 1024 * 1024]);
        $this->assertLessThanOrEqual(96 * 1024 * 1024, $metrics['php_peak_bytes'], 'Review measured write memory rather than raise limits.');
        $metrics['payload_bytes'] = strlen($response->body);

        return $metrics;
    }

    private function writeState(int $group): array
    {
        $classes = DB::table('activity_classes')->where('group_id', $group)->orderBy('id')->get()->keyBy('id')->map(static fn ($row) => (array) $row)->all();
        $links = DB::table('activity_class_trainers')->whereIn('class_id', array_keys($classes))->orderBy('id')->get()->keyBy('id')->map(static fn ($row) => (array) $row)->all();

        return compact('classes', 'links');
    }

    private function assertWriteFacts(array $owner, ?array $keys = null): array
    {
        $state = $this->writeState($owner['group']);
        $expected = $keys === null ? $owner['expected'] : array_intersect_key($owner['expected'], array_flip($keys));
        $this->assertCount(count($expected), $state['classes']);
        $this->assertCount(count($expected) * count($owner['trainers']), $state['links']);
        $trainersByClass = [];
        foreach ($state['links'] as $link) {
            $trainersByClass[$link['class_id']][] = (int) $link['employee_id'];
        }
        foreach ($state['classes'] as $id => $row) {
            $key = $row['slot_key'].'|'.$row['occurrence_week'];
            $this->assertArrayHasKey($key, $expected);
            $this->assertSame($expected[$key]['schedule_id'], (int) $row['schedule_id']);
            $this->assertSame($expected[$key]['starts_at'], $row['starts_at']);
            $this->assertSame($expected[$key]['ends_at'], $row['ends_at']);
            $this->assertSame(0, (int) $row['status']);
            $this->assertSame(0, (int) $row['is_exceptional']);
            $this->assertNotNull($row['created_at']);
            $this->assertSame($row['created_at'], $row['updated_at']);
            $ids = $trainersByClass[$id] ?? [];
            sort($ids, SORT_NUMERIC);
            $this->assertSame($owner['trainers'], $ids);
            unset($expected[$key]);
        }
        $this->assertSame([], $expected);

        return $state;
    }

    private function writeBaseline(?array $previous = null): array
    {
        $result = [];
        foreach (['activities', 'activity_groups', 'activity_group_schedules', 'activity_group_trainers', 'activity_classes', 'activity_class_trainers', 'jobs', 'employees', 'employment_contracts'] as $table) {
            $maxId = $previous[$table]['max_id'] ?? (int) DB::table($table)->max('id');
            $digest = hash_init('sha256');
            $count = 0;
            DB::table($table)->where('id', '<=', $maxId)->chunkById(1000, static function ($rows) use ($digest, &$count): void {
                foreach ($rows as $row) {
                    hash_update($digest, json_encode((array) $row, JSON_THROW_ON_ERROR)."\n");
                    $count++;
                }
            });
            $result[$table] = ['max_id' => $maxId, 'count' => $count, 'sha256' => hash_final($digest)];
        }

        return $result;
    }

    private function writePlans(array $owner, GroupCalendar $clock, array $scale, string $label): void
    {
        $previousClock = CarbonImmutable::getTestNow();
        CarbonImmutable::setTestNow($clock->nowUtc());
        $this->statements = [];
        $this->capture = true;
        try {
            DB::transaction(function () use ($owner): void {
                app(IdentityMutex::class)->lock();
                $context = app(ClassMutationContext::class);
                $group = $context->lockOwner($owner['group']);
                $prepared = $context->prepareLocked($group);
                $this->assertSame(0, $prepared['existingCount']);
                $this->assertCount(count($owner['expected']), $prepared['candidates']);
                app(ScheduleConflictService::class)->assertMissingLocked($group, $prepared['candidates'], $prepared['clock']);
            }, 1);
        } finally {
            $this->capture = false;
            CarbonImmutable::setTestNow($previousClock);
        }
        $plans = [];
        foreach ($this->statements as $entry) {
            $sql = strtolower(str_replace(chr(96), '', $entry['sql']));
            $kind = match (true) {
                str_contains($sql, 'from employment_contracts') => 'contract',
                str_contains($sql, 'from activity_group_schedules as s') => 'local-recurring',
                str_contains($sql, 'from activity_group_trainers as t') => 'trainer-recurring',
                str_contains($sql, 'from activity_classes as c') => 'group-overlap',
                str_contains($sql, 'from activity_class_trainers as t') => 'trainer-overlap',
                default => null,
            };
            if ($kind === null) {
                continue;
            }
            $explain = DB::select('EXPLAIN '.$entry['sql'], $entry['bindings']);
            $lockedAnalyze = $this->measureLockedAnalyze($entry);
            // Same bound SELECT without its final lock clause; iterator
            // timings are not locked execution timings or native HTTP wall.
            $unlocked = preg_replace('/\s+(?:for update|for share|lock in share mode)\s*$/i', '', $entry['sql']);
            $this->assertNotSame($entry['sql'], $unlocked);
            $before = $this->handlerReads();
            $analyze = DB::select('EXPLAIN ANALYZE '.$unlocked, $entry['bindings']);
            $handlers = $this->handlerReads() - $before;
            $this->assertGreaterThanOrEqual(0, $handlers);
            $this->assertNotEmpty($explain);
            $this->assertNotEmpty($analyze);
            $nodes = [];
            foreach ($analyze as $row) {
                preg_match_all('/actual time=([0-9.eE+-]+)\.\.([0-9.eE+-]+) rows=([0-9.eE+-]+) loops=([0-9.eE+-]+)/', (string) array_values((array) $row)[0], $matches, PREG_SET_ORDER);
                foreach ($matches as $node) {
                    $nodes[] = ['last_ms' => (float) $node[2], 'rows_per_loop' => (float) $node[3], 'loops' => (float) $node[4]];
                }
            }
            $this->assertNotEmpty($nodes);
            $plans[$kind][] = [
                'binding_count' => count($entry['bindings']),
                'locked_explain' => array_map(static fn ($row): array => array_intersect_key((array) $row, array_flip(['table', 'type', 'key', 'rows', 'filtered'])), $explain),
                'locked_analyze' => $lockedAnalyze,
                'nonlocking_analyze_nodes' => count($nodes), 'nonlocking_root' => $nodes[0],
                'nonlocking_iterator_rows_times_loops' => array_sum(array_map(static fn (array $node): float => $node['rows_per_loop'] * $node['loops'], $nodes)),
                'nonlocking_handler_reads' => $handlers,
            ];
        }
        $this->statements = [];
        ksort($plans);
        $this->assertSame(['contract', 'group-overlap', 'local-recurring', 'trainer-overlap', 'trainer-recurring'], array_keys($plans));
        $this->emit('CLASSES_WRITE_PLANS', $scale + ['case' => $label, 'scope' => 'exact bound locked EXPLAIN and attempted locked ANALYZE; separate nonlocking comparison', 'plans' => $plans]);
    }

    private function measureLockedAnalyze(array $entry): array
    {
        // This is a separate guarded transaction on the parent connection,
        // with no concurrent benchmark request, never a production lock probe.
        // Preserve exact binding and locking SQL. Release all locks on exit.
        DB::beginTransaction();
        try {
            app(IdentityMutex::class)->lock();
            $before = $this->handlerReads();
            try {
                $result = DB::select('EXPLAIN ANALYZE '.$entry['sql'], $entry['bindings']);
            } catch (QueryException $exception) {
                $code = (int) ($exception->errorInfo[1] ?? 0);
                // Only native syntax/unsupported-feature refusals qualify.
                // A lock timeout, deadlock or other failure is not a waiver.
                $this->assertContains($code, [1064, 1235], 'Unexpected native error during locked ANALYZE.');

                return ['status' => 'unsupported', 'mysql_code' => $code];
            }
            $handlers = $this->handlerReads() - $before;
            $nodes = [];
            foreach ($result as $row) {
                preg_match_all('/actual time=([0-9.eE+-]+)\.\.([0-9.eE+-]+) rows=([0-9.eE+-]+) loops=([0-9.eE+-]+)/', (string) array_values((array) $row)[0], $matches, PREG_SET_ORDER);
                foreach ($matches as $node) {
                    $nodes[] = ['last_ms' => (float) $node[2], 'rows_per_loop' => (float) $node[3], 'loops' => (float) $node[4]];
                }
            }
            $this->assertNotEmpty($nodes);
            $this->assertGreaterThanOrEqual(0, $handlers);

            return ['status' => 'executed', 'nodes' => count($nodes), 'root' => $nodes[0],
                'iterator_rows_times_loops' => array_sum(array_map(static fn (array $node): float => $node['rows_per_loop'] * $node['loops'], $nodes)),
                'handler_reads' => $handlers];
        } finally {
            DB::rollBack();
        }
    }

    private function measureWriteContention(AuthenticationBrowser $admin, AuthenticationBrowser $second, int $actor, GroupCalendar $clock, string $anchor, array $scale): void
    {
        foreach (['same-group', 'separate-groups', 'employee-stop', 'contract-terminate'] as $label) {
            $first = $this->writeOwner($actor, $clock, $anchor, $label.'-first', 10, 10, false);
            $before = $this->writeState($first['group']);
            $other = $label === 'separate-groups' ? $this->writeOwner($actor, $clock, $anchor, $label.'-second', 10, 10, false) : $first;
            $beforeOther = $this->writeState($other['group']);
            $employee = null;
            $contract = null;
            $options = $this->writeOptions('observe', 'second');
            if (in_array($label, ['employee-stop', 'contract-terminate'], true)) {
                $employee = DB::table('employees')->where('id', $first['trainers'][0])->sole();
                $contract = DB::table('employment_contracts')->where('employee_id', $employee->id)->whereNull('end_date')->sole();
                $pending = $label === 'employee-stop'
                    ? $second->prepare('PUT', '/api/v1/employees/'.$employee->id, [
                        'name' => $employee->name, 'jobId' => (int) $employee->job_id, 'attendanceType' => 2, 'isActive' => 0,
                    ], $options)
                    : $second->prepare('POST', '/api/v1/employees/'.$employee->id.'/contracts/'.$contract->id.'/terminate', [
                        'endDate' => GroupCalendar::addDays($anchor, -1), 'reason' => 'Synthetic benchmark owner conflict', 'version' => 1,
                    ], $options);
            } else {
                $pending = $second->prepare('POST', $this->writePath($other), null, $this->writeOptions('observe', 'second'));
            }
            $start = hrtime(true);
            [$one, $two] = $this->race(
                $admin->prepare('POST', $this->writePath($first), null, $this->writeOptions('classes-hold-link-insert', 'first')),
                $pending,
                'manager',
                'Class performance '.$label,
                function () use ($first, $other, $before, $beforeOther): void {
                    $this->assertSame($before, $this->writeState($first['group']));
                    $this->assertSame($beforeOther, $this->writeState($other['group']));
                },
            );
            $wall = $this->elapsed($start);
            $count = count($first['expected']);
            $this->assertSame(90, $count);
            $metrics = $this->writeMetrics($one, 200, $count, 1, 2, null);
            $this->assertSyncData($one, $first, 0, $count);
            $this->assertWriteFacts($first);
            $secondMetrics = null;
            $ownerMetrics = null;
            if ($employee !== null) {
                $this->assertSame(409, $two->status, $two->body);
                $this->assertSame('TRAINER_HAS_FUTURE_ASSIGNMENTS', $two->json()['errors']['code']);
                $ownerMetrics = $this->writeRefusalMetrics($two, 409, 'Employees', true);
                $this->emit('CLASSES_WRITE_OWNER_WAIT', $scale + ['case' => $label] + $ownerMetrics);
                $this->assertSame((array) $employee, (array) DB::table('employees')->where('id', $employee->id)->sole());
                $this->assertSame((array) $contract, (array) DB::table('employment_contracts')->where('id', $contract->id)->sole());
            } else {
                $created = $label === 'same-group' ? 0 : count($other['expected']);
                $existing = $label === 'same-group' ? $count : 0;
                $secondMetrics = $this->writeMetrics($two, 200, $created, (int) ceil($created / 500), (int) ceil($created * count($other['trainers']) / 500), null);
                $this->assertSyncData($two, $other, $existing, $created);
                $this->assertWriteFacts($other);
            }
            $this->emit('CLASSES_WRITE_CONTENTION', $scale + [
                'case' => $label, 'pair_wall_ms' => $wall, 'observed_wait' => 'manager', 'first' => $metrics,
                'second_status' => $two->status, 'second_class_metrics' => $secondMetrics, 'second_owner_metrics' => $ownerMetrics,
                'scope' => 'deliberate barrier; pair wall is not individual latency',
            ]);
        }
    }

    private function measureWriteTimeouts(AuthenticationBrowser $admin, int $actor, GroupCalendar $clock, string $anchor, array $scale): void
    {
        $owner = $this->writeOwner($actor, $clock, $anchor, 'measured-timeout', 2, 2, false);
        $before = $this->writeState($owner['group']);
        $count = count($owner['expected']);
        $this->assertSame(18, $count);
        foreach (['single', 'sync'] as $label) {
            $path = $label === 'single' ? self::URL : $this->writePath($owner);
            $body = $label === 'single' ? $this->writeFields($owner, array_key_first($owner['expected'])) : null;
            DB::beginTransaction();
            try {
                app(IdentityMutex::class)->lock();
                $start = hrtime(true);
                $response = $admin->request('POST', $path, $body, $this->writeOptions('activity-observe-mysql'));
                $wall = $this->elapsed($start);
                $this->assertGreaterThanOrEqual(4500, $wall);
                $this->assertLessThan(20000, $wall);
                $this->assertSame(503, $response->status, $response->body);
                $this->assertSame('1205', $response->header('X-Test-Activity-MySQL-Code'));
                $this->assertSame('1', $response->header('X-Test-Activity-MySQL-Count'));
                $this->assertSame('1', $response->header('X-Test-Classes-Failed-Manager-Attempts'));
                $this->assertSame('0', $response->header('X-Test-Activity-Restore-Warning'));
                $metrics = $this->writeRefusalMetrics($response, 503, 'Activity', false);
                $this->assertSame(0, $metrics['employee_write_attempts']);
                $this->assertSame(0, $metrics['contract_write_attempts']);
                $this->assertGreaterThanOrEqual(4500, $metrics['manager_failed_wait_ms']);
                $this->assertLessThan(20000, $metrics['manager_failed_wait_ms']);
                $this->assertGreaterThanOrEqual($metrics['manager_failed_wait_ms'], $metrics['transaction_ms']);
                $this->emit('CLASSES_WRITE_TIMEOUT', $scale + ['case' => $label, 'mysql_code' => 1205, 'failed_attempts' => 1, 'wall_ms' => $wall] + $metrics);
            } finally {
                DB::rollBack();
            }
            $this->assertSame($before, $this->writeState($owner['group']));
        }
        // Explicit client retry, never an implicit repeat of a failed POST.
        $start = hrtime(true);
        $response = $admin->request('POST', $this->writePath($owner), null, $this->writeOptions());
        $metrics = $this->writeMetrics($response, 200, $count, 1, 1, $this->elapsed($start));
        $this->assertSyncData($response, $owner, 0, $count);
        $this->assertWriteFacts($owner);
        $this->emit('CLASSES_WRITE_TIMEOUT_RETRY', $scale + ['case' => 'explicit-sync', 'created' => $count, 'links' => 2 * $count] + $metrics);
    }

    private function writeRefusalMetrics(AuthenticationHttpResponse $response, int $status, string $owner, bool $acquired): array
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertFalse($response->json()['success']);
        $this->assertSame('rolled_back', $response->header('X-Test-'.$owner.'-Outcome'));
        $this->assertSame('2', $response->header('X-Test-'.$owner.'-Timeout-Statements'));
        foreach (['Group-Writes', 'Class-Writes', 'Class-Trainer-Writes', 'Activity-Writes', 'Classes-Noninsert-Writes', 'Classes-Sensitive-Query-Visible', 'Employees-Sensitive-Query-Visible'] as $header) {
            $this->assertSame('0', $response->header('X-Test-'.$header), $header);
        }
        $this->assertSame('128M', $response->header('X-Test-Classes-Memory-Limit'));
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        $this->assertNull($response->header('X-Test-Activity-Commit-Ms'));
        $metrics = ['status' => $status, 'manager_acquired' => $acquired, 'payload_bytes' => strlen($response->body)];
        foreach (['http_queries' => 'Query-Count', 'employee_write_attempts' => 'Employees-Writes',
            'contract_write_attempts' => 'Contracts-Writes', 'php_peak_bytes' => 'Php-Peak-Bytes',
            'rss_kib' => 'Process-Peak-Rss', 'handler_reads' => 'Classes-Handler-Reads'] as $key => $header) {
            $value = $response->header('X-Test-'.$header);
            $this->assertNotNull($value, $header);
            $metrics[$key] = (int) $value;
        }
        $timings = ['transaction_ms' => 'Classes-Transaction-Ms', 'rollback_ms' => 'Classes-Rollback-Ms'];
        if ($acquired) {
            $timings += ['manager_wait_ms' => 'Activity-Lock-Wait-Ms', 'manager_hold_ms' => 'Activity-Lock-Span-Ms'];
            $this->assertNull($response->header('X-Test-Classes-Failed-Manager-Wait-Ms'));
        } else {
            $timings['manager_failed_wait_ms'] = 'Classes-Failed-Manager-Wait-Ms';
            $this->assertNull($response->header('X-Test-Activity-Lock-Wait-Ms'));
            $this->assertNull($response->header('X-Test-Activity-Lock-Span-Ms'));
        }
        foreach ($timings as $key => $header) {
            $value = $response->header('X-Test-'.$header);
            $this->assertNotNull($value, $header);
            $this->assertGreaterThanOrEqual(0, (float) $value);
            $metrics[$key] = (float) $value;
        }
        if ($acquired) {
            $this->assertGreaterThan(0, $metrics['manager_wait_ms']);
        }
        $this->assertGreaterThan(0, $metrics['php_peak_bytes']);
        $this->assertGreaterThan(0, $metrics['rss_kib']);
        $this->assertGreaterThan(0, $metrics['handler_reads']);
        $this->emit('CLASSES_WRITE_MEMORY', ['status' => $status, 'peak_bytes' => $metrics['php_peak_bytes'], 'target_bytes' => 96 * 1024 * 1024, 'limit_bytes' => 128 * 1024 * 1024]);
        $this->assertLessThanOrEqual(96 * 1024 * 1024, $metrics['php_peak_bytes']);

        return $metrics;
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

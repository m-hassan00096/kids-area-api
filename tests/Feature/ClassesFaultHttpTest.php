<?php

namespace Tests\Feature;

use App\Support\ApiResponse;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Activities\Support\GroupCalendar;
use Tests\Support\ActivityHttpFixtures;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\UsersRaceFixtures;

final class ClassesFaultHttpTest extends AuthenticationHttpTestCase
{
    use ActivityHttpFixtures, AuthenticationRaceHarness, UsersRaceFixtures;

    private const URL = '/api/v1/activity-classes';

    public function test_actual_class_and_trainer_batch_failures_roll_back_without_partial_rows(): void
    {
        [$admin, $actor, $clock] = $this->client();
        foreach (['single', 'sync'] as $operation) {
            // Sync has 60 ordinary classes x 10 trainers: a real first
            // batch of 500 links must disappear if the second batch fails.
            $owner = $this->owner($actor, $clock, 'batch-'.$operation, $operation === 'sync' ? 30 : 1, $operation === 'sync' ? 10 : 2);
            $classes = $operation === 'sync' ? 60 : 1;
            $links = $classes * count($owner['trainers']);
            $before = $this->snapshot();
            $cases = [
                'classes-fault-class-insert' => [0, 0, 1, 0],
                'classes-fault-after-class' => [$classes, 0, 1, 0],
                'classes-fault-link-insert' => [$classes, 0, 1, 1],
            ];
            if ($operation === 'sync') {
                $cases['classes-fault-late-link'] = [$classes, 500, 1, 2];
            }
            foreach ($cases as $mode => [$priorClasses, $priorLinks, $classAttempts, $linkAttempts]) {
                $response = $this->sendClassFaultRequest($admin, $operation, $owner, $mode);
                $this->safeFailure($response, 500, 'rolled_back');
                $this->assertFaultSite($response, $mode, $priorClasses, $priorLinks);
                $this->assertSame((string) $classAttempts, $response->header('X-Test-Class-Writes'));
                $this->assertSame((string) $linkAttempts, $response->header('X-Test-Class-Trainer-Writes'));
                $this->assertSame($before, $this->snapshot(), $mode);
            }
            $this->retryAndReplay($admin, $operation, $owner, $clock, $before, $classes, $links);
        }
    }

    public function test_native_occurrence_and_trainer_unique_and_foreign_key_failures_are_not_success(): void
    {
        [$admin, $actor, $clock] = $this->client();
        foreach (['single', 'sync'] as $operation) {
            $owner = $this->owner($actor, $clock, 'constraint-'.$operation);
            $classes = $operation === 'single' ? 1 : 2;
            $before = $this->snapshot();
            foreach ([
                'classes-fault-occurrence-unique' => [1062, 'occurrence', 0],
                'classes-fault-link-unique' => [1062, 'trainer-link', $classes],
                'classes-fault-native-fk' => [1452, null, $classes],
            ] as $mode => [$code, $constraint, $priorRows]) {
                $response = $this->sendClassFaultRequest($admin, $operation, $owner, $mode);
                // The approved TP08 permits the established unexpected 500
                // for an integrity failure which cannot prove a semantic
                // conflict after rollback. Do not invent a new public alias
                // or turn a 1062 into an unproved successful replay.
                $this->safeFailure($response, 500, 'rolled_back');
                $this->assertFaultSite($response, $mode, $priorRows, 0);
                $this->assertSame((string) $code, $response->header('X-Test-Activity-MySQL-Code'));
                $this->assertSame('1', $response->header('X-Test-Activity-MySQL-Count'));
                $this->assertSame($constraint, $response->header('X-Test-Classes-Constraint'));
                $this->assertSame($before, $this->snapshot(), $mode);
            }
            $this->retryAndReplay($admin, $operation, $owner, $clock, $before, $classes, $classes * count($owner['trainers']));
        }
    }

    public function test_actual_class_lock_timeout_deadlock_and_restoration_failures_are_not_retried(): void
    {
        [$admin, $actor, $clock] = $this->client();
        $external = $this->browser($this->server());
        foreach (['single', 'sync'] as $operation) {
            $owner = $this->owner($actor, $clock, 'wait-'.$operation);
            $before = $this->snapshot();
            foreach (['activity-observe-mysql', 'activity-timeout-restore'] as $mode) {
                DB::beginTransaction();
                try {
                    DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
                    $started = microtime(true);
                    $response = $this->sendClassFaultRequest($admin, $operation, $owner, $mode);
                    $this->assertGreaterThanOrEqual(4.5, microtime(true) - $started);
                    $this->assertLessThan(20, microtime(true) - $started);
                    $this->safeFailure($response, 503, 'rolled_back');
                    $this->assertSame('1205', $response->header('X-Test-Activity-MySQL-Code'));
                    $this->assertSame('1', $response->header('X-Test-Activity-MySQL-Count'));
                    $this->assertSame($mode === 'activity-timeout-restore' ? '1' : '0', $response->header('X-Test-Activity-Restore-Warning'));
                    $this->assertSame('0', $response->header('X-Test-Group-Writes'));
                } finally {
                    DB::rollBack();
                }
                $this->assertSame($before, $this->snapshot());
            }

            [$first, $second] = $this->race(
                $external->prepare('POST', '/api/v1/__fixture-roles-deadlock/'.$actor, options: $this->raceOptions('hold-roles-deadlock', 'first')),
                $admin->prepare('POST', $this->path($operation, $owner), $this->body($operation, $owner), $this->inspect('activity-observe-mysql', 'second')),
                'users',
                'Classes real InnoDB deadlock '.$operation,
            );
            $this->assertSame(201, $first->status, $first->body);
            $this->safeFailure($second, 503, 'rolled_back');
            $this->assertSame('1213', $second->header('X-Test-Activity-MySQL-Code'));
            $this->assertSame('1', $second->header('X-Test-Activity-MySQL-Count'));
            $this->assertSame('0', $second->header('X-Test-Group-Writes'));
            $this->assertSame($before, $this->snapshot());
            // Remove only the exact 100 records produced by the existing
            // guarded synthetic deadlock fixture before its next case.
            $digests = array_map(static fn (int $i): string => hash('sha256', 'synthetic-role-deadlock-'.$i), range(0, 99));
            $this->assertSame(100, DB::table('identity_login_throttles')->where('scope', 250)->whereIn('key_digest', $digests)->delete());
            $classes = $operation === 'single' ? 1 : 2;
            $this->retryAndReplay($admin, $operation, $owner, $clock, $before, $classes, $classes * count($owner['trainers']));
        }
    }

    public function test_commit_acknowledgement_and_postcommit_session_failure_require_explicit_retry(): void
    {
        [$admin, $actor, $clock] = $this->client();
        foreach (['single', 'sync'] as $operation) {
            foreach (['activity-commit-ack', 'activity-native-save-fault'] as $mode) {
                $owner = $this->owner($actor, $clock, $mode.'-'.$operation);
                $before = $this->snapshot();
                $classes = $operation === 'single' ? 1 : 2;
                $response = $this->sendClassFaultRequest($admin, $operation, $owner, $mode);
                $unknown = $mode === 'activity-commit-ack';
                $this->safeFailure($response, $unknown ? 503 : 500, $unknown ? 'unknown' : 'committed');
                if ($unknown) {
                    // The existing guarded delegate commits real InnoDB
                    // writes then simulates loss of the acknowledgement.
                    $this->assertSame('1', $response->header('X-Test-Actual-Commit-Count'));
                    $this->assertSame('1', $response->header('X-Test-Activity-Timeout-Statements'));
                } else {
                    $this->assertSame('2', $response->header('X-Test-Activity-Timeout-Statements'));
                }
                $this->assertSame('1', $response->header('X-Test-Activity-Outcome-Reported'));
                $this->assertSame('1', $response->header('X-Test-Class-Writes'));
                $this->assertSame('1', $response->header('X-Test-Class-Trainer-Writes'));
                $id = $this->assertFacts($owner, $clock, $classes);
                $after = $this->snapshot();
                $this->assertPreserved($before, $after, $classes, $classes * count($owner['trainers']));

                // No implicit retry, even after a real commit with a failed
                // HTTP result. Only a later explicit request can resolve it.
                $retry = $this->sendClassFaultRequest($admin, $operation, $owner);
                $this->assertSuccess($retry, $operation, $owner, $id, $classes, 0);
                $this->assertSame($after, $this->snapshot());
                $this->assertSame(200, $admin->me()->status);
            }
        }
    }

    public function test_real_precommit_connection_loss_never_reports_success_or_leaves_partial_rows(): void
    {
        [$admin, $actor, $clock] = $this->client();
        $peer = $this->browser($this->server());
        $other = $this->user('Classes.Fault.Connection.Observer');
        $this->assertSame(200, $peer->login($other->username)->status);
        foreach (['single', 'sync'] as $operation) {
            $owner = $this->owner($actor, $clock, 'disconnect-'.$operation);
            $before = $this->snapshot();
            [$failure, $read] = $this->race(
                $admin->prepare('POST', $this->path($operation, $owner), $this->body($operation, $owner), $this->inspect('classes-hold-link-insert', 'first')),
                $peer->prepare('GET', '/api/v1/auth/me', options: $this->inspect('observe', 'second')),
                null,
                'Classes precommit native connection loss '.$operation,
                function () use ($before): void {
                    $this->assertSame($before, $this->snapshot());
                    // Only the just-created independent native CI request
                    // connection, never an arbitrary process or live DB.
                    // IdentityDatabaseTestCase has already proved the
                    // disposable local DB and CI principal.
                    $this->assertSame('kids_area_test', DB::connection()->getDatabaseName());
                    $this->assertSame('kids_area_ci', DB::connection()->getConfig('username'));
                    $this->assertSame('true', getenv('GITHUB_ACTIONS'));
                    $first = (int) json_decode(file_get_contents($this->barrierDir.DIRECTORY_SEPARATOR.'first.ready'), true, flags: JSON_THROW_ON_ERROR)['connection_id'];
                    $this->assertGreaterThan(0, $first);
                    $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, $first);
                    $process = collect(DB::select('SHOW FULL PROCESSLIST'))->first(fn ($row) => (int) $row->Id === $first);
                    $this->assertNotNull($process);
                    $this->assertSame('kids_area_ci', $process->User);
                    $this->assertSame('kids_area_test', $process->db);
                    $this->assertSame('Sleep', $process->Command);
                    DB::unprepared('KILL CONNECTION '.$first);
                    $this->assertSame($before, $this->snapshot());
                },
            );
            $this->assertSame(200, $read->status, $read->body);
            $this->safeFailure($failure, 503, 'unknown');
            $this->assertSame('1', $failure->header('X-Test-Activity-Timeout-Statements'));
            $this->assertSame('1', $failure->header('X-Test-Class-Writes'));
            $this->assertSame('1', $failure->header('X-Test-Class-Trainer-Writes'));
            $this->assertSame($before, $this->snapshot());
            $classes = $operation === 'single' ? 1 : 2;
            $this->retryAndReplay($admin, $operation, $owner, $clock, $before, $classes, $classes * count($owner['trainers']));
        }
    }

    private function client(): array
    {
        $actor = $this->user('Classes.Fault.Manager');
        $admin = $this->browser($this->server());
        $this->assertSame(200, $admin->login($actor->username)->status);
        $clock = GroupCalendar::at(new DateTimeImmutable('@'.intdiv($admin->timeMs, 1000)), config('app.business_timezone'));

        return [$admin, (int) $actor->id, $clock];
    }

    private function owner(int $actor, GroupCalendar $clock, string $label, int $slotCount = 1, int $trainerCount = 2): array
    {
        $start = GroupCalendar::firstWeekday(GroupCalendar::addDays($clock->today(), 2), null, 0);
        $end = GroupCalendar::addDays($start, 7);
        $parent = (int) $this->activityFixture('Synthetic fault parent '.$label, [
            'supports_subscription' => true, 'monthly_price' => '100.00',
        ])->id;
        $group = (int) DB::table('activity_groups')->insertGetId([
            'activity_id' => $parent, 'name' => 'Synthetic fault owner '.$label,
            'start_date' => $start, 'end_date' => $end, 'is_active' => false,
        ]);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Synthetic fault job '.$label]);
        $trainers = [];
        for ($i = 0; $i < $trainerCount; $i++) {
            $employee = (int) DB::table('employees')->insertGetId([
                'job_id' => $job, 'name' => 'Synthetic fault trainer '.$label.' '.$i,
                'attendance_type' => 2, 'is_active' => true,
            ]);
            DB::table('employment_contracts')->insert([
                'employee_id' => $employee, 'compensation_type' => 1,
                'monthly_salary' => '98765.43', 'notes' => 'Synthetic private terms redaction sentinel',
                'start_date' => $start, 'created_by_user_id' => $actor,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            DB::table('activity_group_trainers')->insert([
                'group_id' => $group, 'employee_id' => $employee, 'effective_from' => $start,
            ]);
            $trainers[] = $employee;
        }
        $slots = [];
        for ($i = 0; $i < $slotCount; $i++) {
            $from = 8 * 60 + $i * 10;
            $to = $from + 10;
            $startTime = sprintf('%02d:%02d', intdiv($from, 60), $from % 60);
            $endTime = sprintf('%02d:%02d', intdiv($to, 60), $to % 60);
            $key = (string) Str::uuid();
            $id = (int) DB::table('activity_group_schedules')->insertGetId([
                'group_id' => $group, 'slot_key' => $key, 'day_of_week' => 0,
                'start_time' => $startTime.':00', 'end_time' => $endTime.':00', 'effective_from' => $start,
            ]);
            $slots[$key] = ['id' => $id, 'startTime' => $startTime, 'endTime' => $endTime];
        }
        sort($trainers, SORT_NUMERIC);

        return compact('group', 'start', 'end', 'trainers', 'slots');
    }

    private function path(string $operation, array $owner): string
    {
        return $operation === 'single' ? self::URL : '/api/v1/activity-groups/'.$owner['group'].'/synchronize';
    }

    private function body(string $operation, array $owner): ?array
    {
        return $operation === 'single' ? [
            'groupId' => $owner['group'], 'slotKey' => array_key_first($owner['slots']), 'occurrenceWeek' => $owner['start'],
        ] : null;
    }

    private function sendClassFaultRequest(AuthenticationBrowser $admin, string $operation, array $owner, string $mode = 'observe'): AuthenticationHttpResponse
    {
        return $admin->request('POST', $this->path($operation, $owner), $this->body($operation, $owner), $this->inspect($mode));
    }

    private function inspect(string $mode, ?string $barrier = null): array
    {
        $headers = ['X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Inspect' => '1'];
        if ($barrier !== null) {
            $headers['X-Identity-Test-Barrier'] = $barrier;
        }

        return ['headers' => $headers];
    }

    private function safeFailure(AuthenticationHttpResponse $response, int $status, string $outcome): void
    {
        $this->assertSame($status, $response->status, $response->body);
        $this->assertSame($outcome, $response->header('X-Test-Activity-Outcome'));
        $this->assertSame([
            'success' => false,
            'message' => ApiResponse::text($status === 500 ? 'api.errors.internal' : 'api.errors.unavailable'),
            'errors' => [],
        ], $response->json());
        if ($outcome === 'rolled_back') {
            $this->assertSame('2', $response->header('X-Test-Activity-Timeout-Statements'));
        }
        if ($status === 500 || $outcome === 'unknown') {
            $this->assertSame('1', $response->header('X-Test-Activity-Outcome-Reported'));
        }
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        $this->assertSame('0', $response->header('X-Test-Classes-Sensitive-Query-Visible'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
        $this->assertNotNull($response->header('X-Request-ID'));
        foreach (['SQLSTATE', 'synthetic-redaction-sentinel', '98765.43', 'Synthetic private terms redaction sentinel'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->body);
        }
    }

    private function assertFaultSite(AuthenticationHttpResponse $response, string $mode, int $classes, int $links): void
    {
        $this->assertSame($mode, $response->header('X-Test-Classes-Fault-Site'));
        $this->assertSame((string) $classes, $response->header('X-Test-Classes-Fault-Rows'));
        $this->assertSame((string) $links, $response->header('X-Test-Classes-Fault-Links'));
    }

    private function retryAndReplay(AuthenticationBrowser $admin, string $operation, array $owner, GroupCalendar $clock, array $before, int $classes, int $links): void
    {
        $retry = $this->sendClassFaultRequest($admin, $operation, $owner);
        $id = $this->assertFacts($owner, $clock, $classes);
        $this->assertSuccess($retry, $operation, $owner, $id, 0, $classes);
        $after = $this->snapshot();
        $this->assertPreserved($before, $after, $classes, $links);
        $replay = $this->sendClassFaultRequest($admin, $operation, $owner);
        $this->assertSuccess($replay, $operation, $owner, $id, $classes, 0);
        $this->assertSame($after, $this->snapshot());
        $this->assertSame(200, $admin->me()->status);
    }

    private function assertSuccess(AuthenticationHttpResponse $response, string $operation, array $owner, int $id, int $existing, int $created): void
    {
        $this->assertSame($operation === 'single' && $created === 1 ? 201 : 200, $response->status, $response->body);
        $this->assertSame('committed', $response->header('X-Test-Activity-Outcome'));
        $this->assertSame('2', $response->header('X-Test-Activity-Timeout-Statements'));
        $this->assertSame(['success', 'message', 'data'], array_keys($response->json()));
        $this->assertTrue($response->json()['success']);
        if ($operation === 'single') {
            $this->assertSame(['id' => $id, 'created' => $created === 1], $response->json()['data']);
        } else {
            $this->assertSame([
                'groupId' => $owner['group'], 'dateFrom' => $owner['start'], 'dateTo' => $owner['end'],
                'expectedCount' => 2 * count($owner['slots']), 'existingCount' => $existing, 'createdCount' => $created,
            ], $response->json()['data']);
        }
        $this->assertSame((string) (int) ceil($created / 500), $response->header('X-Test-Class-Writes'));
        $this->assertSame((string) (int) ceil($created * count($owner['trainers']) / 500), $response->header('X-Test-Class-Trainer-Writes'));
    }

    private function assertFacts(array $owner, GroupCalendar $clock, int $count): int
    {
        $rows = DB::table('activity_classes')->where('group_id', $owner['group'])->orderBy('occurrence_week')->orderBy('id')->get();
        $this->assertCount($count, $rows);
        $links = DB::table('activity_class_trainers')->whereIn('class_id', $rows->pluck('id'))->orderBy('employee_id')->get()->groupBy('class_id');
        $identities = [];
        foreach ($rows as $row) {
            $this->assertArrayHasKey($row->slot_key, $owner['slots']);
            $slot = $owner['slots'][$row->slot_key];
            $this->assertSame($slot['id'], (int) $row->schedule_id);
            $this->assertContains($row->occurrence_week, [$owner['start'], $owner['end']]);
            $key = $row->slot_key.'|'.$row->occurrence_week;
            $this->assertArrayNotHasKey($key, $identities);
            $identities[$key] = true;
            $interval = $clock->interval($row->occurrence_week, $slot['startTime'], $slot['endTime']);
            $this->assertSame($interval['startsAt']->format('Y-m-d H:i:s'), $row->starts_at);
            $this->assertSame($interval['endsAt']->format('Y-m-d H:i:s'), $row->ends_at);
            $this->assertSame(0, (int) $row->status);
            $this->assertSame(0, (int) $row->is_exceptional);
            $this->assertSame($owner['trainers'], $links->get($row->id)->pluck('employee_id')->map(static fn ($id) => (int) $id)->all());
            $this->assertNotNull($row->created_at);
            $this->assertSame($row->created_at, $row->updated_at);
        }
        if ($count === 1) {
            $this->assertSame(array_key_first($owner['slots']), $rows->first()->slot_key);
            $this->assertSame($owner['start'], $rows->first()->occurrence_week);
        }

        return (int) $rows->first()->id;
    }

    private function snapshot(): array
    {
        $result = [];
        foreach (['activities', 'activity_groups', 'activity_group_schedules', 'activity_group_trainers', 'activity_classes', 'activity_class_trainers', 'employees', 'employment_contracts'] as $table) {
            $result[$table] = DB::table($table)->orderBy('id')->get()->keyBy('id')->map(static fn ($row) => (array) $row)->all();
        }

        return $result;
    }

    private function assertPreserved(array $before, array $after, int $classes, int $links): void
    {
        foreach ($before as $table => $rows) {
            if (in_array($table, ['activity_classes', 'activity_class_trainers'], true)) {
                $this->assertSame($rows, array_intersect_key($after[$table], $rows), $table);
                $this->assertCount($table === 'activity_classes' ? $classes : $links, array_diff_key($after[$table], $rows), $table);
            } else {
                $this->assertSame($rows, $after[$table], $table);
            }
        }
    }
}

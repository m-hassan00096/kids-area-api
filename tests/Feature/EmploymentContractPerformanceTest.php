<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\EmployeeHttpFixtures;
use Tests\Support\EmploymentContractHttpFixtures;

class EmploymentContractPerformanceTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, EmployeeHttpFixtures, EmploymentContractHttpFixtures;

    #[DataProvider('scales')]
    public function test_measure_contract_queries_writes_and_contention_at_four_scales(int $size): void
    {
        $founder = $this->user('Contract.Performance.Manager');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($founder->username)->status);
        $this->assertSame(200, $b->login($founder->username)->status);
        $today = $this->contractToday($a);
        $this->seedScale($size, $founder, $today);
        $this->assertSame($size, DB::table('employees')->count());
        $this->assertSame($size * 5, DB::table('employment_contracts')->count());
        $this->assertSame(intdiv($size, 10), DB::table('employees')->whereNotNull('user_id')->count());

        $employee = 1;
        $path = $this->contractPath($employee);
        $scope = DB::table('employment_contracts')->where('employee_id', $employee);
        $ids = (clone $scope)->orderBy('start_date')->pluck('id')->all();
        $this->assertCount(5, $ids);
        $day = $today->toDateString();
        $projection = ['id', 'compensation_type', 'monthly_salary', 'class_rate', 'start_date', 'end_date', 'version'];
        // These are equivalent SQL shapes on the populated native MySQL fixture.
        // HTTP observations separately measure the actual registered queries.
        $plans = [
            'count' => $this->explain((clone $scope)->selectRaw('count(*) as aggregate')),
            'page' => $this->explain((clone $scope)->select($projection)->orderByDesc('start_date')->orderByDesc('id')->limit(15)),
            'detail' => $this->explain((clone $scope)->where('id', $ids[2])->select([...$projection, 'notes', 'termination_reason'])->limit(1)),
            'active' => $this->explain((clone $scope)->where('start_date', '<=', $day)
                ->where(fn (Builder $query) => $query->whereNull('end_date')->orWhere('end_date', '>=', $day))
                ->select($projection)->orderByDesc('start_date')->orderByDesc('id')->limit(15)),
            'hire_date' => $this->explain((clone $scope)->selectRaw('min(start_date) as aggregate')),
            'overlap' => $this->explain((clone $scope)->where('start_date', '<=', $today->addDays(25)->toDateString())
                ->where(fn (Builder $query) => $query->whereNull('end_date')->orWhere('end_date', '>=', $today->addDays(20)->toDateString()))
                ->orderBy('id')->lockForUpdate()),
        ];
        $this->emit('CONTRACT_EXPLAIN', ['employees' => $size, 'contracts' => $size * 5, 'plans' => $plans]);

        $cases = [
            ['default', [], array_reverse($ids), 5, 2],
            ['page', ['perPage' => 2, 'page' => 2], [$ids[2], $ids[1]], 5, 2],
            ['active', ['filter' => ['status' => 2]], [$ids[2]], 1, 2],
            ['upcoming', ['filter' => ['status' => 1]], [$ids[4], $ids[3]], 2, 2],
            ['expired', ['filter' => ['status' => 3]], [$ids[1], $ids[0]], 2, 2],
            ['compensation', ['filter' => ['compensationType' => 3]], [$ids[2]], 1, 2],
            ['range_sort', ['filter' => ['startDateFrom' => $today->subDays(70)->toDateString(), 'startDateTo' => $day], 'sort' => 'startDate'], [$ids[1], $ids[2]], 2, 2],
            ['empty', ['filter' => ['startDateFrom' => $today->addDays(100)->toDateString()]], [], 0, 1],
            ['past_page', ['page' => PHP_INT_MAX], [], 5, 1],
        ];
        foreach ($cases as [$name, $params, $expected, $total, $reads]) {
            $samples = $this->read($a, $path.'?'.http_build_query($params), $reads, function (array $data) use ($expected, $total, $params): void {
                $this->assertSame($expected, array_column($data['items'], 'id'));
                $perPage = $params['perPage'] ?? 15;
                $this->assertSame([
                    'total' => $total, 'currentPage' => $params['page'] ?? 1,
                    'perPage' => $perPage, 'lastPage' => max(1, (int) ceil($total / $perPage)),
                ], $data['pagination']);
                foreach ($data['items'] as $item) {
                    $this->assertSame(['id', 'compensationType', 'monthlySalary', 'classRate', 'startDate', 'endDate', 'status', 'version'], array_keys($item));
                }
            });
            $this->emit('CONTRACT_READ_PERF', ['employees' => $size, 'case' => $name, 'returned' => count($expected)] + $samples);
        }
        $detail = $this->read($a, $path.'/'.$ids[2], 1, function (array $data) use ($ids): void {
            $this->assertSame($ids[2], $data['id']);
            $this->assertSame(2, $data['status']);
            $this->assertSame('4000.00', $data['monthlySalary']);
            $this->assertSame('150.00', $data['classRate']);
        });
        $this->emit('CONTRACT_READ_PERF', ['employees' => $size, 'case' => 'detail'] + $detail);
        $employeeList = $this->read($a, '/api/v1/employees?perPage=100', 0, function (array $data): void {
            $this->assertCount(100, $data['items']);
            foreach ($data['items'] as $item) {
                $this->assertArrayNotHasKey('hireDate', $item);
                $this->assertArrayNotHasKey('monthlySalary', $item);
                $this->assertArrayNotHasKey('account', $item);
            }
        }, employeeReads: 3);
        $this->emit('CONTRACT_READ_PERF', ['employees' => $size, 'case' => 'employee_list_unchanged'] + $employeeList);
        $employeeDetail = $this->read($a, '/api/v1/employees/'.$employee, 1, function (array $data) use ($today): void {
            $this->assertSame($today->subDays(100)->toDateString(), $data['hireDate']);
            $this->assertArrayNotHasKey('monthlySalary', $data);
            $this->assertArrayNotHasKey('classRate', $data);
        }, employeeReads: 2);
        $this->emit('CONTRACT_READ_PERF', ['employees' => $size, 'case' => 'employee_detail_hire_date'] + $employeeDetail);
        $selects = $this->read($a, '/api/v1/selects?selects=compensationTypes,contractStatuses', 0, function (array $data): void {
            $this->assertSame(['compensationTypes', 'contractStatuses'], array_column($data, 'label'));
            $this->assertCount(3, $data[0]['options']);
            $this->assertCount(3, $data[1]['options']);
        });
        $this->emit('CONTRACT_READ_PERF', ['employees' => $size, 'case' => 'static_selects'] + $selects);

        $writes = [];
        for ($i = 1; $i <= 3; $i++) {
            $target = $size - 3 - $i;
            $targetPath = $this->contractPath($target);
            $new = $this->contractTerms(3, $today->addDays(60), $today->addDays(70));
            $writes['create'][] = $this->write($a, 'POST', $targetPath, $new, 201);
            $id = (int) DB::table('employment_contracts')->where('employee_id', $target)->where('start_date', $new['startDate'])->sole()->id;
            $edit = array_replace($new, ['monthlySalary' => '4500.00', 'startDate' => $today->addDays(65)->toDateString(), 'version' => 1]);
            $writes['edit'][] = $this->write($a, 'PUT', $targetPath.'/'.$id, $edit);
            $this->assertSame(2, (int) DB::table('employment_contracts')->where('id', $id)->value('version'));
            $writes['delete'][] = $this->write($a, 'DELETE', $targetPath.'/'.$id.'?version=2', null);
            $this->assertFalse(DB::table('employment_contracts')->where('id', $id)->exists());
            $current = (int) DB::table('employment_contracts')->where('employee_id', $target)->where('start_date', $today->subDays(10)->toDateString())->sole()->id;
            $writes['terminate'][] = $this->write($a, 'POST', $targetPath.'/'.$current.'/terminate', ['endDate' => $day, 'reason' => 'Synthetic benchmark termination', 'version' => 1]);
            $this->assertSame($day, DB::table('employment_contracts')->where('id', $current)->value('end_date'));

            $renewalTarget = $size - $i + 1;
            $previous = DB::table('employment_contracts')->where('employee_id', $renewalTarget)->whereNull('end_date')->sole();
            $renewal = $this->contractTerms(3, $today->addDays(5)) + ['closePreviousContract' => [
                'id' => (int) $previous->id, 'version' => 1, 'reason' => 'Synthetic benchmark renewal',
            ]];
            $writes['replacement'][] = $this->write($a, 'POST', $this->contractPath($renewalTarget), $renewal, 201);
            $this->assertSame($today->addDays(4)->toDateString(), DB::table('employment_contracts')->where('id', $previous->id)->value('end_date'));
            $this->assertSame(6, DB::table('employment_contracts')->where('employee_id', $renewalTarget)->count());
        }
        foreach ($writes as $name => $samples) {
            $this->emit('CONTRACT_WRITE_PERF', ['employees' => $size, 'case' => $name, 'samples' => $samples, 'summary' => $this->summary($samples)]);
        }
        $contended = [];
        $targetPath = $this->contractPath($employee, $ids[3]);
        for ($i = 1; $i <= 3; $i++) {
            $version = $i * 2 - 1;
            $start = hrtime(true);
            [$first, $second] = $this->race(
                $a->prepare('PUT', $targetPath, ['notes' => 'Synthetic first '.$i, 'version' => $version], $this->employeeMode('employees-real-performance-hold-update', 'first')),
                $b->prepare('PUT', $targetPath, ['notes' => 'Synthetic second '.$i, 'version' => $version + 1], $this->employeeMode('employees-real-performance', 'second')),
                'manager',
            );
            $this->employeeCommitted($first);
            $this->employeeCommitted($second);
            $this->assertSame($version + 2, (int) DB::table('employment_contracts')->where('id', $ids[3])->value('version'));
            $this->assertSame('Synthetic second '.$i, DB::table('employment_contracts')->where('id', $ids[3])->value('notes'));
            $contended[] = ['pair_wall_ms' => round((hrtime(true) - $start) / 1000000, 3), 'first' => $this->metrics($first, true), 'second' => $this->metrics($second, true)];
        }
        $this->emit('CONTRACT_CONTENTION_PERF', ['employees' => $size, 'samples' => $contended, 'scope' => 'deliberate two-client SQL barrier, not a production load test']);
        $this->assertSame($size * 5 + 3, DB::table('employment_contracts')->count());
        $this->emit('CONTRACT_PERF_SCALE', [
            'employees' => $size, 'initial_contracts' => $size * 5, 'linked_accounts' => intdiv($size, 10),
            'read_cases' => count($cases) + 4, 'write_cases' => count($writes), 'samples_per_case' => 3,
            'mysql' => DB::selectOne('SELECT VERSION() AS version')->version, 'php' => PHP_VERSION,
            'scope' => 'guarded synthetic CI, no production SLA',
        ]);
    }

    public static function scales(): array
    {
        return [[200], [500], [2000], [10000]];
    }

    private function seedScale(int $size, User $founder, CarbonImmutable $today): void
    {
        $jobs = max(10, intdiv($size, 5));
        $linked = intdiv($size, 10);
        $role = Role::findByName('reception', 'web');
        $jobRows = [];
        for ($i = 1; $i <= $jobs; $i++) {
            $jobRows[] = ['id' => $i, 'name' => sprintf('Synthetic contract benchmark job %05d', $i), 'is_active' => 1];
        }
        foreach (array_chunk($jobRows, 200) as $chunk) {
            DB::table('jobs')->insert($chunk);
        }
        $users = [];
        $members = [];
        for ($i = 1; $i <= $linked; $i++) {
            $users[] = ['id' => $i + 1, 'name' => 'Synthetic linked '.$i, 'username' => 'Contract.Bench.Linked.'.$i, 'password' => $founder->password, 'is_active' => true];
            $members[] = ['role_id' => $role->id, 'model_type' => (new User)->getMorphClass(), 'model_id' => $i + 1];
        }
        foreach (array_chunk($users, 200) as $chunk) {
            DB::table('users')->insert($chunk);
        }
        foreach (array_chunk($members, 200) as $chunk) {
            DB::table('model_has_roles')->insert($chunk);
        }
        $employees = [];
        for ($i = 1; $i <= $size; $i++) {
            $employees[] = ['id' => $i, 'job_id' => ($i - 1) % $jobs + 1, 'user_id' => $i <= $linked ? $i + 1 : null, 'name' => 'Synthetic contract employee '.$i, 'attendance_type' => $i % 2 + 1, 'is_active' => 1];
            if (count($employees) === 200 || $i === $size) {
                DB::table('employees')->insert($employees);
                $employees = [];
            }
        }
        $rows = [];
        $stamp = $today->utc()->format('Y-m-d H:i:s');
        for ($i = 1; $i <= $size; $i++) {
            $ranges = $i > $size - 3
                ? [[-200, -190], [-170, -160], [-140, -130], [-110, -100], [-10, null]]
                : [[-100, -80], [-70, -50], [-10, 10], [20, 29], [40, 49]];
            foreach ($ranges as $slot => [$start, $end]) {
                $type = $slot % 3 + 1;
                $rows[] = [
                    'employee_id' => $i, 'compensation_type' => $type,
                    'monthly_salary' => $type === 2 ? null : '4000.00', 'class_rate' => $type === 1 ? null : '150.00',
                    'start_date' => $today->addDays($start)->toDateString(), 'end_date' => $end === null ? null : $today->addDays($end)->toDateString(),
                    'created_by_user_id' => $founder->id, 'created_at' => $stamp, 'updated_at' => $stamp,
                ];
                if (count($rows) === 500) {
                    DB::table('employment_contracts')->insert($rows);
                    $rows = [];
                }
            }
        }
        if ($rows !== []) {
            DB::table('employment_contracts')->insert($rows);
        }
    }

    private function explain(Builder $query): array
    {
        // EXPLAIN ANALYZE really executes the SELECT in this disposable DB.
        // Run locking equivalents in a local transaction and release all locks.
        return DB::transaction(function () use ($query): array {
            $estimated = DB::select('EXPLAIN '.$query->toSql(), $query->getBindings());
            $actual = DB::select('EXPLAIN ANALYZE '.$query->toSql(), $query->getBindings());
            $this->assertNotEmpty($estimated);
            $this->assertNotEmpty($actual);

            return [
                'estimated' => array_map(static fn ($row): array => array_intersect_key((array) $row, array_flip(['table', 'type', 'possible_keys', 'key', 'rows', 'filtered', 'Extra'])), $estimated),
                'actual' => array_map(static fn ($row): string => (string) array_values((array) $row)[0], $actual),
            ];
        }, 1);
    }

    private function read(AuthenticationBrowser $browser, string $path, int $contractReads, callable $verify, ?int $employeeReads = null): array
    {
        $samples = [];
        for ($i = 0; $i < 3; $i++) {
            $start = hrtime(true);
            $response = $browser->request('GET', $path, options: ['headers' => ['X-Identity-Test-Mode' => 'employees-real-performance']]);
            $wall = round((hrtime(true) - $start) / 1000000, 3);
            $data = $this->contractData($response);
            $this->assertSame((string) $contractReads, $response->header('X-Test-Contracts-Reads'));
            if ($employeeReads !== null) {
                $this->assertSame((string) $employeeReads, $response->header('X-Test-Employees-Reads'));
            }
            $verify($data);
            $samples[] = ['wall_ms' => $wall] + $this->metrics($response);
        }

        return ['samples' => $samples, 'summary' => $this->summary($samples)];
    }

    private function write(AuthenticationBrowser $browser, string $method, string $path, ?array $data, int $status = 200): array
    {
        $start = hrtime(true);
        $response = $browser->request($method, $path, $data, ['headers' => ['X-Identity-Test-Mode' => 'employees-real-performance']]);
        $wall = round((hrtime(true) - $start) / 1000000, 3);
        $this->employeeCommitted($response, $status);
        $this->assertSame([], $response->json()['data']);

        return ['wall_ms' => $wall] + $this->metrics($response, true);
    }

    private function metrics(AuthenticationHttpResponse $response, bool $write = false): array
    {
        $metrics = ['response_bytes' => strlen($response->body)];
        foreach (['Query-Count', 'Php-Peak-Bytes', 'Contracts-Reads', 'Contracts-Writes', 'Employees-Reads', 'Employees-Account-Reads', 'Employees-Handler-Reads'] as $key) {
            $value = $response->header('X-Test-'.$key);
            $this->assertNotNull($value, $key);
            $metrics[strtolower(str_replace('-', '_', $key))] = (int) $value;
        }
        if ($write) {
            foreach (['Lock-Wait-Ms', 'Lock-Span-Ms', 'Commit-Ms', 'Transaction-Ms'] as $key) {
                $value = $response->header('X-Test-Employees-'.$key);
                $this->assertNotNull($value, $key);
                $this->assertGreaterThanOrEqual(0, (float) $value);
                $metrics[strtolower(str_replace('-', '_', $key))] = (float) $value;
            }
        }

        return $metrics;
    }

    private function summary(array $samples): array
    {
        $summary = [];
        foreach (array_keys($samples[0]) as $key) {
            $values = array_column($samples, $key);
            sort($values, SORT_NUMERIC);
            $summary[$key] = ['min' => min($values), 'median' => $values[intdiv(count($values), 2)], 'max' => max($values)];
        }

        return $summary;
    }

    private function emit(string $marker, array $data): void
    {
        fwrite(STDOUT, $marker.' '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }
}

<?php

namespace Tests\Feature;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Employees\Support\ContractInput;
use Modules\Employees\Support\ContractState;
use Modules\Identity\Models\Role;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Modules\Identity\Services\EmploymentContractsActivation;
use RuntimeException;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;

class EmploymentContractActionsTest extends AuthenticationHttpTestCase
{
    public function test_native_contract_input_transport_and_exact_compensation(): void
    {
        [$browser, $employee, $today] = $this->fixture();
        $path = $this->path($employee);
        $base = $this->terms(1, $today->subDays(40), $today->subDays(30));
        foreach ([
            ['compensationType', '1'], ['compensationType', true], ['compensationType', 4],
            ['monthlySalary', 4000], ['monthlySalary', 4000.25], ['monthlySalary', '0.00'],
            ['monthlySalary', '-1'], ['monthlySalary', '1.001'], ['monthlySalary', '10000000000.00'],
            ['monthlySalary', '1e3'], ['monthlySalary', ' 4000'], ['classRate', '1.00'],
            ['startDate', '2026-02-30'], ['startDate', '0000-01-01'], ['endDate', '1000-01-01'],
            ['notes', str_repeat('ع', 2001)], ['notes', []], ['employeeId', $employee],
            ['status', 1], ['version', 1], ['createdByUserId', 1],
            ['closePreviousContract', []], ['closePreviousContract', null],
        ] as [$field, $value]) {
            $this->assertSame(422, $this->send($browser, 'POST', $path, array_replace($base, [$field => $value]))->status, $field);
        }
        $this->assertSame(422, $this->send($browser, 'POST', $path.'?version=1', $base)->status);
        $this->assertSame(422, $this->send($browser, 'POST', $path, options: ['raw' => '[]'])->status);
        $this->assertSame(400, $this->send($browser, 'POST', $path, options: ['raw' => '{"broken":'])->status);
        $this->assertSame(422, $this->send($browser, 'POST', $path, options: [
            'raw' => 'compensationType=1', 'headers' => ['Content-Type' => 'application/x-www-form-urlencoded'],
        ])->status);
        $this->assertSame(0, DB::table('employment_contracts')->count());
        $response = $this->send($browser, 'POST', $path, array_replace($base, [
            'monthlySalary' => '9999999999.99', 'notes' => str_repeat('ع', 2000),
        ]), inspect: true);
        $this->success($response, 201);
        $this->assertSame('1', $response->header('X-Test-Redacted'));
        $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
        $first = DB::table('employment_contracts')->sole();
        $this->assertSame('9999999999.99', $first->monthly_salary);
        $this->assertSame(2000, mb_strlen($first->notes));
        $this->assertSame(1, (int) $first->version);
        $this->success($this->send($browser, 'POST', $path, $this->terms(2, $today->subDays(20), $today->subDays(10))), 201);
        $this->success($this->send($browser, 'POST', $path, $this->terms(3, $today->addDays(10), $today->addDays(10))), 201);
        $this->assertSame([1, 2, 3], DB::table('employment_contracts')->orderBy('id')->pluck('compensation_type')->map(fn ($type) => (int) $type)->all());
        $this->assertSame('150.00', DB::table('employment_contracts')->where('compensation_type', 2)->value('class_rate'));
        $this->assertNull(DB::table('employment_contracts')->where('compensation_type', 2)->value('monthly_salary'));
        $this->assertSame('4000.00', DB::table('employment_contracts')->where('compensation_type', 3)->value('monthly_salary'));
        $query = http_build_query(['filter' => ['compensationType' => 2, 'status' => 3,
            'startDateFrom' => $today->subDays(50)->toDateString(), 'startDateTo' => $today->toDateString()],
            'sort' => 'startDate', 'page' => 2, 'perPage' => 101]);
        $criteria = $this->send($browser, 'GET', $path.'?'.$query);
        $this->assertSame(200, $criteria->status);
        $this->assertSame(100, $criteria->json()['data']['perPage']);
        $this->assertSame(2, $criteria->json()['data']['compensationType']);
        $this->assertSame(3, $criteria->json()['data']['status']);
        foreach (['filter[status]=4', 'filter[monthlySalary]=1', 'filter[status][]=1', 'sort=id,-id', 'page=0', 'perPage[]=1', 'include=employee'] as $invalid) {
            $this->assertSame(422, $this->send($browser, 'GET', $path.'?'.$invalid)->status, $invalid);
        }
        $id = (int) $first->id;
        $this->assertSame(422, $this->send($browser, 'GET', $path.'/'.$id.'?version=1')->status);
        $this->assertSame(422, $this->send($browser, 'DELETE', $path.'/'.$id)->status);
        $this->assertSame(422, $this->send($browser, 'DELETE', $path.'/'.$id.'?version=1', ['version' => 1])->status);
        $this->assertSame(422, $this->send($browser, 'POST', $path.'/'.$id, ['notes' => 'x', 'version' => 1], [
            'headers' => ['X-HTTP-Method-Override' => 'PUT'],
        ])->status);
        $this->assertSame(3, DB::table('employment_contracts')->count());
    }

    public function test_native_confirmed_replacement_and_insert_failure_rollback(): void
    {
        [$browser, $employee, $today, $actor] = $this->fixture();
        $path = $this->path($employee);
        $this->success($this->send($browser, 'POST', $path, $this->terms(1, $today->subDays(10))), 201);
        $old = DB::table('employment_contracts')->sole();
        $future = $this->terms(3, $today);
        $this->conflict($this->send($browser, 'POST', $path, $future), 'CONTRACT_CONFIRMATION_REQUIRED');
        $this->conflict($this->send($browser, 'POST', $path, $this->terms(1, $today->subDay())), 'CONTRACT_OVERLAP');
        $confirmation = ['id' => (int) $old->id, 'version' => 1, 'reason' => 'Synthetic replacement reason'];
        $this->conflict($this->send($browser, 'POST', $path, $future + [
            'closePreviousContract' => array_replace($confirmation, ['version' => 2]),
        ]), 'CONTRACT_VERSION_CONFLICT');
        $this->conflict($this->send($browser, 'POST', $path, $future + [
            'closePreviousContract' => array_replace($confirmation, ['id' => (int) $old->id + 999]),
        ]), 'CONTRACT_STATE_CHANGED');
        $this->assertSame('2024-02-29', ContractState::dayBefore('2024-03-01'));
        $this->assertSame('2025-02-28', ContractState::dayBefore('2025-03-01'));
        $this->assertSame('2026-12-31', ContractState::dayBefore('2027-01-01'));
        $before = DB::table('employment_contracts')->get()->all();
        $fault = $this->send($browser, 'POST', $path, $future + ['closePreviousContract' => $confirmation], inspect: true, mode: 'contracts-create-rollback');
        $this->assertSame(500, $fault->status);
        $this->assertSame(RuntimeException::class, $fault->header('X-Test-Exception-Class'), $fault->header('X-Test-Contract-Failure-Site') ?? '');
        $this->assertSame('1', $fault->header('X-Test-Contract-Predecessor-Closed'), 'Insert fault must follow the actual locked predecessor update.');
        $this->assertSame('rolled_back', $fault->header('X-Test-Employees-Outcome'));
        $this->assertSame('1', $fault->header('X-Test-Redacted'));
        $this->assertEquals($before, DB::table('employment_contracts')->get()->all());
        $this->success($this->send($browser, 'POST', $path, $future + ['closePreviousContract' => $confirmation]), 201);
        $closed = DB::table('employment_contracts')->where('id', $old->id)->first();
        $this->assertSame($today->subDay()->toDateString(), $closed->end_date);
        $this->assertSame($confirmation['reason'], $closed->termination_reason);
        $this->assertSame(2, (int) $closed->version);
        $this->assertSame($actor, (int) $closed->updated_by_user_id);
        $new = DB::table('employment_contracts')->where('id', '!=', $old->id)->sole();
        $this->assertSame(1, (int) $new->version);
        $this->assertSame($today->toDateString(), $new->start_date);
        $this->assertNull($new->end_date);
        $this->assertNull($new->termination_reason);
        $this->conflict($this->send($browser, 'POST', $path, $future + ['closePreviousContract' => $confirmation]), 'CONTRACT_OVERLAP');
        $next = $this->terms(2, $today->addDays(10));
        $this->success($this->send($browser, 'POST', $path, $next + ['closePreviousContract' => [
            'id' => (int) $new->id, 'version' => 1, 'reason' => 'Synthetic planned replacement',
        ]]), 201);
        $nextId = (int) DB::table('employment_contracts')->max('id');
        $this->success($this->send($browser, 'DELETE', $path.'/'.$nextId.'?version=1'));
        $this->assertSame(2, DB::table('employment_contracts')->count());
        $this->assertSame($today->addDays(9)->toDateString(), DB::table('employment_contracts')->where('id', $new->id)->value('end_date'));
    }

    public function test_native_updates_versions_termination_and_future_delete(): void
    {
        [$browser, $employee, $today] = $this->fixture();
        $path = $this->path($employee);
        $active = $this->terms(1, $today->subDays(5), $today->addDays(5));
        $future = $this->terms(2, $today->addDays(10), $today->addDays(20));
        $this->success($this->send($browser, 'POST', $path, $active), 201);
        $this->success($this->send($browser, 'POST', $path, $future), 201);
        $rows = DB::table('employment_contracts')->orderBy('id')->get();
        $currentId = (int) $rows[0]->id;
        $futureId = (int) $rows[1]->id;
        $currentPath = $path.'/'.$currentId;
        $futurePath = $path.'/'.$futureId;
        $this->conflict($this->send($browser, 'PUT', $currentPath, $active + ['version' => 1]), 'CONTRACT_STATE_CHANGED');
        $this->success($this->send($browser, 'PUT', $futurePath, $future + ['version' => 1]));
        $this->assertSame(1, (int) DB::table('employment_contracts')->where('id', $futureId)->value('version'));
        $this->conflict($this->send($browser, 'PUT', $futurePath, array_replace($future, [
            'startDate' => $today->addDays(5)->toDateString(), 'version' => 1,
        ])), 'CONTRACT_OVERLAP');
        $this->success($this->send($browser, 'PUT', $futurePath, array_replace($future, ['classRate' => '225.25', 'version' => 1])));
        $this->assertSame('225.25', DB::table('employment_contracts')->where('id', $futureId)->value('class_rate'));
        $this->conflict($this->send($browser, 'PUT', $futurePath, ['notes' => null, 'version' => 1]), 'CONTRACT_VERSION_CONFLICT');
        $this->success($this->send($browser, 'PUT', $futurePath, ['notes' => '  revised  ', 'version' => 2]));
        $this->success($this->send($browser, 'PUT', $futurePath, ['notes' => 'revised', 'version' => 3]));
        $this->assertSame(3, (int) DB::table('employment_contracts')->where('id', $futureId)->value('version'));
        DB::table('employees')->where('id', $employee)->update(['is_active' => 0]);
        $this->conflict($this->send($browser, 'POST', $path, $this->terms(1, $today->addDays(100))), 'CONTRACT_STATE_CHANGED');
        $this->conflict($this->send($browser, 'PUT', $futurePath, $future + ['version' => 3]), 'CONTRACT_STATE_CHANGED');
        $this->success($this->send($browser, 'PUT', $futurePath, ['notes' => null, 'version' => 3]));
        $this->success($this->send($browser, 'PUT', $currentPath, ['notes' => 'Started notes only', 'version' => 1]));
        $termination = ['endDate' => $today->toDateString(), 'reason' => 'Synthetic termination reason', 'version' => 2];
        $this->conflict($this->send($browser, 'POST', $currentPath.'/terminate', array_replace($termination, [
            'endDate' => $today->subDay()->toDateString(),
        ])), 'CONTRACT_STATE_CHANGED');
        $this->conflict($this->send($browser, 'POST', $currentPath.'/terminate', array_replace($termination, [
            'endDate' => $today->addDays(5)->toDateString(),
        ])), 'CONTRACT_STATE_CHANGED');
        $this->assertSame(422, $this->send($browser, 'POST', $currentPath.'/terminate', array_replace($termination, ['reason' => '   ']))->status);
        $this->success($this->send($browser, 'POST', $currentPath.'/terminate', $termination));
        $this->assertSame($today->toDateString(), DB::table('employment_contracts')->where('id', $currentId)->value('end_date'));
        $this->assertSame($termination['reason'], DB::table('employment_contracts')->where('id', $currentId)->value('termination_reason'));
        $this->conflict($this->send($browser, 'POST', $currentPath.'/terminate', array_replace($termination, ['version' => 3])), 'CONTRACT_STATE_CHANGED');
        $this->conflict($this->send($browser, 'DELETE', $currentPath.'?version=3'), 'CONTRACT_STATE_CHANGED');
        $this->conflict($this->send($browser, 'DELETE', $futurePath.'?version=3'), 'CONTRACT_VERSION_CONFLICT');
        DB::table('employment_contracts')->where('id', $futureId)->update(['version' => ContractInput::MAX_VERSION]);
        $this->success($this->send($browser, 'PUT', $futurePath, ['notes' => null, 'version' => ContractInput::MAX_VERSION]));
        $this->conflict($this->send($browser, 'PUT', $futurePath, ['notes' => 'Changed', 'version' => ContractInput::MAX_VERSION]), 'CONTRACT_VERSION_CONFLICT');
        $this->success($this->send($browser, 'DELETE', $futurePath.'?version='.ContractInput::MAX_VERSION));
        $this->assertSame(1, DB::table('employment_contracts')->count());
        $this->assertSame($today->toDateString(), DB::table('employment_contracts')->sole()->end_date);
    }

    public function test_native_scope_permissions_and_employee_deletion_transition(): void
    {
        [$manager, $employee, $today] = $this->fixture();
        $path = $this->path($employee);
        $other = $this->employee();
        $this->success($this->send($manager, 'POST', $path, $this->terms(1, $today->subDay())), 201);
        $id = (int) DB::table('employment_contracts')->sole()->id;
        $this->assertSame(404, $this->send($manager, 'PUT', $this->path($other).'/'.$id, ['notes' => 'Cross employee', 'version' => 1])->status);
        $this->assertSame(404, $this->send($manager, 'DELETE', $this->path($other).'/'.$id.'?version=1')->status);
        $staff = $this->user('Contract.Actions.Writer', 'reception');
        $this->linkEmployeeForViability($staff);
        Role::findByName('reception', 'web')->givePermissionTo(['employees.employees.show', 'employees.contracts.store']);
        $writer = $this->browser($manager->server);
        $this->assertSame(200, $writer->login($staff->username)->status);
        $future = $this->terms(1, $today->addDay()) + ['closePreviousContract' => [
            'id' => $id, 'version' => 1, 'reason' => 'Synthetic closure',
        ]];
        $this->assertSame(403, $this->send($writer, 'POST', $path, $future)->status);
        $this->assertSame(403, $this->send($writer, 'POST', $this->path(999999), $future)->status);
        $this->assertSame(403, $this->send($writer, 'PUT', $path.'/'.$id, ['notes' => 'Denied', 'version' => 1])->status);
        $this->conflict($this->send($manager, 'DELETE', '/api/v1/employees/'.$employee), 'EMPLOYEE_REFERENCED');
        $marker = DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->sole();
        DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->delete();
        $this->conflict($this->send($manager, 'DELETE', '/api/v1/employees/'.$employee), 'EMPLOYEE_REFERENCED');
        $this->conflict($this->send($manager, 'POST', $path, $future), 'IDENTITY_SEED_REQUIRED');

        // The newer Groups marker cannot remain active without its contract
        // prerequisite. Prove fail-closed behavior before simulating an
        // older activation state in this isolated disposable database.
        $this->conflict($this->send($manager, 'DELETE', '/api/v1/employees/'.$other), 'IDENTITY_SEED_REQUIRED');
        $this->assertTrue(DB::table('employees')->where('id', $other)->exists());
        $this->assertSame(1, DB::table('identity_feature_provisions')->where('feature_key', ActivitiesGroupsActivation::FEATURE_KEY)->delete());
        // Coherent migrated but unprovisioned Groups schema: real references
        // are still protected, while unrelated Employee deletion is allowed.
        $this->success($this->send($manager, 'DELETE', '/api/v1/employees/'.$other));
        DB::table('identity_feature_provisions')->insert((array) $marker);
        DB::table('migrations')->where('migration', EmploymentContractsActivation::MIGRATION)->delete();
        $this->conflict($this->send($manager, 'DELETE', '/api/v1/employees/'.$employee), 'IDENTITY_SEED_REQUIRED');
        $this->assertTrue(DB::table('employees')->where('id', $employee)->exists());
        $this->assertSame(1, DB::table('employment_contracts')->count());
        // Restore the earlier schema state, only in the guarded disposable
        // fixture. A pre-contract schema cannot contain downstream Groups
        // tables or their migration records. Never disable FK checks.
        foreach (['activity_class_trainers', 'activity_classes', 'activity_group_schedules', 'activity_group_trainers', 'activity_groups'] as $table) {
            $this->assertSame(0, DB::table($table)->count(), $table);
            Schema::drop($table);
        }
        $this->assertSame(5, DB::table('migrations')->whereIn('migration', ActivitiesGroupsActivation::MIGRATIONS)->delete());
        DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->delete();
        Schema::drop('employment_contracts');
        $this->success($this->send($manager, 'DELETE', '/api/v1/employees/'.$employee));
        $this->assertFalse(DB::table('employees')->where('id', $employee)->exists());
    }

    private function fixture(): array
    {
        $actor = $this->user('Contract.Actions.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $today = CarbonImmutable::createFromTimestampMs($browser->timeMs, 'Africa/Cairo')->startOfDay();

        return [$browser, $this->employee(), $today, (int) $actor->id];
    }

    private function employee(): int
    {
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic job '.bin2hex(random_bytes(4))]);

        return (int) DB::table('employees')->insertGetId(['name' => 'Synthetic contract employee', 'job_id' => $job, 'attendance_type' => 1]);
    }

    private function path(int $employee): string
    {
        return '/api/v1/employees/'.$employee.'/contracts';
    }

    private function terms(int $type, CarbonImmutable $start, ?CarbonImmutable $end = null): array
    {
        return [
            'compensationType' => $type,
            'monthlySalary' => $type === 2 ? null : '4000',
            'classRate' => $type === 1 ? null : '150',
            'startDate' => $start->toDateString(),
            'endDate' => $end?->toDateString(),
            'notes' => null,
        ];
    }

    private function send(AuthenticationBrowser $browser, string $method, string $path, ?array $data = null, array $options = [], bool $inspect = false, string $mode = 'contracts-actions'): AuthenticationHttpResponse
    {
        $options['headers'] = ($options['headers'] ?? []) + [
            'X-Identity-Test-Mode' => $mode,
            'X-Identity-Test-Inspect' => $inspect ? '1' : '0',
        ];

        return $browser->request($method, $path, $data, $options);
    }

    private function success(AuthenticationHttpResponse $response, int $status = 200): void
    {
        $this->assertSame($status, $response->status, ($response->header('X-Test-Exception-Class') ?? '').' '.($response->header('X-Test-Contract-Failure-Site') ?? ''));
        $this->assertSame([], $response->json()['data']);
        $this->assertStringContainsString('private', $response->header('Cache-Control') ?? '');
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
    }

    private function conflict(AuthenticationHttpResponse $response, string $code): void
    {
        $this->assertSame(409, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($code, $response->json()['errors']['code']);
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
    }
}

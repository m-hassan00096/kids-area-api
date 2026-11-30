<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Models\Role;
use Tests\Support\EmployeeHttpFixtures;
use Tests\Support\EmploymentContractHttpFixtures;

class EmploymentContractAuthorizationHttpTest extends AuthenticationHttpTestCase
{
    use EmployeeHttpFixtures, EmploymentContractHttpFixtures;

    public function test_all_six_routes_require_parent_and_specific_permission_before_lookup(): void
    {
        $manager = $this->user('Contract.Auth.Manager');
        $server = $this->server();
        $admin = $this->browser($server);
        $this->assertSame(200, $admin->login($manager->username)->status);
        $today = $this->contractToday($admin);
        $path = $this->contractPath(999999);
        $terms = $this->contractTerms(1, $today->addDay());
        $parent = 'employees.employees.show';
        $keys = EmployeesPermissions::contractKeys();
        $sets = [[], [$parent], $keys, ...array_map(static fn (string $key): array => [$parent, $key], $keys), [$parent, ...$keys]];
        $operations = [
            ['GET', $path, null, 'index'],
            ['GET', $path.'/1', null, 'show'],
            ['POST', $path, $terms, 'store'],
            ['PUT', $path.'/1', ['notes' => null, 'version' => 1], 'update'],
            ['DELETE', $path.'/1?version=1', null, 'delete'],
            ['POST', $path.'/1/terminate', ['endDate' => $today->toDateString(), 'reason' => 'Synthetic end', 'version' => 1], 'terminate'],
        ];
        foreach ($sets as $index => $permissions) {
            $role = Role::create(['name' => 'fixture-contract-authority-'.$index, 'guard_name' => 'web', 'is_active' => true]);
            $role->syncPermissions($permissions);
            $staff = $this->user('Contract.Auth.Staff.'.$index, $role->name);
            $this->linkEmployeeForViability($staff);
            $browser = $this->browser($server);
            $this->assertSame(200, $browser->login($staff->username)->status);
            foreach ($operations as [$method, $uri, $body, $suffix]) {
                $allowed = in_array($parent, $permissions, true) && in_array('employees.contracts.'.$suffix, $permissions, true);
                $response = $browser->request($method, $uri, $body, $this->contractInspect());
                $this->assertSame($allowed ? 404 : 403, $response->status, $index.' '.$method.' '.$suffix);
                $this->assertSame('0', $response->header('X-Test-Contracts-Reads'));
                $this->assertSame('0', $response->header('X-Test-Contracts-Writes'));
                if (! $allowed) {
                    $this->assertSame('0', $response->header('X-Test-Employees-Reads'));
                }
                $this->assertArrayNotHasKey('data', $response->json());
            }
            $typeAllowed = in_array($parent, $permissions, true) && array_intersect($permissions, [
                'employees.contracts.index', 'employees.contracts.show', 'employees.contracts.store', 'employees.contracts.update',
            ]) !== [];
            $statusAllowed = in_array($parent, $permissions, true) && in_array('employees.contracts.index', $permissions, true);
            foreach (['compensationTypes' => $typeAllowed, 'contractStatuses' => $statusAllowed] as $key => $allowed) {
                $response = $browser->request('GET', '/api/v1/selects?selects='.$key);
                $this->assertSame($allowed ? 200 : 403, $response->status, $index.' '.$key);
                $this->assertSame('0', $response->header('X-Test-Contracts-Reads'));
                $this->assertSame('0', $response->header('X-Test-Select-Reads'));
            }
            $confirmed = $browser->request('POST', $path, $terms + ['closePreviousContract' => ['id' => 1, 'version' => 1, 'reason' => 'Synthetic confirmation']]);
            $allowed = array_diff([$parent, 'employees.contracts.store', 'employees.contracts.terminate'], $permissions) === [];
            $this->assertSame($allowed ? 404 : 403, $confirmed->status);
        }
        $this->assertSame(0, DB::table('employment_contracts')->count());
    }

    public function test_real_nested_scope_transport_select_batches_and_private_data(): void
    {
        $manager = $this->user('Contract.Auth.Privacy');
        $server = $this->server();
        $browser = $this->browser($server);
        $this->assertSame(200, $browser->login($manager->username)->status);
        $job = $this->employeeJob();
        $employee = $this->employeeRow($job);
        $other = $this->employeeRow($job, 'Other employee');
        $terms = $this->contractTerms(3, $this->contractToday($browser)->addDays(5));
        $id = $this->contractCreate($browser, $employee, $terms);
        $path = $this->contractPath($employee, $id);
        $cross = $this->contractPath($other, $id);
        foreach ([
            ['GET', $cross, null], ['PUT', $cross, ['notes' => 'Not my contract', 'version' => 1]],
            ['DELETE', $cross.'?version=1', null], ['POST', $cross.'/terminate', ['endDate' => $terms['startDate'], 'version' => 1, 'reason' => 'Synthetic end']],
        ] as [$method, $uri, $payload]) {
            $response = $browser->request($method, $uri, $payload, $this->contractInspect());
            $this->assertSame(404, $response->status);
            $this->assertSame('0', $response->header('X-Test-Contracts-Writes'));
            $this->assertStringNotContainsString($terms['monthlySalary'], $response->body);
        }
        $guest = $this->browser($server);
        $this->assertSame(401, $guest->request('GET', $path)->status);
        foreach ([
            ['PUT', $path, ['notes' => 'Synthetic denied change', 'version' => 1], ['csrf' => 'bad'], 419],
            ['GET', $path, null, ['headers' => ['Origin' => 'https://wrong.example.test']], 403],
            ['POST', $path, ['notes' => 'Synthetic forbidden override', 'version' => 1], ['headers' => ['X-HTTP-Method-Override' => 'PUT']], 422],
            ['GET', $path.'?include=employee', null, [], 422],
            ['DELETE', $path.'?version=1', ['version' => 1], [], 422],
            ['DELETE', $path.'?version=01', null, [], 422],
            ['GET', $this->contractPath($employee).'/'.PHP_INT_MAX.'0', null, [], 404],
        ] as [$method, $uri, $payload, $options, $status]) {
            $response = $browser->request($method, $uri, $payload, $options);
            $this->assertSame($status, $response->status);
            $this->assertSame('0', $response->header('X-Test-Contracts-Writes'));
        }
        $expected = [
            ['label' => 'compensationTypes', 'options' => [
                ['value' => 1, 'label' => 'راتب شهري ثابت'], ['value' => 2, 'label' => 'أجر بالحصة'], ['value' => 3, 'label' => 'راتب ثابت + أجر بالحصة'],
            ]],
            ['label' => 'contractStatuses', 'options' => [
                ['value' => 1, 'label' => 'مستقبلي'], ['value' => 2, 'label' => 'ساري'], ['value' => 3, 'label' => 'منتهي'],
            ]],
        ];
        $select = $browser->request('GET', '/api/v1/selects?selects=compensationTypes,contractStatuses');
        $this->assertSame($expected, $this->contractData($select));
        $this->assertSame('0', $select->header('X-Test-Contracts-Reads'));
        $this->assertSame('0', $select->header('X-Test-Select-Reads'));
        $this->assertSame(array_reverse($expected), $this->contractData($browser->request('GET', '/api/v1/selects?selects=contractStatuses,compensationTypes')));
        foreach (['contractStatuses,contractStatuses', 'compensationTypes,unknown', 'compensationTypes,contractStatuses,jobs,attendanceTypes,roles,permissions'] as $invalid) {
            $this->assertSame(422, $browser->request('GET', '/api/v1/selects?selects='.$invalid)->status);
        }
        $staff = $this->user('Contract.Auth.Mixed', 'reception');
        $this->linkEmployeeForViability($staff);
        Role::findByName('reception', 'web')->givePermissionTo(['employees.employees.index', 'employees.employees.show', 'employees.contracts.show']);
        $reader = $this->browser($server);
        $this->assertSame(200, $reader->login($staff->username)->status);
        foreach (['jobs,contractStatuses', 'contractStatuses,jobs', 'compensationTypes,contractStatuses'] as $keys) {
            $denied = $reader->request('GET', '/api/v1/selects?selects='.$keys);
            $this->assertSame(403, $denied->status);
            $this->assertSame('0', $denied->header('X-Test-Select-Reads'));
            $this->assertSame('0', $denied->header('X-Test-Contracts-Reads'));
        }
        $this->assertSame([$expected[0]], $this->contractData($reader->request('GET', '/api/v1/selects?selects=compensationTypes')));
        $this->assertSame(403, $reader->request('GET', $this->contractPath($employee))->status);
        $this->assertSame($terms['monthlySalary'], $this->contractData($reader->request('GET', $path))['monthlySalary']);
        $this->assertStringNotContainsString($terms['monthlySalary'], $reader->request('GET', '/api/v1/employees/'.$employee)->body);
        $bad = $browser->request('PUT', $path, ['notes' => 'Synthetic private submission', 'monthlySalary' => '87654321.234', 'version' => 1], $this->contractInspect());
        $this->assertSame(422, $bad->status);
        $this->assertSame('1', $bad->header('X-Test-Redacted'));
        $this->assertStringNotContainsString('87654321.234', $bad->body);
        $this->assertStringNotContainsString('Synthetic private submission', $bad->body);
        $this->assertSame(1, DB::table('employment_contracts')->count());
        $this->assertSame(1, (int) DB::table('employment_contracts')->sole()->version);
    }
}

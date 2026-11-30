<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Tests\Support\EmployeeHttpFixtures;

class EmployeeAuthorizationHttpTest extends AuthenticationHttpTestCase
{
    use EmployeeHttpFixtures;

    public function test_all_ten_capabilities_and_dual_account_capabilities_on_actual_routes(): void
    {
        $this->user('Employees.Permission.Founder');
        $server = $this->server();
        $job = $this->employeeJob();
        $missing = '/api/v1/employees/'.PHP_INT_MAX;
        $missingJob = '/api/v1/jobs/'.PHP_INT_MAX;
        $matrix = [
            [['employees.jobs.index'], 'GET', '/api/v1/jobs', null, 200],
            [['employees.jobs.show'], 'GET', $missingJob, null, 404],
            [['employees.jobs.store'], 'POST', '/api/v1/jobs', ['name' => ''], 422],
            [['employees.jobs.update'], 'PUT', $missingJob, ['name' => 'Missing job', 'isActive' => 1], 404],
            [['employees.jobs.delete'], 'DELETE', $missingJob, null, 404],
            [['employees.employees.index'], 'GET', '/api/v1/employees', null, 200],
            [['employees.employees.show'], 'GET', $missing, null, 404],
            [['employees.employees.store'], 'POST', '/api/v1/employees', $this->employeeFields(PHP_INT_MAX), 422],
            [['employees.employees.update'], 'PUT', $missing, $this->employeeFields($job) + ['isActive' => 1], 404],
            [['employees.employees.delete'], 'DELETE', $missing, null, 404],
            [['employees.employees.show', 'identity.users.create'], 'POST', $missing.'/account', $this->employeeAccount('Missing.Account'), 404],
            [['employees.employees.show', 'identity.users.update'], 'PUT', $missing.'/account', $this->employeeAccount('Missing.Account', true), 404],
        ];
        $sets = array_map(fn (string $key) => [$key], [...EmployeesPermissions::keys(), 'identity.users.create', 'identity.users.update']);
        $sets = [...$sets, [], ['employees.employees.show', 'identity.users.create'], ['employees.employees.show', 'identity.users.update']];
        foreach ($sets as $index => $permissions) {
            $role = Role::create(['name' => 'employees-capability-'.$index, 'guard_name' => 'web', 'is_active' => true]);
            foreach ($permissions as $permission) {
                $role->givePermissionTo(Permission::findByName($permission, 'web'));
            }
            $user = $this->user('Employees.Capability.'.$index, $role->name);
            $this->employeeRow($job, $user->name, $user->id);
            $browser = $this->browser($server);
            $this->assertSame(200, $browser->login($user->username)->status);
            foreach ($matrix as [$required, $method, $path, $body, $allowedStatus]) {
                $allowed = array_diff($required, $permissions) === [];
                $response = $browser->request($method, $path, $body);
                $this->assertSame($allowed ? $allowedStatus : 403, $response->status, $index.' '.$method.' '.$path);
                if (! $allowed) {
                    $this->assertSame('0', $response->header('X-Test-Employees-Reads'));
                    $this->assertSame('0', $response->header('X-Test-Employees-Writes'));
                    $this->assertArrayNotHasKey('data', $response->json());
                }
            }
            foreach ([
                'jobs' => ['employees.employees.index', 'employees.employees.store', 'employees.employees.update'],
                'attendanceTypes' => ['employees.employees.index', 'employees.employees.show', 'employees.employees.store', 'employees.employees.update'],
                'employeeStatuses' => ['employees.employees.index', 'employees.employees.show', 'employees.employees.update'],
                'jobStatuses' => ['employees.jobs.index', 'employees.jobs.show', 'employees.jobs.update'],
            ] as $key => $allowedKeys) {
                $allowed = array_intersect($allowedKeys, $permissions) !== [];
                $response = $browser->request('GET', '/api/v1/selects?selects='.$key);
                $this->assertSame($allowed ? 200 : 403, $response->status, $index.' '.$key);
                $this->assertSame($allowed && $key === 'jobs' ? '1' : '0', $response->header('X-Test-Select-Reads'));
            }
        }
        $this->assertSame(count($sets), DB::table('employees')->count());
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_native_transport_and_live_denials_precede_domain_lookup(): void
    {
        $manager = $this->user('Employees.Denials.Manager');
        $role = Role::create(['name' => 'employees-denial-reader', 'guard_name' => 'web', 'is_active' => true]);
        $role->givePermissionTo('employees.employees.show');
        $staff = $this->user('Employees.Denials.Reader', $role->name);
        $job = $this->employeeJob();
        $id = $this->employeeRow($job, $staff->name, $staff->id);
        $path = '/api/v1/employees/'.$id;
        $server = $this->server();
        $admin = $this->browser($server);
        $reader = $this->browser($server);
        $guest = $this->browser($server);
        $this->assertSame(200, $admin->login($manager->username)->status);
        $this->assertSame(200, $reader->login($staff->username)->status);
        $this->assertSame(200, $reader->request('GET', $path)->status);
        $role->revokePermissionTo('employees.employees.show');
        $denied = $reader->request('GET', $path);
        $this->assertSame(403, $denied->status);
        $this->assertSame('0', $denied->header('X-Test-Employees-Reads'));
        $this->assertSame(401, $guest->request('GET', $path)->status);
        foreach (['missing', 'bad'] as $csrf) {
            $response = $admin->request('PUT', $path, $this->employeeFields($job) + ['isActive' => 0], ['csrf' => $csrf]);
            $this->assertSame(419, $response->status);
            $this->assertSame('0', $response->header('X-Test-Employees-Reads'));
            $this->assertSame('0', $response->header('X-Test-Employees-Writes'));
        }
        foreach ([['Origin' => 'https://untrusted.example'], ['Authorization' => 'Bearer synthetic-not-a-token']] as $headers) {
            $response = $admin->request('GET', $path, options: ['headers' => $headers]);
            $this->assertSame(403, $response->status);
            $this->assertSame('0', $response->header('X-Test-Employees-Reads'));
        }
        $this->assertSame(1, DB::table('employees')->where('id', $id)->value('is_active'));
    }
}

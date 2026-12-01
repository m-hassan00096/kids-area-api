<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Role;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\EmployeeHttpFixtures;
use Tests\Support\EmploymentContractHttpFixtures;

class EmploymentContractRaceHttpTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, EmployeeHttpFixtures, EmploymentContractHttpFixtures;

    public function test_native_overlapping_creation_and_confirmed_renewal_serialize_on_current_rows(): void
    {
        [$a, $b] = $this->contractPair();
        $today = $this->contractToday($a);
        $job = $this->employeeJob();
        $employee = $this->employeeRow($job);
        $path = $this->contractPath($employee);
        $terms = $this->contractTerms(1, $today->addDays(10));
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, $terms, $this->employeeMode('employees-real-contract-hold-insert', 'first')),
            $b->prepare('POST', $path, array_replace($terms, ['startDate' => $today->addDays(11)->toDateString()]), $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first, 201);
        $this->employeeRejected($second, 409, 'CONTRACT_OVERLAP');
        $this->assertSame('0', $second->header('X-Test-Contracts-Writes'));
        $this->assertSame(1, DB::table('employment_contracts')->where('employee_id', $employee)->count());

        $employee = $this->employeeRow($job, 'Renewal employee');
        $path = $this->contractPath($employee);
        $old = $this->contractCreate($a, $employee, $this->contractTerms(1, $today->subDays(10)));
        $next = $this->contractTerms(3, $today->addDays(5)) + ['closePreviousContract' => [
            'id' => $old, 'version' => 1, 'reason' => 'Synthetic concurrent renewal',
        ]];
        [$first, $second] = $this->race(
            $a->prepare('POST', $path, $next, $this->employeeMode('employees-real-contract-hold-update', 'first')),
            $b->prepare('POST', $path, $next, $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first, 201);
        $this->employeeRejected($second, 409, 'CONTRACT_OVERLAP');
        $this->assertSame('0', $second->header('X-Test-Contracts-Writes'));
        $rows = DB::table('employment_contracts')->where('employee_id', $employee)->orderBy('start_date')->get();
        $this->assertCount(2, $rows);
        $this->assertSame($today->addDays(4)->toDateString(), $rows[0]->end_date);
        $this->assertSame(2, (int) $rows[0]->version);
        $this->assertSame(1, (int) $rows[1]->version);
        $this->assertNull($rows[1]->end_date);
    }

    public function test_native_stale_edit_delete_and_terminate_interleavings(): void
    {
        [$a, $b] = $this->contractPair();
        $today = $this->contractToday($a);
        $job = $this->employeeJob();
        $employee = $this->employeeRow($job);
        $future = $this->contractCreate($a, $employee, $this->contractTerms(2, $today->addDays(10), $today->addDays(20)));
        $path = $this->contractPath($employee, $future);
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path, ['notes' => 'First notes', 'version' => 1], $this->employeeMode('employees-real-contract-hold-update', 'first')),
            $b->prepare('PUT', $path, ['notes' => 'Stale notes', 'version' => 1], $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeRejected($second, 409, 'CONTRACT_VERSION_CONFLICT');
        $this->assertSame('First notes', DB::table('employment_contracts')->where('id', $future)->value('notes'));
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path, ['notes' => 'Second notes', 'version' => 2], $this->employeeMode('employees-real-contract-hold-update', 'first')),
            $b->prepare('DELETE', $path.'?version=2', options: $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeRejected($second, 409, 'CONTRACT_VERSION_CONFLICT');
        [$first, $second] = $this->race(
            $a->prepare('DELETE', $path.'?version=3', options: $this->employeeMode('employees-real-contract-hold-delete', 'first')),
            $b->prepare('PUT', $path, ['notes' => 'Deleted target', 'version' => 3], $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeRejected($second, 404);
        $this->assertFalse(DB::table('employment_contracts')->where('id', $future)->exists());
        $current = $this->contractCreate($a, $employee, $this->contractTerms(1, $today->subDays(5)));
        $path = $this->contractPath($employee, $current);
        $termination = ['endDate' => $today->toDateString(), 'reason' => 'Synthetic race termination', 'version' => 1];
        [$first, $second] = $this->race(
            $a->prepare('POST', $path.'/terminate', $termination, $this->employeeMode('employees-real-contract-hold-update', 'first')),
            $b->prepare('PUT', $path, ['notes' => 'Stale after termination', 'version' => 1], $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeRejected($second, 409, 'CONTRACT_VERSION_CONFLICT');
        $row = DB::table('employment_contracts')->sole();
        $this->assertSame(2, (int) $row->version);
        $this->assertSame($termination['endDate'], $row->end_date);
        $this->assertSame($termination['reason'], $row->termination_reason);
    }

    public function test_native_employee_delete_and_stop_versus_contract_creation_both_orders(): void
    {
        [$a, $b] = $this->contractPair();
        $today = $this->contractToday($a);
        $job = $this->employeeJob();
        $terms = $this->contractTerms(1, $today->addDays(5));
        foreach ([true, false] as $createFirst) {
            $employee = $this->employeeRow($job);
            $path = $this->contractPath($employee);
            $parent = '/api/v1/employees/'.$employee;
            if ($createFirst) {
                [$first, $second] = $this->race(
                    $a->prepare('POST', $path, $terms, $this->employeeMode('employees-real-contract-hold-insert', 'first')),
                    $b->prepare('DELETE', $parent, options: $this->employeeMode('employees-real-observe', 'second')),
                    'manager',
                    case: 'contract creation before employee delete',
                );
                $this->employeeCommitted($first, 201);
                $this->employeeRejected($second, 409, 'EMPLOYEE_REFERENCED');
                $this->assertTrue(DB::table('employees')->where('id', $employee)->exists());
                $this->assertSame(1, DB::table('employment_contracts')->where('employee_id', $employee)->count());
            } else {
                [$first, $second] = $this->race(
                    $a->prepare('DELETE', $parent, options: $this->employeeMode('employees-real-hold-delete', 'first')),
                    $b->prepare('POST', $path, $terms, $this->employeeMode('employees-real-observe', 'second')),
                    'manager',
                    case: 'employee delete before contract creation',
                );
                $this->employeeCommitted($first);
                $this->employeeRejected($second, 404);
                $this->assertFalse(DB::table('employees')->where('id', $employee)->exists());
                $this->assertSame(0, DB::table('employment_contracts')->where('employee_id', $employee)->count());
            }
        }
        foreach ([true, false] as $createFirst) {
            $employee = $this->employeeRow($job);
            $path = $this->contractPath($employee);
            $parent = '/api/v1/employees/'.$employee;
            $stop = $this->employeeFields($job) + ['isActive' => 0];
            if ($createFirst) {
                [$first, $second] = $this->race(
                    $a->prepare('POST', $path, $terms, $this->employeeMode('employees-real-contract-hold-insert', 'first')),
                    $b->prepare('PUT', $parent, $stop, $this->employeeMode('employees-real-observe', 'second')),
                    'manager',
                    case: 'contract creation before employee stop',
                );
                $this->employeeCommitted($first, 201);
                $this->employeeCommitted($second);
                $this->assertSame(1, DB::table('employment_contracts')->where('employee_id', $employee)->count());
            } else {
                [$first, $second] = $this->race(
                    $a->prepare('PUT', $parent, $stop, $this->employeeMode('employees-real-hold-update', 'first')),
                    $b->prepare('POST', $path, $terms, $this->employeeMode('employees-real-observe', 'second')),
                    'manager',
                    case: 'employee stop before contract creation',
                );
                $this->employeeCommitted($first);
                $this->employeeRejected($second, 409, 'CONTRACT_STATE_CHANGED');
                $this->assertSame(0, DB::table('employment_contracts')->where('employee_id', $employee)->count());
            }
            $this->assertSame(0, (int) DB::table('employees')->where('id', $employee)->value('is_active'));
        }
    }

    public function test_native_waiting_contract_write_rechecks_permission_and_session_revocation(): void
    {
        $founder = $this->user('Contract.Race.Authority');
        $a = $this->browser($this->server());
        $this->assertSame(200, $a->login($founder->username)->status);
        $job = $this->employeeJob();
        $employee = $this->employeeRow($job);
        $path = $this->contractPath($employee);
        $terms = $this->contractTerms(1, $this->contractToday($a)->addDay());
        foreach ([true, false] as $active) {
            $role = Role::create(['name' => 'contract-race-authority-'.(int) $active, 'guard_name' => 'web', 'is_active' => true]);
            $role->givePermissionTo(['employees.employees.show', 'employees.contracts.store']);
            $staff = $this->user('Contract.Race.Staff.'.(int) $active, $role->name);
            $this->employeeRow($job, $staff->name, $staff->id);
            $b = $this->browser($this->server());
            $this->assertSame(200, $b->login($staff->username)->status);
            // Revoke only a grant, or disable the role while retaining its
            // grants. Each case must pause on its actual native DML.
            $permissions = $active
                ? ['employees.employees.show']
                : ['employees.employees.show', 'employees.contracts.store'];
            $mode = $active ? 'employees-real-contract-hold-role-revoke' : 'hold-role-write';
            $generation = $staff->auth_version;
            [$first, $second] = $this->race(
                $a->prepare('PUT', '/api/v1/roles/'.$role->id, ['name' => $role->name, 'isActive' => $active, 'permissions' => $permissions], $this->employeeMode($mode, 'first')),
                $b->prepare('POST', $path, $terms, $this->employeeMode('employees-real-observe', 'second')),
                'manager',
            );
            $this->assertSame(200, $first->status);
            $this->employeeRejected($second, $active ? 403 : 401);
            $this->assertSame('0', $second->header('X-Test-Contracts-Writes'));
            $this->assertSame(0, DB::table('employment_contracts')->where('employee_id', $employee)->count());
            $currentRole = $role->fresh();
            $this->assertSame($active, $currentRole->is_active);
            $this->assertEqualsCanonicalizing($permissions, $currentRole->permissions()->pluck('name')->all());
            $this->assertSame($active ? $generation : $generation + 1, $staff->fresh()->auth_version);
            $this->assertSame($active ? 200 : 401, $b->me()->status);
        }
    }

    private function contractPair(): array
    {
        $founder = $this->user('Contract.Race.Manager');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($founder->username)->status);
        $this->assertSame(200, $b->login($founder->username)->status);

        return [$a, $b];
    }
}

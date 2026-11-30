<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\EmployeeHttpFixtures;
use Tests\Support\EmploymentContractHttpFixtures;

class EmploymentContractFaultHttpTest extends AuthenticationHttpTestCase
{
    use EmployeeHttpFixtures, EmploymentContractHttpFixtures;

    public function test_actual_route_predecessor_update_insert_fault_and_lost_commit_acknowledgement(): void
    {
        $founder = $this->user('Contract.Fault.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $today = $this->contractToday($browser);
        $employee = $this->employeeRow($this->employeeJob());
        $path = $this->contractPath($employee);
        $old = $this->contractCreate($browser, $employee, $this->contractTerms(1, $today->subDays(10)));
        $terms = $this->contractTerms(3, $today->addDay()) + ['closePreviousContract' => [
            'id' => $old, 'version' => 1, 'reason' => 'Synthetic fault renewal reason',
        ]];
        $before = DB::table('employment_contracts')->orderBy('id')->get()->all();
        $fault = $browser->request('POST', $path, $terms, $this->employeeMode('employees-real-contract-insert-rollback'));
        $this->employeeRejected($fault, 500);
        $this->assertSame(RuntimeException::class, $fault->header('X-Test-Exception-Class'));
        $this->assertSame('1', $fault->header('X-Test-Contract-Predecessor-Closed'));
        $this->assertSame('1', $fault->header('X-Test-Contracts-Writes'));
        $this->assertSame('1', $fault->header('X-Test-Redacted'));
        $this->assertEquals($before, DB::table('employment_contracts')->orderBy('id')->get()->all());

        $unknown = $browser->request('POST', $path, $terms, $this->employeeMode('employees-real-commit-ack'));
        $this->assertSame(503, $unknown->status);
        $this->assertSame('unknown', $unknown->header('X-Test-Employees-Outcome'));
        $this->assertSame('1', $unknown->header('X-Test-Actual-Commit-Count'));
        $this->assertSame('2', $unknown->header('X-Test-Contracts-Writes'));
        $this->assertSame('1', $unknown->header('X-Test-Redacted'));
        $rows = DB::table('employment_contracts')->where('employee_id', $employee)->orderBy('start_date')->get();
        $this->assertCount(2, $rows);
        $this->assertSame($today->toDateString(), $rows[0]->end_date);
        $this->assertSame(2, (int) $rows[0]->version);
        $this->assertSame(1, (int) $rows[1]->version);
        $this->assertSame(2, $this->contractData($browser->request('GET', $path))['pagination']['total']);
        $this->contractConflict($browser->request('POST', $path, $terms), 'CONTRACT_OVERLAP');
        $this->assertEquals($rows->all(), DB::table('employment_contracts')->where('employee_id', $employee)->orderBy('start_date')->get()->all());
    }

    public function test_native_lock_timeout_and_post_commit_restore_failure_are_not_replayed(): void
    {
        $founder = $this->user('Contract.Fault.Timeout');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $employee = $this->employeeRow($this->employeeJob());
        $path = $this->contractPath($employee);
        $terms = $this->contractTerms(1, $this->contractToday($browser)->addDay());
        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
            $start = microtime(true);
            $timeout = $browser->request('POST', $path, $terms, $this->employeeMode('employees-real-observe'));
            $this->assertGreaterThanOrEqual(4.5, microtime(true) - $start);
            $this->assertLessThan(20, microtime(true) - $start);
            $this->employeeRejected($timeout, 503);
            $this->assertSame('1205', $timeout->header('X-Test-Employees-MySQL-Code'));
            $this->assertSame('1', $timeout->header('X-Test-Employees-MySQL-Count'));
            $this->assertSame('0', $timeout->header('X-Test-Contracts-Writes'));
            $this->assertSame('1', $timeout->header('X-Test-Redacted'));
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('employment_contracts')->count());
        $committed = $browser->request('POST', $path, $terms, $this->employeeMode('employees-real-timeout-restore'));
        $this->employeeCommitted($committed, 201);
        $this->assertSame('1', $committed->header('X-Test-Contracts-Writes'));
        $this->assertSame('2', $committed->header('X-Test-Employees-Timeout-Statements'));
        $this->assertSame('1', $committed->header('X-Test-Employees-Restore-Warning'));
        $this->assertSame('1', $committed->header('X-Test-Redacted'));
        $this->assertSame(1, DB::table('employment_contracts')->count());
        $this->assertSame(1, (int) DB::table('employment_contracts')->sole()->version);
        $this->contractConflict($browser->request('POST', $path, $terms), 'CONTRACT_OVERLAP');
        $this->assertSame(1, DB::table('employment_contracts')->count());
    }
}

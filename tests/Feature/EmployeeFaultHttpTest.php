<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\EmployeeHttpFixtures;

class EmployeeFaultHttpTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, EmployeeHttpFixtures;

    public function test_real_account_link_and_session_revocation_faults_rollback_all_authoritative_changes(): void
    {
        $founder = $this->user('Employees.Fault.Founder');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $job = $this->employeeJob();
        $id = $this->employeeRow($job);
        $path = '/api/v1/employees/'.$id;
        $account = $this->employeeAccount('Employees.Fault.Linked');
        $before = $this->employeeSnapshot();
        $failed = $browser->request('POST', $path.'/account', $account, $this->employeeMode('employees-real-fault-link'));
        $this->employeeRejected($failed, 500);
        $this->assertSame($before, $this->employeeSnapshot());
        $this->assertStringNotContainsString($account['password'], $failed->body);
        $this->assertSame('1', $failed->header('X-Test-Redacted'));
        $this->employeeCommitted($browser->request('POST', $path.'/account', $account), 201);
        $user = User::where('username', $account['username'])->sole();
        $staff = $this->browser($browser->server);
        $this->assertSame(200, $staff->login($user->username, $account['password'])->status);
        $before = $this->employeeSnapshot();
        $failed = $browser->request('PUT', $path, $this->employeeFields($job, 'Must roll back') + ['isActive' => 0], $this->employeeMode('employees-real-fault-revoke'));
        $this->employeeRejected($failed, 500);
        $this->assertSame($before, $this->employeeSnapshot());
        $this->assertNotNull($this->binding($staff));
        $this->assertSame(200, $staff->me()->status);
        $this->employeeCommitted($browser->request('PUT', $path, $this->employeeFields($job, 'Committed name') + ['isActive' => 0]));
        $this->assertSame(401, $staff->me()->status);
        $this->assertFalse($user->fresh()->is_active);
    }

    public function test_real_lock_timeout_and_lost_account_commit_ack_are_not_retried(): void
    {
        $founder = $this->user('Employees.Fault.Lock');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $job = $this->employeeJob();
        $id = $this->employeeRow($job);
        $path = '/api/v1/employees/'.$id;
        $before = $this->employeeSnapshot();
        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
            $start = microtime(true);
            $response = $browser->request('PUT', $path, $this->employeeFields($job, 'Timed out') + ['isActive' => 1], $this->employeeMode('employees-real-observe'));
            $this->assertGreaterThanOrEqual(4.5, microtime(true) - $start);
            $this->assertLessThan(20, microtime(true) - $start);
            $this->employeeRejected($response, 503);
            $this->assertSame('1205', $response->header('X-Test-Employees-MySQL-Code'));
            $this->assertSame('1', $response->header('X-Test-Employees-MySQL-Count'));
            $this->assertSame('0', $response->header('X-Test-Employees-Writes'));
        } finally {
            DB::rollBack();
        }
        $this->assertSame($before, $this->employeeSnapshot());
        $account = $this->employeeAccount('Employees.Fault.Unknown');
        $response = $browser->request('POST', $path.'/account', $account, $this->employeeMode('employees-real-commit-ack'));
        $this->assertSame(503, $response->status);
        $this->assertSame('unknown', $response->header('X-Test-Employees-Outcome'));
        $this->assertSame('1', $response->header('X-Test-Actual-Commit-Count'));
        $user = User::where('username', $account['username'])->sole();
        $this->assertSame($user->id, DB::table('employees')->where('id', $id)->value('user_id'));
        $detail = $browser->request('GET', $path);
        $this->assertSame(200, $detail->status);
        $this->assertSame($user->id, $detail->json()['data']['account']['userId']);
        $duplicate = $browser->request('POST', $path.'/account', $account);
        $this->assertSame(409, $duplicate->status);
        $this->assertSame(2, User::count());
    }

    public function test_real_native_deadlock_and_timeout_restoration_fault_never_replay_employee_write(): void
    {
        $founder = $this->user('Employees.Fault.Native');
        $browser = $this->browser($this->server());
        $external = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $job = $this->employeeJob();
        $id = $this->employeeRow($job);
        $path = '/api/v1/employees/'.$id;
        $before = $this->employeeSnapshot();
        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
            $response = $browser->request('PUT', $path, $this->employeeFields($job, 'Timed out with restore fault') + ['isActive' => 1], $this->employeeMode('employees-real-timeout-restore'));
            $this->employeeRejected($response, 503);
            $this->assertSame('1205', $response->header('X-Test-Employees-MySQL-Code'));
            $this->assertSame('1', $response->header('X-Test-Employees-MySQL-Count'));
            $this->assertSame('2', $response->header('X-Test-Employees-Timeout-Statements'));
            $this->assertSame('1', $response->header('X-Test-Employees-Restore-Warning'));
            $this->assertSame('0', $response->header('X-Test-Employees-Writes'));
            $this->assertSame('1', $response->header('X-Test-Redacted'));
        } finally {
            DB::rollBack();
        }
        $this->assertSame($before, $this->employeeSnapshot());

        [$first, $second] = $this->race(
            $external->prepare('POST', '/api/v1/__fixture-roles-deadlock/'.$founder->id, options: $this->employeeMode('hold-roles-deadlock', 'first')),
            $browser->prepare('PUT', $path, $this->employeeFields($job, 'Deadlocked employee') + ['isActive' => 1], $this->employeeMode('employees-real-observe', 'second')),
            'users',
        );
        $this->assertSame(201, $first->status);
        $this->employeeRejected($second, 503);
        $this->assertSame('1213', $second->header('X-Test-Employees-MySQL-Code'));
        $this->assertSame('1', $second->header('X-Test-Employees-MySQL-Count'));
        $this->assertSame('0', $second->header('X-Test-Employees-Writes'));
        $this->assertSame('1', $second->header('X-Test-Redacted'));
        $this->assertSame($before, $this->employeeSnapshot());
        $this->assertSame(100, DB::table('identity_login_throttles')->where('scope', 250)->count());
    }

    public function test_real_employee_reads_and_errors_hide_sensitive_fields_and_query_events(): void
    {
        $manager = $this->user('Employees.Privacy.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $job = $this->employeeJob('Sensitive fixture job');
        $id = $this->employeeRow($job, 'Sensitive fixture employee');
        DB::table('employees')->where('id', $id)->update(['phone' => '01000000001', 'address' => 'Synthetic private address', 'notes' => 'Synthetic private notes']);
        $path = '/api/v1/employees/'.$id;
        $inspect = ['headers' => ['X-Identity-Test-Inspect' => '1']];
        foreach (['/api/v1/employees?filter[search]=Sensitive', $path, '/api/v1/selects?selects=jobs,attendanceTypes,employeeStatuses,jobStatuses'] as $read) {
            $response = $browser->request('GET', $read, options: $inspect);
            $this->assertSame(200, $response->status);
            $this->assertSame('0', $response->header('X-Test-Employees-Sensitive-Query-Visible'));
            $this->assertSame('0', $response->header('X-Test-Employees-Account-Reads'));
            $this->assertSame('1', $response->header('X-Test-Redacted'));
            $this->assertStringContainsString('no-store', $response->header('Cache-Control'));
        }
        $bad = $browser->request('PUT', $path, ['name' => 'Synthetic hidden submitted name', 'password' => 'synthetic-employee-secret', 'unknownField' => 'Never echo synthetic private text'], $inspect);
        $this->assertSame(422, $bad->status);
        foreach (['Synthetic hidden submitted name', 'synthetic-employee-secret', 'unknownField', 'Never echo synthetic private text'] as $secret) {
            $this->assertStringNotContainsString($secret, $bad->body);
        }
        $this->assertSame('1', $bad->header('X-Test-Redacted'));
        $this->assertSame('0', $bad->header('X-Test-Error-Report-Count'));
        $this->assertSame('Sensitive fixture employee', DB::table('employees')->where('id', $id)->value('name'));
    }
}

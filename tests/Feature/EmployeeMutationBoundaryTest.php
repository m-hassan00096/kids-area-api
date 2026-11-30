<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;

class EmployeeMutationBoundaryTest extends AuthenticationHttpTestCase
{
    private const ACCOUNT_PASSWORD = 'synthetic-employee-account-password';

    public function test_native_lock_timeout_rollback_duplicate_and_lost_acknowledgement(): void
    {
        $manager = $this->user('Employee.Boundary.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $fields = ['name' => 'Synthetic job'];

        DB::beginTransaction();
        try {
            DB::table('roles')->where('name', 'manager')->lockForUpdate()->first();
            $start = microtime(true);
            $this->assertBoundary($this->send($browser, 'POST', '/jobs', $fields), 503, 'rolled_back', 0);
            $this->assertGreaterThanOrEqual(4.5, microtime(true) - $start);
            $this->assertLessThan(20, microtime(true) - $start);
        } finally {
            DB::rollBack();
        }
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertBoundary($this->send($browser, 'POST', '/jobs', $fields, 'rollback'), 500, 'rolled_back', 1);
        $this->assertSame(0, DB::table('jobs')->count());
        $duplicate = $this->send($browser, 'POST', '/jobs', $fields, 'duplicate');
        $this->assertBoundary($duplicate, 422, 'rolled_back', 1);
        $this->assertArrayHasKey('name', $duplicate->json()['errors']);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertBoundary($this->send($browser, 'POST', '/jobs', $fields, 'deadlock-code'), 503, 'rolled_back', 1);
        $this->assertSame(0, DB::table('jobs')->count());
        $response = $this->send($browser, 'POST', '/jobs', $fields, 'ack');
        $this->assertBoundary($response, 503, 'unknown', 1);
        $this->assertSame('1', $response->header('X-Test-Employees-Commits'));
        $this->assertSame('unknown', $response->header('X-Test-Employees-File-Outcome'));
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_current_capability_session_and_activation_checked_before_mutation(): void
    {
        $this->user('Employee.Boundary.Founder');
        $staff = $this->user('Employee.Boundary.Staff', 'reception');
        $role = Role::findByName('reception', 'web');
        $role->givePermissionTo(['employees.jobs.store', 'employees.employees.show', 'identity.users.create']);
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($staff->username)->status);
        $fields = ['name' => 'Synthetic job'];
        $this->assertBoundary($this->send($browser, 'POST', '/jobs', $fields, 'revoke'), 403, 'rolled_back', 0);
        $this->assertSame(200, $browser->me()->status);
        $role->givePermissionTo('employees.jobs.store');

        $job = DB::table('jobs')->insertGetId($fields);
        $employee = DB::table('employees')->insertGetId(['name' => 'Synthetic target', 'job_id' => $job, 'attendance_type' => 1]);
        $this->assertBoundary($this->send($browser, 'POST', '/employees/'.$employee.'/account', $this->account('Employee.New', $role->id), 'revoke-account'), 403, 'rolled_back', 0);
        $this->assertNull(DB::table('employees')->where('id', $employee)->value('user_id'));
        $this->assertSame(2, User::count());
        DB::table('identity_feature_provisions')->where('feature_key', 'employees.core.v1')->delete();
        $blocked = $this->send($browser, 'POST', '/jobs', ['name' => 'Blocked']);
        $this->assertBoundary($blocked, 409, 'rolled_back', 0);
        $this->assertSame('IDENTITY_SEED_REQUIRED', $blocked->json()['errors']['code']);
        $this->assertBoundary($this->send($browser, 'POST', '/jobs', ['name' => 'Expired'], 'session'), 401, 'rolled_back', 0);
        $this->assertSame(1, DB::table('jobs')->count());
    }

    public function test_link_create_rename_and_disable_are_atomic_with_ordered_locks(): void
    {
        $manager = $this->user('Employee.Boundary.Founder');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic job']);
        $nextJob = DB::table('jobs')->insertGetId(['name' => 'Synthetic next job']);
        $employee = DB::table('employees')->insertGetId(['name' => 'Synthetic person', 'job_id' => $job, 'attendance_type' => 1]);
        $role = Role::findByName('reception', 'web');
        $account = $this->account('Employee.Linked', $role->id);
        $this->assertBoundary($this->send($browser, 'POST', '/employees/'.$employee.'/account', $account, 'rollback'), 500, 'rolled_back', 1);
        $this->assertNull(DB::table('employees')->where('id', $employee)->value('user_id'));
        $this->assertSame(1, User::count());
        $response = $this->send($browser, 'POST', '/employees/'.$employee.'/account', $account);
        $this->assertBoundary($response, 200, 'committed', 1);
        $this->assertLockOrder($response);
        $user = User::where('username', 'Employee.Linked')->sole();
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $employee)->value('user_id'));
        $this->assertSame('Synthetic person', $user->name);
        $this->assertNull($user->phone);
        $this->assertNull($user->avatar_key);
        $this->assertSame('argon2id', password_get_info($user->password)['algoName']);
        $this->assertTrue(Hash::check(self::ACCOUNT_PASSWORD, $user->password));
        $this->assertSame(['reception'], $user->roles()->pluck('name')->all());
        $staffBrowser = $this->browser($browser->server);
        $this->assertSame(200, $staffBrowser->login($user->username, self::ACCOUNT_PASSWORD)->status);
        $generation = $user->auth_version;
        $data = ['name' => 'Synthetic renamed', 'jobId' => $nextJob, 'attendanceType' => 2, 'isActive' => 0];
        $this->assertBoundary($this->send($browser, 'PUT', '/employees/'.$employee, $data, 'rollback'), 500, 'rolled_back', 1);
        $this->assertSame('Synthetic person', $user->fresh()->name);
        $this->assertSame(1, (int) DB::table('employees')->where('id', $employee)->value('is_active'));
        $this->assertSame($generation, $user->fresh()->auth_version);
        $this->assertNotNull($this->binding($staffBrowser));

        $response = $this->send($browser, 'PUT', '/employees/'.$employee, $data);
        $this->assertBoundary($response, 200, 'committed', 1);
        $this->assertLockOrder($response);
        $this->assertSame('Synthetic renamed', $user->fresh()->name);
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame($generation + 1, $user->fresh()->auth_version);
        $this->assertNull($this->binding($staffBrowser));
        $this->assertSame($nextJob, (int) DB::table('employees')->where('id', $employee)->value('job_id'));
        $this->assertBoundary($this->send($browser, 'PUT', '/employees/'.$employee, array_replace($data, ['isActive' => 1])), 200, 'committed', 1);
        $this->assertFalse($user->fresh()->is_active, 'Employee reactivation must not enable login.');
        $this->assertSame($generation + 1, $user->fresh()->auth_version);

        $update = ['username' => $user->username, 'email' => null, 'roleId' => $role->id, 'isActive' => true];
        $hash = $user->fresh()->password;
        $this->assertBoundary($this->send($browser, 'PUT', '/employees/'.$employee.'/account', $update), 200, 'committed', 1);
        $this->assertTrue($user->fresh()->is_active);
        $this->assertSame($hash, $user->fresh()->password);
        $update['isActive'] = false;
        $update['password'] = 'synthetic-reset-password';
        $update['passwordConfirmation'] = 'synthetic-reset-password';
        $this->assertBoundary($this->send($browser, 'PUT', '/employees/'.$employee.'/account', $update), 200, 'committed', 1);
        $this->assertSame($generation + 2, $user->fresh()->auth_version, 'Combined disable and reset increments only once.');
        $this->assertTrue(Hash::check('synthetic-reset-password', $user->fresh()->password));
    }

    public function test_conditional_identity_capability_and_self_session_cleanup(): void
    {
        $this->user('Employee.Boundary.Founder');
        $staff = $this->user('Employee.Boundary.Self', 'reception');
        $role = Role::findByName('reception', 'web');
        $role->givePermissionTo('employees.employees.update');
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic job']);
        $employee = DB::table('employees')->insertGetId(['name' => $staff->name, 'job_id' => $job, 'attendance_type' => 1, 'user_id' => $staff->id]);
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($staff->username)->status);
        $generation = $staff->auth_version;
        $fields = ['name' => 'Synthetic corrected name', 'jobId' => $job, 'attendanceType' => 1, 'isActive' => 1];
        $this->assertBoundary($this->send($browser, 'PUT', '/employees/'.$employee, $fields), 200, 'committed', 1);
        $this->assertSame($fields['name'], $staff->fresh()->name);
        $this->assertSame($generation, $staff->fresh()->auth_version);
        $fields['isActive'] = 0;
        $fields['name'] = 'Forbidden change';
        $this->assertBoundary($this->send($browser, 'PUT', '/employees/'.$employee, $fields), 403, 'rolled_back', 1);
        $this->assertSame('Synthetic corrected name', $staff->fresh()->name);
        $this->assertTrue($staff->fresh()->is_active);
        $this->assertNotNull($this->binding($browser));
        $role->givePermissionTo('identity.users.update');
        $this->assertBoundary($this->send($browser, 'PUT', '/employees/'.$employee, $fields), 200, 'committed', 1);
        $this->assertFalse($staff->fresh()->is_active);
        $this->assertSame($generation + 1, $staff->fresh()->auth_version);
        $this->assertSame(0, DB::table('sessions')->where('auth_user_id', $staff->id)->count());
        $this->assertSame(401, $browser->me()->status);
    }

    private function account(string $username, int $role): array
    {
        return ['username' => $username, 'email' => null, 'roleId' => $role,
            'password' => self::ACCOUNT_PASSWORD, 'passwordConfirmation' => self::ACCOUNT_PASSWORD];
    }

    private function send(AuthenticationBrowser $browser, string $method, string $path, array $fields, string $mode = 'write'): AuthenticationHttpResponse
    {
        return $browser->request($method, '/api/v1'.$path, $fields, ['headers' => ['X-Identity-Test-Mode' => 'employees-boundary-'.$mode]]);
    }

    private function assertBoundary(AuthenticationHttpResponse $response, int $status, string $outcome, int $calls): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($outcome, $response->header('X-Test-Employees-Outcome'));
        $this->assertSame((string) $calls, $response->header('X-Test-Employees-Calls'));
        if ($outcome !== 'unknown') {
            $this->assertSame('9', $response->header('X-Test-Employees-Wait'));
        }
        if ($status >= 400) {
            $this->assertFalse($response->json()['success']);
            $this->assertArrayNotHasKey('data', $response->json());
        }
    }

    private function assertLockOrder(AuthenticationHttpResponse $response): void
    {
        $order = explode(',', $response->header('X-Test-Employees-Order') ?? '');
        $roles = array_search('roles', $order, true);
        $users = array_search('users', $order, true);
        $sessions = array_search('sessions', $order, true);
        $jobs = array_search('jobs', $order, true);
        $employees = array_search('employees', $order, true);
        foreach ([$roles, $users, $sessions, $jobs, $employees] as $position) {
            $this->assertIsInt($position);
        }
        $this->assertLessThan($users, $roles);
        $this->assertLessThan($sessions, $users);
        $this->assertLessThan($jobs, $sessions);
        $this->assertLessThan($employees, $jobs);
    }
}

<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Support\PermissionCatalogue;
use Tests\Support\AuthenticationRaceHarness;
use Tests\Support\AvatarFixtures;
use Tests\Support\EmployeeHttpFixtures;

class EmployeeRaceHttpTest extends AuthenticationHttpTestCase
{
    use AuthenticationRaceHarness, EmployeeHttpFixtures;

    public function test_real_overlapping_job_name_employee_phone_and_assignment_state_races(): void
    {
        [$a, $b] = $this->pair();
        [$first, $second] = $this->race(
            $a->prepare('POST', '/api/v1/jobs', ['name' => 'Concurrent job'], $this->employeeMode('employees-real-hold-job-insert', 'first')),
            $b->prepare('POST', '/api/v1/jobs', ['name' => 'Concurrent job'], $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first, 201);
        $this->employeeRejected($second, 422);
        $this->assertArrayHasKey('name', $second->json()['errors']);
        $this->assertSame('1062', $second->header('X-Test-Employees-MySQL-Code'));
        $job = (int) DB::table('jobs')->sole()->id;

        $fields = $this->employeeFields($job) + ['phone' => '01000000001'];
        [$first, $second] = $this->race(
            $a->prepare('POST', '/api/v1/employees', $fields, $this->employeeMode('employees-real-hold-insert', 'first')),
            $b->prepare('POST', '/api/v1/employees', $fields, $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first, 201);
        $this->employeeRejected($second, 422);
        $this->assertArrayHasKey('phone', $second->json()['errors']);
        $this->assertSame('1062', $second->header('X-Test-Employees-MySQL-Code'));
        $this->assertSame(1, DB::table('employees')->count());

        foreach (['disable', 'delete'] as $operation) {
            $target = $this->employeeJob('Assignment '.$operation);
            $path = '/api/v1/jobs/'.$target;
            $stop = $operation === 'disable' ? 'PUT' : 'DELETE';
            $body = $operation === 'disable' ? ['name' => 'Assignment '.$operation, 'isActive' => 0] : null;
            $mode = $operation === 'disable' ? 'employees-real-hold-job-update' : 'employees-real-hold-job-delete';
            [$first, $second] = $this->race(
                $a->prepare($stop, $path, $body, $this->employeeMode($mode, 'first')),
                $b->prepare('POST', '/api/v1/employees', $this->employeeFields($target), $this->employeeMode('employees-real-observe', 'second')),
                'manager',
            );
            $this->employeeCommitted($first);
            $this->employeeRejected($second, 422);
            $this->assertArrayHasKey('jobId', $second->json()['errors']);
            $this->assertSame(0, DB::table('employees')->where('job_id', $target)->count());

            $target = $this->employeeJob('Reverse assignment '.$operation);
            $path = '/api/v1/jobs/'.$target;
            $body = $operation === 'disable' ? ['name' => 'Reverse assignment '.$operation, 'isActive' => 0] : null;
            [$first, $second] = $this->race(
                $a->prepare('POST', '/api/v1/employees', $this->employeeFields($target), $this->employeeMode('employees-real-hold-insert', 'first')),
                $b->prepare($stop, $path, $body, $this->employeeMode('employees-real-observe', 'second')),
                'manager',
            );
            $this->employeeCommitted($first, 201);
            $this->employeeRejected($second, 409, 'JOB_REFERENCED');
            $this->assertSame(1, DB::table('jobs')->where('id', $target)->value('is_active'));
            $this->assertSame(1, DB::table('employees')->where('job_id', $target)->count());
        }
    }

    public function test_real_account_creation_duplicate_and_delete_stop_interleavings(): void
    {
        [$a, $b] = $this->pair();
        $job = $this->employeeJob();
        $id = $this->employeeRow($job);
        $path = '/api/v1/employees/'.$id;
        [$first, $second] = $this->race(
            $a->prepare('POST', $path.'/account', $this->employeeAccount('Race.Link.First'), $this->employeeMode('employees-real-hold-account-insert', 'first')),
            $b->prepare('POST', $path.'/account', $this->employeeAccount('Race.Link.Second'), $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first, 201);
        $this->employeeRejected($second, 409, 'EMPLOYEE_ACCOUNT_ALREADY_EXISTS');
        $this->assertSame(2, User::count());
        $this->assertSame(User::where('username', 'Race.Link.First')->value('id'), DB::table('employees')->where('id', $id)->value('user_id'));

        foreach (['delete', 'stop'] as $operation) {
            $id = $this->employeeRow($job);
            $path = '/api/v1/employees/'.$id;
            $method = $operation === 'delete' ? 'DELETE' : 'PUT';
            $body = $operation === 'delete' ? null : $this->employeeFields($job) + ['isActive' => 0];
            $mode = $operation === 'delete' ? 'employees-real-hold-delete' : 'employees-real-hold-update';
            $before = User::count();
            [$first, $second] = $this->race(
                $a->prepare($method, $path, $body, $this->employeeMode($mode, 'first')),
                $b->prepare('POST', $path.'/account', $this->employeeAccount('Race.Blocked.'.$operation), $this->employeeMode('employees-real-observe', 'second')),
                'manager',
            );
            $this->employeeCommitted($first);
            $this->employeeRejected($second, $operation === 'delete' ? 404 : 409, $operation === 'stop' ? 'EMPLOYEE_INACTIVE' : null);
            $this->assertSame($before, User::count());

            $id = $this->employeeRow($job);
            $path = '/api/v1/employees/'.$id;
            [$first, $second] = $this->race(
                $a->prepare('POST', $path.'/account', $this->employeeAccount('Race.Winner.'.$operation), $this->employeeMode('employees-real-hold-account-insert', 'first')),
                $b->prepare($method, $path, $body, $this->employeeMode('employees-real-observe', 'second')),
                'manager',
            );
            $this->employeeCommitted($first, 201);
            $user = User::findOrFail(DB::table('employees')->where('id', $id)->value('user_id'));
            if ($operation === 'delete') {
                $this->employeeRejected($second, 409, 'EMPLOYEE_REFERENCED');
                $this->assertTrue($user->is_active);
            } else {
                $this->employeeCommitted($second);
                $this->assertFalse($user->is_active);
                $this->assertSame(0, DB::table('employees')->where('id', $id)->value('is_active'));
            }
            $this->assertSame($before + 1, User::count());
        }
    }

    public function test_real_rename_and_enable_stop_both_orders_under_shared_mutex(): void
    {
        [$a, $b] = $this->pair();
        $job = $this->employeeJob();
        $user = $this->user('Race.Linked.Staff', 'reception');
        $id = $this->employeeRow($job, $user->name, $user->id);
        $path = '/api/v1/employees/'.$id;
        $update = $this->employeeAccount($user->username, true);
        $generation = $user->auth_version;
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path, $this->employeeFields($job, 'Renamed employee') + ['isActive' => 1], $this->employeeMode('employees-real-hold-update', 'first')),
            $b->prepare('PUT', $path.'/account', array_replace($update, ['email' => 'race-linked@example.test']), $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeCommitted($second);
        $this->assertSame('Renamed employee', $user->fresh()->name);
        $this->assertSame('race-linked@example.test', $user->fresh()->email);
        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertSame($generation, $user->fresh()->auth_version);
        $stop = $this->employeeFields($job, 'Renamed employee') + ['isActive' => 0];
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path, $stop, $this->employeeMode('employees-real-hold-update', 'first')),
            $b->prepare('PUT', $path.'/account', $update, $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeRejected($second, 409, 'EMPLOYEE_INACTIVE');
        $this->assertFalse($user->fresh()->is_active);
        $this->employeeCommitted($a->request('PUT', $path, array_replace($stop, ['isActive' => 1])));
        $this->assertFalse($user->fresh()->is_active);
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path.'/account', $update, $this->employeeMode('employees-real-hold-account-update', 'first')),
            $b->prepare('PUT', $path, $stop, $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeCommitted($second);
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame(0, DB::table('employees')->where('id', $id)->value('is_active'));
        $this->assertSame($generation + 2, $user->fresh()->auth_version);
    }

    public function test_waiting_employee_write_rechecks_role_revocation_and_session_eligibility(): void
    {
        $founder = $this->user('Race.Revoke.Manager');
        $role = Role::create(['name' => 'employee-race-writer', 'guard_name' => 'web', 'is_active' => true]);
        $role->givePermissionTo('employees.employees.update');
        $staff = $this->user('Race.Revoke.Staff', $role->name);
        $job = $this->employeeJob();
        $this->employeeRow($job, $staff->name, $staff->id);
        $target = $this->employeeRow($job);
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($founder->username)->status);
        $this->assertSame(200, $b->login($staff->username)->status);
        $rolePath = '/api/v1/roles/'.$role->id;
        $path = '/api/v1/employees/'.$target;
        [$first, $second] = $this->race(
            $a->prepare('PUT', $rolePath, ['name' => 'employee-race-revoked', 'isActive' => true, 'permissions' => []], $this->employeeMode('hold-role-write', 'first')),
            $b->prepare('PUT', $path, $this->employeeFields($job, 'Must not commit') + ['isActive' => 1], $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->assertSame(200, $first->status);
        $this->employeeRejected($second, 403);
        $this->assertSame('0', $second->header('X-Test-Employees-Writes'));
        $this->assertSame('Fixture employee', DB::table('employees')->where('id', $target)->value('name'));
    }

    public function test_last_viable_nine_permission_admin_survives_concurrent_employee_stop_and_role_revocation(): void
    {
        $founderRole = Role::create(['name' => 'founder-custom-nine', 'guard_name' => 'web', 'is_active' => true]);
        $founderRole->syncPermissions(PermissionCatalogue::keys(includeClassExceptions: false));
        $backupRole = Role::create(['name' => 'backup-custom-nine', 'guard_name' => 'web', 'is_active' => true]);
        $backupRole->syncPermissions(EmployeesActivation::targetEssential());
        $founder = $this->user('Employees.LastAdmin.Founder', $founderRole->name);
        $backup = $this->user('Employees.LastAdmin.Backup', $backupRole->name);
        $job = $this->employeeJob();
        $id = $this->employeeRow($job, $backup->name, $backup->id);
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $staff = $this->browser($b->server);
        $this->assertSame(200, $a->login($founder->username)->status);
        $this->assertSame(200, $b->login($founder->username)->status);
        $this->assertSame(200, $staff->login($backup->username)->status);
        $generation = $backup->auth_version;
        $path = '/api/v1/employees/'.$id;
        $rolePath = '/api/v1/roles/'.$founderRole->id;
        $reduced = array_values(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ['employees.employees.store']));
        $roleUpdate = ['name' => 'founder-custom-reduced', 'isActive' => true, 'permissions' => $reduced];
        $stop = $this->employeeFields($job, $backup->name) + ['isActive' => 0];
        [$first, $second] = $this->race(
            $a->prepare('PUT', $rolePath, $roleUpdate, $this->employeeMode('hold-role-write', 'first')),
            $b->prepare('PUT', $path, $stop, $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->assertSame(200, $first->status);
        $this->employeeRejected($second, 409, 'IDENTITY_LAST_ADMIN');
        $this->assertTrue($backup->fresh()->is_active);
        $this->assertSame($generation, $backup->fresh()->auth_version);
        $this->assertSame(1, DB::table('employees')->where('id', $id)->value('is_active'));
        $this->assertSame(200, $staff->me()->status);
        $this->assertSame(200, $a->request('PUT', $rolePath, ['name' => 'founder-custom-nine', 'isActive' => true, 'permissions' => PermissionCatalogue::keys(includeClassExceptions: false)])->status);
        [$first, $second] = $this->race(
            $a->prepare('PUT', $path, $stop, $this->employeeMode('employees-real-hold-update', 'first')),
            $b->prepare('PUT', $rolePath, $roleUpdate, $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->assertSame(409, $second->status);
        $this->assertSame('IDENTITY_LAST_ADMIN', $second->json()['errors']['code']);
        $this->assertSame('founder-custom-nine', $founderRole->fresh()->name);
        $this->assertTrue($founderRole->fresh()->hasPermissionTo('employees.employees.store'));
        $this->assertFalse($backup->fresh()->is_active);
        $this->assertSame($generation + 1, $backup->fresh()->auth_version);
        $this->assertSame(401, $staff->me()->status);
    }

    public function test_waiting_employee_write_rejects_session_revoked_by_role_disable(): void
    {
        $founder = $this->user('Employees.RoleDisable.Founder');
        $role = Role::create(['name' => 'employee-disable-writer', 'guard_name' => 'web', 'is_active' => true]);
        $role->givePermissionTo('employees.employees.update');
        $staff = $this->user('Employees.RoleDisable.Staff', $role->name);
        $job = $this->employeeJob();
        $this->employeeRow($job, $staff->name, $staff->id);
        $target = $this->employeeRow($job);
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($founder->username)->status);
        $this->assertSame(200, $b->login($staff->username)->status);
        $generation = $staff->auth_version;
        [$first, $second] = $this->race(
            $a->prepare('PUT', '/api/v1/roles/'.$role->id, ['name' => $role->name, 'isActive' => false, 'permissions' => ['employees.employees.update']], $this->employeeMode('hold-role-write', 'first')),
            $b->prepare('PUT', '/api/v1/employees/'.$target, $this->employeeFields($job, 'Must not commit') + ['isActive' => 1], $this->employeeMode('employees-real-observe', 'second')),
            'manager',
        );
        $this->assertSame(200, $first->status);
        $this->employeeRejected($second, 401);
        $this->assertSame('0', $second->header('X-Test-Employees-Writes'));
        $this->assertSame('Fixture employee', DB::table('employees')->where('id', $target)->value('name'));
        $this->assertSame($generation + 1, $staff->fresh()->auth_version);
        $this->assertSame(0, DB::table('sessions')->where('auth_user_id', $staff->id)->count());
    }

    public function test_distinct_employees_competing_for_same_username_or_email_rollback_loser_without_orphan(): void
    {
        [$a, $b] = $this->pair();
        $job = $this->employeeJob();
        foreach (['username', 'email'] as $field) {
            $firstId = $this->employeeRow($job, 'First '.$field);
            $secondId = $this->employeeRow($job, 'Second '.$field);
            $first = $this->employeeAccount('Race.Credentials.First.'.$field);
            $second = $this->employeeAccount('Race.Credentials.Second.'.$field);
            if ($field === 'username') {
                $second['username'] = $first['username'];
            } else {
                $first['email'] = 'Concurrent.Email@example.test';
                $second['email'] = 'concurrent.email@example.test';
            }
            $before = User::count();
            [$one, $two] = $this->race(
                $a->prepare('POST', '/api/v1/employees/'.$firstId.'/account', $first, $this->employeeMode('employees-real-hold-account-insert', 'first')),
                $b->prepare('POST', '/api/v1/employees/'.$secondId.'/account', $second, $this->employeeMode('employees-real-observe', 'second')),
                'manager',
            );
            $this->employeeCommitted($one, 201);
            $this->employeeRejected($two, 422);
            $this->assertArrayHasKey($field, $two->json()['errors']);
            $this->assertSame('1062', $two->header('X-Test-Employees-MySQL-Code'));
            $this->assertSame('1', $two->header('X-Test-Employees-MySQL-Count'));
            $this->assertSame($before + 1, User::count());
            $this->assertSame(User::where('username', $first['username'])->value('id'), DB::table('employees')->where('id', $firstId)->value('user_id'));
            $this->assertNull(DB::table('employees')->where('id', $secondId)->value('user_id'));
        }
    }

    public function test_real_public_photo_replacement_and_employee_delete_races_keep_only_current_references(): void
    {
        [$a, $b] = $this->pair();
        $job = $this->employeeJob();
        $id = $this->employeeRow($job);
        $path = '/api/v1/employees/'.$id;
        $root = $this->barrierDir.'/employee-storage/app/public/employees/';
        $fields = $this->employeeFields($job) + ['isActive' => 1, '_method' => 'PUT'];
        $this->employeeCommitted($a->request('POST', $path, options: $this->photoUpload($fields, 8)));
        $old = DB::table('employees')->where('id', $id)->value('photo_path');
        $this->assertFileExists($root.$old);

        [$first, $second] = $this->race(
            $a->prepare('POST', $path, options: $this->photoUpload($fields, 16, 'employees-real-hold-update', 'first')),
            $b->prepare('POST', $path, options: $this->photoUpload($fields, 32, 'employees-real-normal', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeCommitted($second);
        $current = DB::table('employees')->where('id', $id)->value('photo_path');
        $this->assertNotSame($old, $current);
        $this->assertFileDoesNotExist($root.$old);
        $this->assertSame([$root.$current], glob($root.'*'));
        $this->assertSame([32, 32], array_slice(getimagesize($root.$current), 0, 2));

        [$first, $second] = $this->race(
            $a->prepare('POST', $path, options: $this->photoUpload($fields, 64, 'employees-real-hold-update', 'first')),
            $b->prepare('DELETE', $path, options: $this->employeeMode('employees-real-normal', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeCommitted($second);
        $this->assertSame(0, DB::table('employees')->count());
        $this->assertSame([], glob($root.'*'));

        $id = $this->employeeRow($job);
        $path = '/api/v1/employees/'.$id;
        $this->employeeCommitted($a->request('POST', $path, options: $this->photoUpload($fields, 16)));
        [$first, $second] = $this->race(
            $a->prepare('DELETE', $path, options: $this->employeeMode('employees-real-hold-delete', 'first')),
            $b->prepare('POST', $path, options: $this->photoUpload($fields, 32, 'employees-real-normal', 'second')),
            'manager',
        );
        $this->employeeCommitted($first);
        $this->employeeRejected($second, 404);
        $this->assertSame(0, DB::table('employees')->count());
        $this->assertSame([], glob($root.'*'));
        $this->assertSame([], glob($this->barrierDir.'/employee-storage/app/private/employee-stage/*'));
    }

    private function photoUpload(array $fields, int $size, string $mode = 'employees-real-normal', ?string $barrier = null): array
    {
        $boundary = 'kids-employee-race-fixture';
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        $bytes = AvatarFixtures::image('png', $size, $size);
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"synthetic.png\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";
        $options = $this->employeeMode($mode, $barrier);
        $options['headers']['Content-Type'] = 'multipart/form-data; boundary='.$boundary;
        $options['raw'] = $body;

        return $options;
    }

    private function pair(): array
    {
        $founder = $this->user('Employees.Race.Founder');
        $a = $this->browser($this->server());
        $b = $this->browser($this->server());
        $this->assertSame(200, $a->login($founder->username)->status);
        $this->assertSame(200, $b->login($founder->username)->status);

        return [$a, $b];
    }
}

<?php

namespace Tests\Feature;

use App\Services\Images\ImageFormat;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AvatarFixtures;

class EmployeeApiHttpTest extends AuthenticationHttpTestCase
{
    private const PASSWORD = 'synthetic-employee-account-password';

    public function test_actual_cutover_retires_users_and_gates_founder_and_employee_routes(): void
    {
        $founder = $this->user('Employees.Api.Founder');
        $other = $this->user('Employees.Api.Other');
        $reception = $this->user('Employees.Api.Reception', 'reception');
        $server = $this->server();
        $admin = $this->browser($server);
        $manager = $this->browser($server);
        $staff = $this->browser($server);
        $this->assertSame(200, $admin->login($founder->username)->status);
        $this->assertSame(200, $manager->login($other->username)->status);
        $this->assertSame(200, $staff->login($reception->username)->status);
        $this->assertFalse($admin->historicalUsersRoutes);
        foreach ([['GET', '/users'], ['POST', '/users'], ['DELETE', '/users/'.$other->id]] as [$method, $path]) {
            $response = $this->send($admin, $method, $path);
            $this->assertContains($response->status, [404, 405]);
            $this->assertFalse($response->json()['success']);
        }
        $fields = [
            'name' => $founder->name, 'username' => $founder->username, 'email' => $founder->email,
            'phone' => $founder->phone, 'roleId' => Role::findByName('manager', 'web')->id, 'isActive' => true,
        ];
        $this->assertSame(200, $this->send($admin, 'GET', '/users/1')->status);
        $this->assertSame(200, $this->send($admin, 'PUT', '/users/1', $fields)->status);
        $this->assertSame(404, $this->send($admin, 'GET', '/users/1/avatar')->status);
        $this->assertSame(404, $this->send($admin, 'GET', '/users/'.$other->id)->status);
        $this->assertSame(404, $this->send($manager, 'GET', '/users/1')->status);
        $this->assertSame(404, $this->send($manager, 'PUT', '/users/1', $fields)->status);
        $this->assertSame(403, $this->send($staff, 'GET', '/users/1')->status);
        $this->assertSame(403, $this->send($staff, 'GET', '/jobs')->status);
        $this->assertSame(200, $this->send($admin, 'GET', '/jobs')->status);

        // Deliberate missing-marker fixture only; production never removes it.
        DB::table('identity_feature_provisions')->where('feature_key', 'employees.core.v1')->delete();
        foreach ([
            ['GET', '/jobs', null], ['POST', '/jobs', ['name' => 'Blocked']],
            ['GET', '/employees', null], ['GET', '/selects?selects=jobs', null],
            ['GET', '/users/1', null], ['PUT', '/users/1', $fields],
            ['POST', '/roles', ['name' => 'Blocked role', 'permissions' => []]],
        ] as [$method, $path, $body]) {
            $this->conflict($this->send($admin, $method, $path, $body), 'IDENTITY_SEED_REQUIRED');
        }
        $this->assertSame(403, $this->send($staff, 'GET', '/jobs')->status);
        $this->assertSame(200, $admin->me()->status);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(3, User::count());
    }

    public function test_actual_account_actions_and_exact_permission_conditional_resources(): void
    {
        $founder = $this->user('Employees.Account.Founder');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $this->assertSame([], $this->data($this->send($browser, 'POST', '/jobs', ['name' => 'Fixture coach']), 201));
        $job = (int) DB::table('jobs')->value('id');
        $role = Role::findByName('reception', 'web');
        $fields = ['name' => 'Fixture employee', 'jobId' => $job, 'attendanceType' => 1, 'phone' => '01000000001', 'address' => 'Synthetic address', 'notes' => 'Synthetic notes'];
        $created = $this->data($this->send($browser, 'POST', '/employees', $fields), 201);
        $id = $created['id'];
        $this->assertSame(['id'], array_keys($created));
        $path = '/employees/'.$id;
        $base = ['id' => $id, 'name' => $fields['name'], 'phone' => $fields['phone'], 'job' => ['id' => $job, 'name' => 'Fixture coach'], 'attendanceType' => 1, 'photo' => null, 'isActive' => 1];
        $detail = $base + ['address' => $fields['address'], 'notes' => $fields['notes'], 'hireDate' => null];
        $this->assertSame($detail + ['account' => null], $this->data($this->send($browser, 'GET', $path)));
        $account = ['username' => 'Employees.Linked.Account', 'email' => 'fixture-employee@example.test', 'roleId' => $role->id, 'password' => self::PASSWORD, 'passwordConfirmation' => self::PASSWORD];
        $failed = $this->send($browser, 'POST', $path.'/account', $account, 'employees-real-account-rollback');
        $this->assertSame(500, $failed->status);
        $this->assertSame('rolled_back', $failed->header('X-Test-Employees-Outcome'));
        $this->assertSame(1, User::count());
        $this->assertNull(DB::table('employees')->where('id', $id)->value('user_id'));
        $this->assertSame([], $this->data($this->send($browser, 'POST', $path.'/account', $account), 201));
        $user = User::query()->where('username', $account['username'])->sole();
        $this->assertSame($user->id, (int) DB::table('employees')->where('id', $id)->value('user_id'));
        $this->assertSame($fields['name'], $user->name);
        $this->assertNull($user->phone);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertSame('argon2id', password_get_info($user->password)['algoName']);
        $this->conflict($this->send($browser, 'POST', $path.'/account', $account), 'EMPLOYEE_ACCOUNT_ALREADY_EXISTS');
        $projection = ['userId' => $user->id, 'username' => $account['username'], 'email' => $account['email'], 'role' => ['id' => $role->id, 'name' => 'reception'], 'isActive' => true];
        $this->assertSame($detail + ['account' => $projection], $this->data($this->send($browser, 'GET', $path)));
        $this->assertSame([$base], $this->data($this->send($browser, 'GET', '/employees'))['items']);

        $staff = $this->browser($browser->server);
        $this->assertSame(200, $staff->login($account['username'], self::PASSWORD)->status);
        $role->givePermissionTo('employees.employees.show');
        $this->assertSame($detail, $this->data($this->send($staff, 'GET', $path)));
        $update = ['username' => $account['username'], 'email' => null, 'roleId' => $role->id, 'isActive' => true];
        $this->assertSame(403, $this->send($staff, 'PUT', $path.'/account', $update)->status);
        $role->givePermissionTo('identity.users.update');
        $this->assertSame([], $this->data($this->send($staff, 'PUT', $path.'/account', $update)));
        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertSame(403, $this->send($staff, 'PUT', $path.'/account', $update + ['password' => 'synthetic-new-password', 'passwordConfirmation' => 'synthetic-new-password'])->status);
        $this->assertSame($detail, $this->data($this->send($staff, 'GET', $path)));
        $role->givePermissionTo('identity.users.view');
        $this->assertSame($detail + ['account' => array_replace($projection, ['email' => null])], $this->data($this->send($staff, 'GET', $path)));

        $generation = $user->fresh()->auth_version;
        $this->assertSame([], $this->data($this->send($browser, 'PUT', $path, $fields + ['isActive' => 0])));
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame($generation + 1, $user->fresh()->auth_version);
        $this->assertSame(401, $staff->me()->status);
        $this->conflict($this->send($browser, 'PUT', $path.'/account', $update), 'EMPLOYEE_INACTIVE');
        $this->assertSame([], $this->data($this->send($browser, 'PUT', $path, $fields + ['isActive' => 1])));
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame([], $this->data($this->send($browser, 'PUT', $path.'/account', $update)));
        $this->assertTrue($user->fresh()->is_active);
        $this->assertSame($user->password, $user->fresh()->password);
        $this->conflict($this->send($browser, 'DELETE', $path), 'EMPLOYEE_REFERENCED');

        $inactive = $this->data($this->send($browser, 'POST', '/employees', ['name' => 'Inactive fixture', 'jobId' => $job, 'attendanceType' => 2]), 201)['id'];
        $this->assertSame([], $this->data($this->send($browser, 'PUT', '/employees/'.$inactive, ['name' => 'Inactive fixture', 'jobId' => $job, 'attendanceType' => 2, 'isActive' => 0])));
        $this->conflict($this->send($browser, 'POST', '/employees/'.$inactive.'/account', array_replace($account, ['username' => 'Employees.Inactive.Account'])), 'EMPLOYEE_INACTIVE');
        $this->assertSame(2, User::count());
    }

    public function test_actual_lists_literal_filters_pagination_and_projected_job_fields(): void
    {
        $founder = $this->user('Employees.Read.Founder');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Literal % job']);
        $other = (int) DB::table('jobs')->insertGetId(['name' => 'Literal other job']);
        $inactive = (int) DB::table('jobs')->insertGetId(['name' => 'Inactive job', 'is_active' => 0]);
        $ids = [];
        foreach ([
            ['A% person', '01000000001', $job, 1, 1], ['A_ person', '01000000002', $job, 2, 1],
            ['A! person', '01000000003', $job, 1, 0], ['A, B', '01000000004', $job, 1, 1],
            ['Same', '01000000005', $job, 1, 1], ['Same', '01000000006', $other, 1, 1],
        ] as [$name, $phone, $jobId, $attendance, $active]) {
            $ids[] = (int) DB::table('employees')->insertGetId(['name' => $name, 'phone' => $phone, 'job_id' => $jobId, 'attendance_type' => $attendance, 'is_active' => $active]);
        }
        $this->assertSame(['id' => $job, 'name' => 'Literal % job', 'isActive' => 1], $this->data($this->send($browser, 'GET', '/jobs/'.$job)));
        $this->assertSame(['id' => $inactive, 'name' => 'Inactive job', 'isActive' => 0], $this->data($this->send($browser, 'GET', '/jobs/'.$inactive)));
        $this->assertSame([$job], array_column($this->list($browser, '/jobs', ['filter' => ['search' => '%']])['items'], 'id'));
        $this->assertSame([$inactive], array_column($this->list($browser, '/jobs', ['filter' => ['isActive' => 0]])['items'], 'id'));
        $page = $this->list($browser, '/employees', ['perPage' => 2]);
        $this->assertSame([$ids[5], $ids[4]], array_column($page['items'], 'id'));
        $this->assertSame(['total' => 6, 'currentPage' => 1, 'perPage' => 2, 'lastPage' => 3], $page['pagination']);
        $this->assertSame(['id', 'name', 'phone', 'job', 'attendanceType', 'photo', 'isActive'], array_keys($page['items'][0]));
        foreach (['%' => 0, '_' => 1, '!' => 2, 'A, B' => 3] as $search => $index) {
            $this->assertSame([$ids[$index]], array_column($this->list($browser, '/employees', ['filter' => ['search' => $search]])['items'], 'id'));
        }
        $this->assertSame([$ids[4], $ids[5]], array_column($this->list($browser, '/employees', ['filter' => ['search' => 'Same'], 'sort' => '-name'])['items'], 'id'));
        $this->assertSame([$ids[1]], array_column($this->list($browser, '/employees', ['filter' => ['search' => '0100000000', 'jobId' => $job, 'attendanceType' => 2, 'isActive' => 1]])['items'], 'id'));
        $this->assertSame(100, $this->list($browser, '/employees', ['perPage' => 1000])['pagination']['perPage']);
        $this->assertSame([], $this->list($browser, '/employees', ['page' => PHP_INT_MAX])['items']);
        foreach (['sort=password', 'filter%5BuserId%5D=1', 'filter%5BisActive%5D=true', 'page=0', 'perPage=0'] as $query) {
            $this->assertSame(422, $this->send($browser, 'GET', '/employees?'.$query)->status);
        }
    }

    public function test_actual_selects_full_options_exact_order_and_all_or_nothing_authority(): void
    {
        $founder = $this->user('Employees.Select.Founder');
        $staffUser = $this->user('Employees.Select.Staff', 'reception');
        $server = $this->server();
        $admin = $this->browser($server);
        $staff = $this->browser($server);
        $this->assertSame(200, $admin->login($founder->username)->status);
        $this->assertSame(200, $staff->login($staffUser->username)->status);
        $expected = [];
        for ($i = 104; $i >= 0; $i--) {
            $name = sprintf('Fixture job %03d', $i);
            $id = DB::table('jobs')->insertGetId(['name' => $name]);
            $expected[] = ['value' => $id, 'label' => $name];
        }
        $expected = array_reverse($expected);
        DB::table('jobs')->insert(['name' => 'Inactive fixture', 'is_active' => 0]);
        $keys = 'jobs,attendanceTypes,employeeStatuses,jobStatuses,roles';
        $response = $this->send($admin, 'GET', '/selects?selects='.$keys);
        $data = $this->data($response);
        $this->assertSame(explode(',', $keys), array_column($data, 'label'));
        $this->assertSame($expected, $data[0]['options']);
        $this->assertSame([['value' => 1, 'label' => 'شيفت'], ['value' => 2, 'label' => 'حصص']], $data[1]['options']);
        $statuses = [['value' => 0, 'label' => 'غير نشط'], ['value' => 1, 'label' => 'نشط']];
        $this->assertSame($statuses, $data[2]['options']);
        $this->assertSame($statuses, $data[3]['options']);
        $this->assertNotEmpty($data[4]['options']);
        $this->assertSame('2', $response->header('X-Test-Select-Reads'));
        $role = Role::findByName('reception', 'web');
        $role->givePermissionTo('employees.employees.show');
        $this->assertSame([$data[1], $data[2]], $this->data($this->send($staff, 'GET', '/selects?selects=attendanceTypes,employeeStatuses')));
        $denied = $this->send($staff, 'GET', '/selects?selects=attendanceTypes,jobs');
        $this->assertSame(403, $denied->status);
        $this->assertSame('0', $denied->header('X-Test-Select-Reads'));
        $role->givePermissionTo('employees.employees.index');
        $this->assertSame([$data[0]], $this->data($this->send($staff, 'GET', '/selects?selects=jobs')));
        $denied = $this->send($staff, 'GET', '/selects?selects=jobs,roles');
        $this->assertSame(403, $denied->status);
        $this->assertSame('0', $denied->header('X-Test-Select-Reads'));
        foreach (['jobs,jobs', 'jobs,unknown', $keys.',permissions'] as $invalid) {
            $this->assertSame(422, $this->send($admin, 'GET', '/selects?selects='.$invalid)->status);
        }
        DB::table('jobs')->update(['is_active' => 0]);
        $this->assertSame([['label' => 'jobs', 'options' => []]], $this->data($this->send($admin, 'GET', '/selects?selects=jobs')));
    }

    public function test_actual_multipart_photo_url_and_remove_without_photo_route(): void
    {
        $founder = $this->user('Employees.Photo.Founder');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Photo fixture']);
        $fields = ['name' => 'Photo employee', 'jobId' => $job, 'attendanceType' => 1];
        $boundary = 'kids-employee-target-photo';
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        $bytes = AvatarFixtures::image('png', 900, 450);
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"fixture.png\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";
        $response = $browser->request('POST', '/api/v1/employees', options: ['raw' => $body, 'headers' => [
            'Content-Type' => 'multipart/form-data; boundary='.$boundary, 'X-Identity-Test-Mode' => 'employees-real-normal',
        ]]);
        $id = $this->data($response, 201)['id'];
        $key = DB::table('employees')->where('id', $id)->value('photo_path');
        $this->assertTrue(ImageFormat::validKey($key));
        $file = $this->barrierDir.'/employee-storage/app/public/employees/'.$key;
        $this->assertFileExists($file);
        $this->assertSame([512, 256], array_slice(getimagesize($file), 0, 2));
        $path = '/employees/'.$id;
        $detail = $this->data($this->send($browser, 'GET', $path, mode: 'employees-real-normal'));
        $this->assertSame(rtrim($browser->server->origin, '/').'/storage/employees/'.$key, $detail['photo']);
        $this->assertSame(404, $this->send($browser, 'GET', $path.'/photo')->status);
        $this->assertSame([], $this->data($this->send($browser, 'PUT', $path, $fields + ['isActive' => 1, 'removePhoto' => true], 'employees-real-normal')));
        $this->assertFileDoesNotExist($file);
        $this->assertNull($this->data($this->send($browser, 'GET', $path))['photo']);
    }

    public function test_actual_linked_credentials_reset_role_retention_and_profile_password(): void
    {
        $founder = $this->user('Employees.Credential.Founder');
        $admin = $this->browser($this->server());
        $this->assertSame(200, $admin->login($founder->username)->status);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Credential fixture']);
        $role = Role::create(['name' => 'credential-fixture', 'guard_name' => 'web', 'is_active' => true]);
        $id = $this->data($this->send($admin, 'POST', '/employees', ['name' => 'Credential employee', 'jobId' => $job, 'attendanceType' => 1]), 201)['id'];
        $path = '/employees/'.$id.'/account';
        $base = ['username' => 'Employees.Credential.Linked', 'email' => 'credential@example.test', 'roleId' => $role->id];
        $this->assertSame([], $this->data($this->send($admin, 'POST', $path, $base + ['password' => self::PASSWORD, 'passwordConfirmation' => self::PASSWORD]), 201));
        $user = User::where('username', $base['username'])->sole();
        $first = $this->browser($admin->server);
        $second = $this->browser($admin->server);
        $this->assertSame(200, $first->login($user->username, self::PASSWORD)->status);
        $this->assertSame(200, $second->login($user->username, self::PASSWORD)->status);
        $generation = $user->auth_version;
        $update = $base + ['isActive' => true];
        foreach ([null, ''] as $password) {
            $this->assertSame([], $this->data($this->send($admin, 'PUT', $path, $update + ['password' => $password])));
            $this->assertSame($user->password, $user->fresh()->password);
            $this->assertSame($generation, $user->fresh()->auth_version);
        }
        $new = 'synthetic-employee-reset-password';
        $this->assertSame([], $this->data($this->send($admin, 'PUT', $path, $update + ['password' => $new, 'passwordConfirmation' => $new])));
        $this->assertTrue(Hash::check($new, $user->fresh()->password));
        $this->assertSame($generation + 1, $user->fresh()->auth_version);
        $this->assertSame(0, DB::table('sessions')->where('auth_user_id', $user->id)->count());
        $this->assertSame(401, $first->me()->status);
        $this->assertSame(401, $second->me()->status);
        $this->assertSame(204, $first->handshake()->status);
        $this->assertSame(200, $first->login($user->username, $new)->status);
        $profile = 'synthetic-employee-profile-password';
        $this->assertSame(200, $first->request('PUT', '/api/v1/profile/password', ['currentPassword' => $new, 'password' => $profile, 'passwordConfirmation' => $profile])->status);
        $this->assertTrue(Hash::check($profile, $user->fresh()->password));
        $this->assertSame($generation + 2, $user->fresh()->auth_version);
        $this->assertSame(401, $first->me()->status);

        $disabled = Role::create(['name' => 'credential-disabled', 'guard_name' => 'web', 'is_active' => false]);
        $this->assertSame(422, $this->send($admin, 'PUT', $path, array_replace($update, ['roleId' => $disabled->id]))->status);
        $role->update(['is_active' => false]);
        $this->assertSame([], $this->data($this->send($admin, 'PUT', $path, array_replace($update, ['email' => null]))));
        $this->assertSame([], $this->data($this->send($admin, 'PUT', $path, array_replace($update, ['isActive' => false]))));
        $this->assertSame(422, $this->send($admin, 'PUT', $path, $update)->status);
        $this->assertSame(1, DB::table('employees')->where('id', $id)->value('is_active'));
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame($generation + 3, $user->fresh()->auth_version);
        $this->assertSame($role->id, $user->fresh()->roles()->sole()->id);
    }

    public function test_actual_account_role_projection_never_picks_arbitrary_membership_and_update_refuses_anomaly(): void
    {
        $founder = $this->user('Employees.Anomaly.Founder');
        $staff = $this->user('Employees.Anomaly.Staff', 'reception');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Role anomaly fixture']);
        $id = DB::table('employees')->insertGetId(['name' => $staff->name, 'job_id' => $job, 'attendance_type' => 1, 'user_id' => $staff->id]);
        $path = '/employees/'.$id;
        $role = Role::findByName('reception', 'web');
        $extra = Role::create(['name' => 'extra-role-fixture', 'guard_name' => 'web', 'is_active' => true]);
        $update = ['username' => $staff->username, 'email' => $staff->email, 'roleId' => $role->id, 'isActive' => true];
        // The existing Identity unique index must prevent a second membership.
        try {
            $staff->assignRole($extra);
            $this->fail('Multiple role memberships must be rejected by MySQL.');
        } catch (UniqueConstraintViolationException $failure) {
            $this->assertSame(1062, (int) $failure->errorInfo[1]);
        }
        $this->assertSame(1, $staff->fresh()->roles()->count());
        $this->assertSame($role->id, $this->data($this->send($browser, 'GET', $path))['account']['role']['id']);
        // A wrong-guard historical row is possible without removing the index.
        $wrong = Role::create(['name' => 'employee-other-guard', 'guard_name' => 'other']);
        DB::table('model_has_roles')->where('model_id', $staff->id)->where('model_type', $staff->getMorphClass())->update(['role_id' => $wrong->id]);
        $this->assertNull($this->data($this->send($browser, 'GET', $path))['account']['role']);
        $before = $staff->fresh()->getRawOriginal();
        $this->conflict($this->send($browser, 'PUT', $path.'/account', $update), 'IDENTITY_USER_ROLE_ANOMALY');
        $this->assertSame($before, $staff->fresh()->getRawOriginal());
        $this->assertSame($wrong->id, DB::table('model_has_roles')->where('model_id', $staff->id)->where('model_type', $staff->getMorphClass())->value('role_id'));
        DB::table('model_has_roles')->where('model_id', $staff->id)->where('model_type', $staff->getMorphClass())->delete();
        $this->assertNull($this->data($this->send($browser, 'GET', $path))['account']['role']);
        $this->assertSame($staff->id, DB::table('employees')->where('id', $id)->value('user_id'));
    }

    public function test_actual_job_employee_and_account_responses_use_exact_arabic_contract(): void
    {
        $founder = $this->user('Employees.Contract.Founder');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($founder->username)->status);
        $success = function (AuthenticationHttpResponse $response, int $status, string $message, array $data = []): void {
            $this->assertSame($status, $response->status);
            $this->assertSame(['success' => true, 'message' => $message, 'data' => $data], $response->json());
        };
        $failure = function (AuthenticationHttpResponse $response, int $status, string $message, array $errors = []): void {
            $this->assertSame($status, $response->status);
            $this->assertSame(['success' => false, 'message' => $message, 'errors' => $errors], $response->json());
        };
        $validation = 'البيانات المدخلة غير صحيحة.';
        $jobName = 'وظيفة تجريبية';
        $success($this->send($browser, 'POST', '/jobs', ['name' => '  '.$jobName.'  ']), 201, 'تم إضافة الوظيفة بنجاح.');
        $job = (int) DB::table('jobs')->value('id');
        $jobPath = '/jobs/'.$job;
        $success($this->send($browser, 'GET', $jobPath), 200, '', ['id' => $job, 'name' => $jobName, 'isActive' => 1]);
        $failure($this->send($browser, 'POST', '/jobs', ['name' => $jobName]), 422, $validation, ['name' => [$validation]]);
        $success($this->send($browser, 'PUT', $jobPath, ['name' => $jobName, 'isActive' => 0]), 200, 'تم تعديل الوظيفة بنجاح.');
        $fields = ['name' => 'موظف تجريبي', 'jobId' => $job, 'attendanceType' => 1, 'phone' => '01000000001'];
        $failure($this->send($browser, 'POST', '/employees', $fields), 422, $validation, ['jobId' => [$validation]]);
        $success($this->send($browser, 'PUT', $jobPath, ['name' => $jobName, 'isActive' => 1]), 200, 'تم تعديل الوظيفة بنجاح.');
        $created = $this->send($browser, 'POST', '/employees', $fields);
        $id = (int) DB::table('employees')->value('id');
        $success($created, 201, 'تم إضافة الموظف بنجاح.', ['id' => $id]);
        $this->assertSame(1, User::count());
        $path = '/employees/'.$id;
        $item = ['id' => $id, 'name' => $fields['name'], 'phone' => $fields['phone'], 'job' => ['id' => $job, 'name' => $jobName], 'attendanceType' => 1, 'photo' => null, 'isActive' => 1];
        $success($this->send($browser, 'GET', $path), 200, '', $item + ['address' => null, 'notes' => null, 'hireDate' => null, 'account' => null]);
        $success($this->send($browser, 'GET', '/employees'), 200, '', [
            'items' => [$item],
            'pagination' => ['total' => 1, 'currentPage' => 1, 'perPage' => 15, 'lastPage' => 1],
        ]);
        $failure($this->send($browser, 'POST', '/employees', $fields), 422, $validation, ['phone' => [$validation]]);
        $failure($this->send($browser, 'PUT', $path, $fields + ['isActive' => true]), 422, $validation, ['isActive' => [$validation]]);
        $success($this->send($browser, 'PUT', $path, $fields + ['isActive' => 0]), 200, 'تم تعديل الموظف بنجاح.');
        $jobConflict = 'لا يمكن تعطيل الوظيفة أو حذفها لوجود موظفين مرتبطين بها.';
        $failure($this->send($browser, 'PUT', $jobPath, ['name' => $jobName, 'isActive' => 0]), 409, $jobConflict, ['code' => 'JOB_REFERENCED']);
        $failure($this->send($browser, 'DELETE', $jobPath), 409, $jobConflict, ['code' => 'JOB_REFERENCED']);
        $role = Role::findByName('reception', 'web');
        $account = ['username' => 'Employees.Contract.Linked', 'email' => null, 'roleId' => $role->id, 'password' => self::PASSWORD, 'passwordConfirmation' => self::PASSWORD];
        $failure($this->send($browser, 'POST', $path.'/account', $account), 409, 'لا يمكن إنشاء أو تفعيل حساب دخول لموظف غير نشط.', ['code' => 'EMPLOYEE_INACTIVE']);
        $success($this->send($browser, 'PUT', $path, $fields + ['isActive' => 1]), 200, 'تم تعديل الموظف بنجاح.');
        $success($this->send($browser, 'POST', $path.'/account', $account), 201, 'تم إنشاء حساب الدخول بنجاح.');
        $failure($this->send($browser, 'POST', $path.'/account', $account), 409, 'يوجد حساب دخول مرتبط بهذا الموظف بالفعل.', ['code' => 'EMPLOYEE_ACCOUNT_ALREADY_EXISTS']);
        $success($this->send($browser, 'PUT', $path.'/account', ['username' => $account['username'], 'email' => null, 'roleId' => $role->id, 'isActive' => false]), 200, 'تم تعديل حساب الدخول بنجاح.');
        $failure($this->send($browser, 'DELETE', $path), 409, 'لا يمكن حذف الموظف لوجود حساب دخول مرتبط به.', ['code' => 'EMPLOYEE_REFERENCED']);
        $success($this->send($browser, 'POST', '/jobs', ['name' => 'وظيفة أخرى']), 201, 'تم إضافة الوظيفة بنجاح.');
        $unused = (int) DB::table('jobs')->where('name', 'وظيفة أخرى')->value('id');
        $created = $this->send($browser, 'POST', '/employees', ['name' => 'موظف بدون حساب', 'jobId' => $unused, 'attendanceType' => 2]);
        $unlinked = (int) DB::table('employees')->where('job_id', $unused)->value('id');
        $success($created, 201, 'تم إضافة الموظف بنجاح.', ['id' => $unlinked]);
        $success($this->send($browser, 'DELETE', '/employees/'.$unlinked), 200, 'تم حذف الموظف بنجاح.');
        $success($this->send($browser, 'DELETE', '/jobs/'.$unused), 200, 'تم حذف الوظيفة بنجاح.');
        $failure($this->send($browser, 'GET', '/employees/'.$unlinked), 404, 'السجل المطلوب غير موجود.');
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('employees')->count());
        $this->assertSame(2, User::count());
    }

    private function send(AuthenticationBrowser $browser, string $method, string $path, ?array $fields = null, ?string $mode = null): AuthenticationHttpResponse
    {
        return $browser->request($method, '/api/v1'.$path, $fields, $mode === null ? [] : ['headers' => ['X-Identity-Test-Mode' => $mode]]);
    }

    private function data(AuthenticationHttpResponse $response, int $status = 200): array
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertTrue($response->json()['success']);

        return $response->json()['data'];
    }

    private function conflict(AuthenticationHttpResponse $response, string $code): void
    {
        $this->assertSame(409, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($code, $response->json()['errors']['code']);
    }

    private function list(AuthenticationBrowser $browser, string $path, array $query): array
    {
        return $this->data($this->send($browser, 'GET', $path.'?'.http_build_query($query)));
    }
}

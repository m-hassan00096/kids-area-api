<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Modules\Employees\Support\EmployeeInput;
use Modules\Identity\Models\Role;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AvatarFixtures;

class EmployeeInputTest extends AuthenticationHttpTestCase
{
    public function test_native_job_and_employee_inputs_types_uniqueness_and_optional_replacement(): void
    {
        $manager = $this->user('Employee.Input.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $job = DB::table('jobs')->insertGetId(['name' => 'Fixture existing']);
        $inactive = DB::table('jobs')->insertGetId(['name' => 'Fixture inactive', 'is_active' => 0]);
        $employee = DB::table('employees')->insertGetId(['name' => 'Fixture existing', 'phone' => '01000000001', 'job_id' => $job, 'attendance_type' => 1]);
        $this->assertSame(['name' => 'وظيفة تجريبية', 'isActive' => 1], $this->sendEmployee($browser, 'POST', '/jobs', ['name' => '  وظيفة تجريبية  '])->json()['fields']);
        $this->invalid($this->sendEmployee($browser, 'POST', '/jobs', ['name' => 'fixture EXISTING']), 'name');
        $this->invalid($this->sendEmployee($browser, 'POST', '/jobs', ['name' => 'Fixture new', 'isActive' => 0]), 'request');
        $this->invalid($this->sendEmployee($browser, 'PUT', '/jobs/'.$job, ['name' => 'Fixture existing', 'isActive' => true]), 'isActive');
        $this->assertSame(200, $this->sendEmployee($browser, 'PUT', '/jobs/'.$job, ['name' => 'Fixture existing', 'isActive' => 1])->status);
        $base = ['name' => '  موظف تجريبي  ', 'jobId' => $job, 'attendanceType' => 1];
        $response = $this->sendEmployee($browser, 'POST', '/employees', $base + ['phone' => ' 01234567890 ', 'address' => ' ', 'notes' => null]);
        $this->assertSame(200, $response->status);
        $this->assertStringContainsString('private', $response->header('Cache-Control') ?? '');
        $this->assertStringContainsString('no-store', $response->header('Cache-Control') ?? '');
        $this->assertSame(['name' => 'موظف تجريبي', 'jobId' => $job, 'attendanceType' => 1, 'phone' => '01234567890', 'address' => null, 'notes' => null, 'isActive' => 1, 'removePhoto' => false], $response->json()['fields']);
        foreach ([
            ['jobId', (string) $job], ['jobId', 0], ['jobId', $inactive], ['attendanceType', '1'], ['attendanceType', true],
            ['attendanceType', 3], ['name', ' '], ['phone', 12345678901], ['phone', '01000000001'], ['phone', '٠١٢٣٤٥٦٧٨٩٠'],
            ['notes', str_repeat('ع', 2001)], ['address', str_repeat('x', 501)], ['photo', 'client-path.png'],
        ] as [$field, $value]) {
            $this->invalid($this->sendEmployee($browser, 'POST', '/employees', array_replace($base, [$field => $value])), $field);
        }
        foreach (['isActive', 'userId', 'account', 'password', 'photoPath', 'removePhoto'] as $field) {
            $this->invalid($this->sendEmployee($browser, 'POST', '/employees', $base + [$field => null]), 'request');
        }
        $response = $this->sendEmployee($browser, 'PUT', '/employees/'.$employee, $base + ['isActive' => 0, 'phone' => '01000000001', 'photo' => null]);
        $this->assertSame(200, $response->status);
        $this->assertSame(0, $response->json()['fields']['isActive']);
        $this->assertNull($response->json()['fields']['address']);
        $this->assertNull($response->json()['fields']['notes']);
        $this->assertFalse($response->json()['fields']['removePhoto']);
        $this->invalid($this->sendEmployee($browser, 'PUT', '/employees/'.$employee, $base), 'isActive');
        $this->assertSame(1, DB::table('employees')->count(), 'Input-only fixture must not execute a domain mutation.');
        $this->assertSame(2, DB::table('jobs')->count());
    }

    public function test_native_transport_origin_csrf_override_and_filter_scope(): void
    {
        $manager = $this->user('Employee.Transport.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $job = DB::table('jobs')->insertGetId(['name' => 'Fixture job']);
        $id = DB::table('employees')->insertGetId(['name' => 'Fixture person', 'job_id' => $job, 'attendance_type' => 1]);
        $base = ['name' => 'Fixture person', 'jobId' => $job, 'attendanceType' => 2, 'isActive' => 1];
        $this->assertSame(403, $this->sendEmployee($browser, 'PUT', '/employees/'.$id, $base, ['headers' => ['Origin' => 'https://other.example.test']])->status);
        $this->assertSame(419, $this->sendEmployee($browser, 'PUT', '/employees/'.$id, $base, ['csrf' => 'bad'])->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'POST', '/employees/'.$id, $base, ['headers' => ['X-HTTP-Method-Override' => 'PUT']])->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'POST', '/employees/'.$id.'?_method=PUT', $base)->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'POST', '/jobs/'.$job, options: $this->multipart(['_method' => 'PUT', 'name' => 'Fixture job', 'isActive' => '1']))->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'POST', '/employees/'.$id.'/account', options: $this->multipart(['_method' => 'PUT']))->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'POST', '/employees/'.PHP_INT_MAX.'0', options: $this->multipart(['_method' => 'PUT']))->status);
        $response = $this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart(['_method' => 'PUT', 'name' => ' Fixture employee ', 'jobId' => (string) $job, 'attendanceType' => '2', 'isActive' => '0', 'removePhoto' => 'true']));
        $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame($id, $response->json()['id']);
        $this->assertSame(0, $response->json()['fields']['isActive']);
        $this->assertTrue($response->json()['fields']['removePhoto']);
        $fields = ['_method' => 'PUT', 'name' => 'Fixture person', 'jobId' => (string) $job, 'attendanceType' => '2', 'isActive' => '1'];
        $image = AvatarFixtures::image('png');
        $photo = [['photo', 'synthetic.png', $image]];
        $response = $this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart($fields, $photo));
        $this->assertSame(200, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertSame(strlen($image), $response->json()['photoBytes']);
        $this->invalid($this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart($fields + ['removePhoto' => '1'], $photo)), 'photo');
        $this->invalid($this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart($fields + ['photo' => 'client-path'], $photo)), 'photo');
        $this->invalid($this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart($fields, [['photo[]', 'synthetic.png', $image]])), 'photo');
        $this->invalid($this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart($fields, [['unexpected', 'synthetic.png', $image]])), 'photo');
        $this->invalid($this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart($fields, [['photo', '', '']])), 'photo');
        $this->assertSame(422, $this->sendEmployee($browser, 'POST', '/employees/'.$id, options: $this->multipart($fields, [['photo', 'oversize.png', str_repeat('x', 2097153)]]))->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'PUT', '/employees/'.$id, options: $this->multipart($fields, $photo))->status);
        $this->assertSame(400, $this->sendEmployee($browser, 'PUT', '/employees/'.$id, options: ['raw' => '{"broken":'])->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'PUT', '/employees/'.$id, options: ['raw' => '[]'])->status);
        $this->assertSame(404, $this->sendEmployee($browser, 'GET', '/employees/0')->status);
        $this->assertSame(404, $this->sendEmployee($browser, 'GET', '/employees/'.PHP_INT_MAX.'0')->status);
        $response = $this->sendEmployee($browser, 'GET', '/employees?'.http_build_query(['filter' => ['search' => '  عينة ', 'jobId' => $job, 'attendanceType' => 2, 'isActive' => 0], 'sort' => 'name', 'page' => 2, 'perPage' => 101]));
        $this->assertSame(200, $response->status);
        $this->assertSame('عينة', $response->json()['search']);
        $this->assertSame($job, $response->json()['jobId']);
        $this->assertSame(2, $response->json()['attendanceType']);
        $this->assertSame(0, $response->json()['isActive']);
        $this->assertSame(100, $response->json()['perPage']);
        $this->assertSame(2, $response->json()['page']);
        foreach (['filter[attendanceType]=3', 'filter[phone]=123', 'include=account', 'sort=name,-id', 'page=0', 'perPage[]=1', 'filter[jobId]=01'] as $query) {
            $this->assertSame(422, $this->sendEmployee($browser, 'GET', '/employees?'.$query)->status, $query);
        }
        $this->assertSame(422, $this->sendEmployee($browser, 'GET', '/jobs?filter[jobId]=1')->status);
        $this->assertSame(422, $this->sendEmployee($browser, 'GET', '/employees/'.$id.'?filter[search]=x')->status);
        $this->assertSame(PHP_INT_MAX, EmployeeInput::positiveToken((string) PHP_INT_MAX));
    }

    public function test_account_input_combined_capabilities_exact_credentials_and_self_reset(): void
    {
        $manager = $this->user('Employee.Account.Manager');
        $target = $this->user('Exact.Target', 'reception', ['email' => 'Case@Example.test']);
        $job = DB::table('jobs')->insertGetId(['name' => 'Fixture job']);
        $linked = DB::table('employees')->insertGetId(['name' => $target->name, 'job_id' => $job, 'attendance_type' => 1, 'user_id' => $target->id]);
        $empty = DB::table('employees')->insertGetId(['name' => 'Fixture other', 'job_id' => $job, 'attendance_type' => 1]);
        $role = Role::findByName('reception', 'web');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($manager->username)->status);
        $create = ['username' => 'Exact.New', 'roleId' => $role->id, 'email' => '', 'password' => '        ', 'passwordConfirmation' => '        '];
        $response = $this->sendEmployee($browser, 'POST', '/employees/'.$empty.'/account', $create);
        $this->assertSame(200, $response->status);
        $this->assertTrue($response->json()['hasPassword']);
        $this->assertNull($response->json()['fields']['email']);
        $this->assertArrayNotHasKey('password', $response->json()['fields']);
        foreach ([
            ['username', ' Exact.New'], ['username', 'Exact.Target'], ['email', 'case@example.test'], ['email', ' a@example.test'],
            ['roleId', '1'], ['roleId', PHP_INT_MAX], ['password', 'short'], ['passwordConfirmation', 'mismatch'],
        ] as [$field, $value]) {
            $this->invalid($this->sendEmployee($browser, 'POST', '/employees/'.$empty.'/account', array_replace($create, [$field => $value])), $field);
        }
        foreach (['name', 'phone', 'avatar', 'userId', 'permissions', 'isActive'] as $field) {
            $this->invalid($this->sendEmployee($browser, 'POST', '/employees/'.$empty.'/account', $create + [$field => null]), 'request');
        }
        $this->assertSame(409, $this->sendEmployee($browser, 'POST', '/employees/'.$linked.'/account', $create)->status);
        $this->assertSame(404, $this->sendEmployee($browser, 'PUT', '/employees/'.$empty.'/account', ['username' => 'Exact.New', 'email' => null, 'roleId' => $role->id, 'isActive' => true])->status);
        $update = ['username' => $target->username, 'email' => $target->email, 'roleId' => $role->id, 'isActive' => true, 'password' => '', 'passwordConfirmation' => ''];
        $this->assertFalse($this->sendEmployee($browser, 'PUT', '/employees/'.$linked.'/account', $update)->json()['hasPassword']);
        $this->invalid($this->sendEmployee($browser, 'PUT', '/employees/'.$linked.'/account', array_replace($update, ['isActive' => 1])), 'isActive');
        $role->givePermissionTo('identity.users.update');
        $browser = $this->browser($browser->server);
        $this->assertSame(200, $browser->login($target->username)->status);
        $this->assertSame(403, $this->sendEmployee($browser, 'PUT', '/employees/'.$linked.'/account', $update)->status);
        $role->givePermissionTo('employees.employees.show');
        $this->assertSame(200, $this->sendEmployee($browser, 'PUT', '/employees/'.$linked.'/account', $update)->status);
        $this->assertSame(403, $this->sendEmployee($browser, 'PUT', '/employees/'.$linked.'/account', array_replace($update, ['password' => 'synthetic-new-password', 'passwordConfirmation' => 'synthetic-new-password']))->status);
        $this->assertSame(403, $this->sendEmployee($browser, 'POST', '/employees/'.$empty.'/account', $create)->status);
        $this->assertSame(403, $this->sendEmployee($browser, 'PUT', '/employees/999999/account', $update, ['headers' => ['Origin' => 'https://other.example.test']])->status);
        $this->assertSame(2, DB::table('users')->count());
    }

    private function sendEmployee(AuthenticationBrowser $browser, string $method, string $path, ?array $data = null, array $options = []): AuthenticationHttpResponse
    {
        $options['headers'] = ['X-Identity-Test-Mode' => 'employees-input'] + ($options['headers'] ?? []);

        return $browser->request($method, '/api/v1'.$path, $data, $options);
    }

    private function invalid(AuthenticationHttpResponse $response, string $field): void
    {
        $this->assertSame(422, $response->status, $field.' '.($response->header('X-Test-Exception-Class') ?? ''));
        $this->assertArrayHasKey($field, $response->json()['errors']);
    }

    private function multipart(array $fields, array $files = []): array
    {
        $boundary = 'employees-test-'.bin2hex(random_bytes(12));
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "--".$boundary."\r\nContent-Disposition: form-data; name=\"".$name."\"\r\n\r\n".$value."\r\n";
        }

        foreach ($files as [$name, $filename, $bytes]) {
            $body .= "--".$boundary."\r\nContent-Disposition: form-data; name=\"".$name."\"; filename=\"".$filename."\"\r\nContent-Type: image/png\r\n\r\n".$bytes."\r\n";
        }

        return ['raw' => $body.'--'.$boundary."--\r\n", 'headers' => ['Content-Type' => 'multipart/form-data; boundary='.$boundary]];
    }
}

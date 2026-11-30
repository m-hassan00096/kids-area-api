<?php

namespace Tests\Feature;

use App\Services\Images\ImageFormat;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Role;
use Tests\Support\AuthenticationBrowser;
use Tests\Support\AuthenticationHttpResponse;
use Tests\Support\AvatarFixtures;

class EmployeeActionsTest extends AuthenticationHttpTestCase
{
    public function test_actual_job_and_employee_actions_enforce_reference_state_and_unique_inputs(): void
    {
        $actor = $this->user('Employee.Actions.Manager');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $this->success($this->send($browser, 'POST', '/jobs', ['name' => '  Fixture Job  ']), 201);
        $job = DB::table('jobs')->sole();
        $this->assertSame('Fixture Job', $job->name);
        $this->assertSame(1, (int) $job->is_active);
        $this->assertSame(422, $this->send($browser, 'POST', '/jobs', ['name' => 'fixture JOB'])->status);
        $duplicate = $this->send($browser, 'POST', '/jobs', ['name' => 'Competing job'], 'duplicate-job');
        $this->assertSame(422, $duplicate->status);
        $this->assertArrayHasKey('name', $duplicate->json()['errors']);
        $this->assertSame('rolled_back', $duplicate->header('X-Test-Employees-Outcome'));
        $this->assertSame(2, DB::table('jobs')->count());
        $other = DB::table('jobs')->where('name', 'Competing job')->value('id');
        $path = '/jobs/'.$job->id;
        $this->success($this->send($browser, 'PUT', $path, ['name' => 'Renamed job', 'isActive' => 0]));
        $this->assertSame(422, $this->send($browser, 'POST', '/employees', $this->fields((int) $job->id))->status);
        $this->assertSame(422, $this->send($browser, 'POST', '/employees', $this->fields(PHP_INT_MAX))->status);
        $this->success($this->send($browser, 'PUT', $path, ['name' => 'Renamed job', 'isActive' => 1]));
        $drift = $this->send($browser, 'POST', '/employees', $this->fields((int) $other), 'inactive-job');
        $this->assertSame(422, $drift->status);
        $this->assertSame('rolled_back', $drift->header('X-Test-Employees-Outcome'));
        $this->assertSame(0, DB::table('employees')->count());
        $base = $this->fields((int) $job->id) + ['phone' => '01000000001', 'address' => 'Address', 'notes' => 'Notes'];
        $response = $this->send($browser, 'POST', '/employees', $base);
        $this->assertSame(201, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $id = $response->json()['data']['id'];
        $this->success($response, 201, ['id' => $id]);
        $employee = DB::table('employees')->where('id', $id)->first();
        $this->assertSame(1, (int) $employee->is_active);
        $this->assertNull($employee->user_id);
        $this->assertNull($employee->photo_path);
        $this->assertSame('01000000001', $employee->phone);
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(422, $this->send($browser, 'POST', '/employees', $base)->status);
        $duplicate = $this->send($browser, 'POST', '/employees', array_replace($base, ['phone' => '01000000002']), 'duplicate-phone');
        $this->assertSame(422, $duplicate->status);
        $this->assertArrayHasKey('phone', $duplicate->json()['errors']);
        $this->assertSame('rolled_back', $duplicate->header('X-Test-Employees-Outcome'));
        $competing = DB::table('employees')->where('phone', '01000000002')->value('id');
        $this->success($this->send($browser, 'DELETE', '/employees/'.$competing));
        $ep = '/employees/'.$id;
        $this->success($this->send($browser, 'PUT', $ep, $this->fields((int) $job->id) + ['isActive' => 0]));
        $updated = DB::table('employees')->where('id', $id)->first();
        $this->assertSame(0, (int) $updated->is_active);
        $this->assertNull($updated->phone);
        $this->assertNull($updated->address);
        $this->assertNull($updated->notes);
        $this->conflict($this->send($browser, 'PUT', $path, ['name' => 'Forbidden rename', 'isActive' => 0]), 'JOB_REFERENCED');
        $this->assertSame('Renamed job', DB::table('jobs')->where('id', $job->id)->value('name'));
        $this->assertSame(1, (int) DB::table('jobs')->where('id', $job->id)->value('is_active'));
        $this->conflict($this->send($browser, 'DELETE', $path), 'JOB_REFERENCED');
        $this->success($this->send($browser, 'DELETE', $ep));
        $this->success($this->send($browser, 'DELETE', $path));
        $this->success($this->send($browser, 'DELETE', '/jobs/'.$other));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('employees')->count());
        $this->assertSame(1, DB::table('users')->count());
        $this->assertSame(404, $this->send($browser, 'DELETE', $ep)->status);
    }

    public function test_actual_photo_actions_preserve_commit_rollback_unknown_and_cleanup_outcomes(): void
    {
        $actor = $this->user('Employee.Actions.Photo');
        $browser = $this->browser($this->server());
        $this->assertSame(200, $browser->login($actor->username)->status);
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Fixture photo job']);
        $fields = $this->fields($job);
        $png = AvatarFixtures::image('png', 900, 450);
        $this->assertSame(422, $this->multipart($browser, '/employees', $fields, 'invalid')->status);
        $this->assertSame(500, $this->multipart($browser, '/employees', $fields, $png, 'stage-failure')->status);
        $this->assertSame([], $this->photos());
        $rollback = $this->multipart($browser, '/employees', $fields, $png, 'rollback');
        $this->assertSame(500, $rollback->status);
        $this->assertSame('rolled_back', $rollback->header('X-Test-Employees-Outcome'));
        $this->assertSame([], $this->photos());
        $this->assertSame(0, DB::table('employees')->count());
        $response = $this->multipart($browser, '/employees', $fields, $png);
        $this->assertSame(201, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $id = $response->json()['data']['id'];
        $this->success($response, 201, ['id' => $id]);
        $old = $this->key($id);
        $this->assertTrue(ImageFormat::validKey($old));
        $this->assertSame([$old], $this->photos());
        $this->assertSame([512, 256], array_slice(getimagesize($this->photoPath($old)), 0, 2));
        $bytes = file_get_contents($this->photoPath($old));
        $path = '/employees/'.$id;
        $update = $fields + ['isActive' => 1];
        $this->success($this->send($browser, 'PUT', $path, $update + ['photo' => null]));
        $this->assertSame($old, $this->key($id));
        $multipart = $update + ['_method' => 'PUT'];
        $this->assertSame(422, $this->multipart($browser, $path, $multipart + ['removePhoto' => 'true'], $png)->status);
        $response = $this->multipart($browser, $path, $multipart, AvatarFixtures::image('png', 64, 64), 'rollback');
        $this->assertSame(500, $response->status);
        $this->assertSame('rolled_back', $response->header('X-Test-Employees-Outcome'));
        $this->assertSame($old, $this->key($id));
        $this->assertSame([$old], $this->photos());
        $this->assertSame($bytes, file_get_contents($this->photoPath($old)));

        $response = $this->multipart($browser, $path, $multipart, AvatarFixtures::image('png', 32, 32), 'ack');
        $this->assertSame(503, $response->status);
        $this->assertSame('unknown', $response->header('X-Test-Employees-Outcome'));
        $current = $this->key($id);
        $this->assertNotSame($old, $current);
        $this->assertEqualsCanonicalizing([$old, $current], $this->photos());
        $this->assertSame($bytes, file_get_contents($this->photoPath($old)));
        $this->success($this->send($browser, 'PUT', $path, $update + ['removePhoto' => true], 'cleanup-failure'));
        $this->assertNull($this->key($id));
        $this->assertEqualsCanonicalizing([$old, $current], $this->photos());

        $this->success($this->multipart($browser, $path, $multipart, $png));
        $latest = $this->key($id);
        $this->assertFileExists($this->photoPath($latest));
        $this->success($this->send($browser, 'PUT', $path, $update + ['removePhoto' => true]));
        $this->assertFileDoesNotExist($this->photoPath($latest));
        $this->success($this->multipart($browser, $path, $multipart, $png));
        $latest = $this->key($id);
        $failure = $this->send($browser, 'DELETE', $path, mode: 'rollback');
        $this->assertSame(500, $failure->status);
        $this->assertSame($latest, $this->key($id));
        $this->assertFileExists($this->photoPath($latest));
        $this->success($this->send($browser, 'DELETE', $path));
        $this->assertFileDoesNotExist($this->photoPath($latest));
        $this->assertEqualsCanonicalizing([$old, $current], $this->photos());
        $this->assertSame(0, DB::table('employees')->count());
    }

    public function test_actual_linked_employee_update_cascades_atomically_and_delete_never_unlinks(): void
    {
        $founder = $this->user('Employee.Actions.Founder');
        $staff = $this->user('Employee.Actions.Staff', 'reception');
        $manager = $this->browser($this->server());
        $staffBrowser = $this->browser($manager->server);
        $this->assertSame(200, $manager->login($founder->username)->status);
        $this->assertSame(200, $staffBrowser->login($staff->username)->status);
        $role = Role::findByName('reception', 'web');
        $role->givePermissionTo('employees.employees.update');
        $job = (int) DB::table('jobs')->insertGetId(['name' => 'Fixture job']);
        $otherJob = (int) DB::table('jobs')->insertGetId(['name' => 'Fixture other job']);
        $id = DB::table('employees')->insertGetId(['name' => $staff->name, 'user_id' => $staff->id, 'job_id' => $job, 'attendance_type' => 1]);
        $path = '/employees/'.$id;
        $generation = $staff->auth_version;
        $data = ['name' => 'Synthetic corrected name', 'jobId' => $otherJob, 'attendanceType' => 2, 'isActive' => 1];
        $this->success($this->send($staffBrowser, 'PUT', $path, $data));
        $this->assertSame($data['name'], $staff->fresh()->name);
        $this->assertSame($generation, $staff->fresh()->auth_version);
        $disable = array_replace($data, ['name' => 'Synthetic disabled name', 'isActive' => 0]);
        $response = $this->send($staffBrowser, 'PUT', $path, $disable);
        $this->assertSame(403, $response->status);
        $this->assertSame('rolled_back', $response->header('X-Test-Employees-Outcome'));
        $this->assertSame($data['name'], $staff->fresh()->name);
        $this->assertSame(1, (int) DB::table('employees')->where('id', $id)->value('is_active'));
        $response = $this->send($manager, 'PUT', $path, $disable, 'user-rollback');
        $this->assertSame(500, $response->status);
        $this->assertSame('rolled_back', $response->header('X-Test-Employees-Outcome'));
        $this->assertTrue($staff->fresh()->is_active);
        $this->assertSame($data['name'], $staff->fresh()->name);
        $this->assertSame($generation, $staff->fresh()->auth_version);
        $this->assertNotNull($this->binding($staffBrowser));

        $role->givePermissionTo('identity.users.update');
        $this->success($this->send($staffBrowser, 'PUT', $path, $disable));
        $this->assertFalse($staff->fresh()->is_active);
        $this->assertSame($generation + 1, $staff->fresh()->auth_version);
        $this->assertSame($disable['name'], $staff->fresh()->name);
        $this->assertSame(401, $staffBrowser->me()->status);
        $this->assertSame(0, DB::table('sessions')->where('auth_user_id', $staff->id)->count());
        $this->success($this->send($manager, 'PUT', $path, $data));
        $this->assertFalse($staff->fresh()->is_active);
        $this->assertSame($generation + 1, $staff->fresh()->auth_version);
        $this->conflict($this->send($manager, 'DELETE', $path), 'EMPLOYEE_REFERENCED');
        $this->assertSame($staff->id, (int) DB::table('employees')->where('id', $id)->value('user_id'));
        $this->assertSame(2, DB::table('users')->count());
        $this->assertSame(2, DB::table('jobs')->count());
    }

    private function fields(int $job): array
    {
        return ['name' => 'Synthetic employee', 'jobId' => $job, 'attendanceType' => 1];
    }

    private function send(AuthenticationBrowser $browser, string $method, string $path, ?array $data = null, string $mode = 'normal'): AuthenticationHttpResponse
    {
        return $browser->request($method, '/api/v1'.$path, $data, ['headers' => ['X-Identity-Test-Mode' => 'employees-action-'.$mode]]);
    }

    private function multipart(AuthenticationBrowser $browser, string $path, array $fields, string $bytes, string $mode = 'normal'): AuthenticationHttpResponse
    {
        $boundary = 'kids-employee-action-photo';
        $body = '';
        foreach ($fields as $key => $value) {
            $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$key}\"\r\n\r\n{$value}\r\n";
        }
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"photo\"; filename=\"fixture.png\"\r\nContent-Type: image/png\r\n\r\n{$bytes}\r\n--{$boundary}--\r\n";

        return $browser->request('POST', '/api/v1'.$path, options: ['raw' => $body, 'headers' => [
            'Content-Type' => 'multipart/form-data; boundary='.$boundary, 'X-Identity-Test-Mode' => 'employees-action-'.$mode,
        ]]);
    }

    private function success(AuthenticationHttpResponse $response, int $status = 200, array $data = []): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertTrue($response->json()['success']);
        $this->assertSame($data, $response->json()['data']);
        $this->assertSame('committed', $response->header('X-Test-Employees-Outcome'));
    }

    private function conflict(AuthenticationHttpResponse $response, string $code): void
    {
        $this->assertSame(409, $response->status);
        $this->assertSame($code, $response->json()['errors']['code']);
        $this->assertSame('rolled_back', $response->header('X-Test-Employees-Outcome'));
    }

    private function key(int $id): ?string
    {
        return DB::table('employees')->where('id', $id)->value('photo_path');
    }

    private function photoPath(string $key): string
    {
        return $this->barrierDir.'/employee-storage/app/public/employees/'.$key;
    }

    private function photos(): array
    {
        return array_map('basename', glob($this->photoPath('*')) ?: []);
    }
}

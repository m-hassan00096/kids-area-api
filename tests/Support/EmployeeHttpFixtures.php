<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\Role;

trait EmployeeHttpFixtures
{
    private function employeeJob(string $name = 'Fixture job'): int
    {
        return (int) DB::table('jobs')->insertGetId(['name' => $name]);
    }

    private function employeeRow(int $job, string $name = 'Fixture employee', ?int $user = null, int $active = 1): int
    {
        return (int) DB::table('employees')->insertGetId([
            'name' => $name, 'job_id' => $job, 'attendance_type' => 1, 'user_id' => $user, 'is_active' => $active,
        ]);
    }

    private function employeeFields(int $job, string $name = 'Fixture employee'): array
    {
        return ['name' => $name, 'jobId' => $job, 'attendanceType' => 1];
    }

    private function employeeAccount(string $username, bool $updating = false): array
    {
        $data = ['username' => $username, 'email' => null, 'roleId' => Role::findByName('reception', 'web')->id];
        if ($updating) {
            return $data + ['isActive' => true];
        }

        return $data + ['password' => 'synthetic-employee-account-password', 'passwordConfirmation' => 'synthetic-employee-account-password'];
    }

    private function employeeMode(string $mode, ?string $barrier = null): array
    {
        $headers = ['X-Identity-Test-Mode' => $mode, 'X-Identity-Test-Inspect' => '1'];
        if ($barrier !== null) {
            $headers['X-Identity-Test-Barrier'] = $barrier;
        }

        return ['headers' => $headers];
    }

    private function employeeCommitted(AuthenticationHttpResponse $response, int $status = 200): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertTrue($response->json()['success']);
        $this->assertSame('committed', $response->header('X-Test-Employees-Outcome'));
    }

    private function employeeRejected(AuthenticationHttpResponse $response, int $status, ?string $code = null): void
    {
        $this->assertSame($status, $response->status, $response->header('X-Test-Exception-Class') ?? '');
        $this->assertFalse($response->json()['success']);
        $this->assertSame('rolled_back', $response->header('X-Test-Employees-Outcome'));
        if ($code !== null) {
            $this->assertSame($code, $response->json()['errors']['code']);
        }
    }

    private function employeeSnapshot(): array
    {
        return [
            'jobs' => DB::table('jobs')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'employees' => DB::table('employees')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'users' => DB::table('users')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'roles' => DB::table('model_has_roles')->orderBy('model_id')->orderBy('role_id')->get()->map(fn ($row) => (array) $row)->all(),
        ];
    }
}

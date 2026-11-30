<?php

namespace Tests\Support;

use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Modules\Employees\Actions\CreateEmployeeAction;
use Modules\Employees\Actions\CreateJobAction;
use Modules\Employees\Actions\DeleteEmployeeAction;
use Modules\Employees\Actions\DeleteJobAction;
use Modules\Employees\Actions\UpdateEmployeeAction;
use Modules\Employees\Actions\UpdateJobAction;
use Modules\Employees\Http\Requests\StoreEmployeeRequest;
use Modules\Employees\Http\Requests\StoreJobRequest;
use Modules\Employees\Http\Requests\UpdateEmployeeRequest;
use Modules\Employees\Http\Requests\UpdateJobRequest;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\Photos\EmployeePhotoStorage;
use Modules\Identity\Models\User;
use RuntimeException;

final class EmployeeActionsProbe
{
    public function storeJob(StoreJobRequest $form): JsonResponse
    {
        $this->prepare($form->fields());
        app(CreateJobAction::class)->execute(request(), $form->fields());

        return ApiResponse::success([], ApiResponse::text('employees.job_created'), 201);
    }

    public function updateJob(UpdateJobRequest $form): JsonResponse
    {
        $this->prepare($form->fields());
        app(UpdateJobAction::class)->execute(request(), $form->fields());

        return ApiResponse::success([], ApiResponse::text('employees.job_updated'));
    }

    public function deleteJob(): JsonResponse
    {
        $this->prepare();
        app(DeleteJobAction::class)->execute(request());

        return ApiResponse::success([], ApiResponse::text('employees.job_deleted'));
    }

    public function storeEmployee(StoreEmployeeRequest $form): JsonResponse
    {
        $this->prepare($form->fields());
        $id = app(CreateEmployeeAction::class)->execute(request(), $form->fields(), $form->photo());

        return ApiResponse::success(['id' => $id], ApiResponse::text('employees.employee_created'), 201);
    }

    public function updateEmployee(UpdateEmployeeRequest $form): JsonResponse
    {
        $this->prepare($form->fields());
        app(UpdateEmployeeAction::class)->execute(request(), $form->fields(), $form->photo());

        return ApiResponse::success([], ApiResponse::text('employees.employee_updated'));
    }

    public function deleteEmployee(): JsonResponse
    {
        $this->prepare();
        app(DeleteEmployeeAction::class)->execute(request());

        return ApiResponse::success([], ApiResponse::text('employees.employee_deleted'));
    }

    private function prepare(array $fields = []): void
    {
        $mode = request()->headers->get('X-Identity-Test-Mode');
        if ($mode === 'employees-action-stage-failure') {
            config()->set('filesystems.disks.public.root', public_path());
        } elseif ($mode === 'employees-action-rollback') {
            Employee::saved(static fn () => throw new RuntimeException('Synthetic Employee save fault.'));
            Employee::deleted(static fn () => throw new RuntimeException('Synthetic Employee delete fault.'));
        } elseif ($mode === 'employees-action-user-rollback') {
            User::saved(static fn () => throw new RuntimeException('Synthetic linked User write fault.'));
        } elseif ($mode === 'employees-action-ack') {
            $connection = DB::connection();
            $connection->setPdo(new AuthenticationCommitFault($connection->getPdo(), $connection));
        } elseif ($mode === 'employees-action-cleanup-failure') {
            app()->instance(EmployeePhotoStorage::class, new class extends EmployeePhotoStorage
            {
                public function delete(string $key): void
                {
                    throw new RuntimeException('Synthetic Employee cleanup failure.');
                }
            });
        } elseif ($mode === 'employees-action-duplicate-job') {
            // Competing committed fixture appears after preliminary validation.
            DB::table('jobs')->insert(['name' => $fields['name']]);
        } elseif ($mode === 'employees-action-duplicate-phone') {
            DB::table('employees')->insert(['name' => 'Competing fixture', 'phone' => $fields['phone'], 'job_id' => $fields['jobId'], 'attendance_type' => 1]);
        } elseif ($mode === 'employees-action-inactive-job') {
            DB::table('jobs')->where('id', $fields['jobId'])->update(['is_active' => 0]);
        }
    }
}

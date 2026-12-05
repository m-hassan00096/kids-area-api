<?php

namespace Modules\Employees\Actions;

use App\Exceptions\BusinessException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Services\TrainerAssignmentGuard;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Services\Photos\EmployeePhotoLifecycle;
use RuntimeException;
use SensitiveParameter;

final readonly class DeleteEmployeeAction
{
    public function __construct(
        private EmployeeMutation $mutation,
        private EmployeePhotoLifecycle $photos,
        private TrainerAssignmentGuard $trainerAssignments,
    ) {}

    public function execute(#[SensitiveParameter] Request $request): void
    {
        $outcome = new EmployeeMutationOutcome;
        $old = null;
        try {
            $this->mutation->execute($request, 'employee.delete', null, function (EmployeeMutationContext $context) use (&$old): void {
                $employee = $context->employee;
                abort_unless($employee instanceof Employee, 404);
                if ($employee->user_id !== null) {
                    throw new BusinessException(__('employees.employee_referenced'), 409, 'EMPLOYEE_REFERENCED');
                }
                if ($context->contractSchema && DB::table('employment_contracts')->useWritePdo()
                    ->where('employee_id', $employee->id)->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
                    throw new BusinessException(__('employees.contract_employee_referenced'), 409, 'EMPLOYEE_REFERENCED');
                }
                $this->trainerAssignments->assertEmployeeDeletionLocked((int) $employee->id);
                $old = $employee->photo_path;
                if ($employee->delete() !== true) {
                    throw new RuntimeException('Unable to delete Employee.');
                }
            }, $outcome);
        } finally {
            $this->photos->finish(null, $old, $outcome->fileOutcome());
        }
    }
}

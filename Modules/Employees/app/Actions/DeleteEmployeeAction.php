<?php

namespace Modules\Employees\Actions;

use App\Exceptions\BusinessException;
use Illuminate\Http\Request;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Services\Photos\EmployeePhotoLifecycle;
use RuntimeException;
use SensitiveParameter;

final readonly class DeleteEmployeeAction
{
    public function __construct(private EmployeeMutation $mutation, private EmployeePhotoLifecycle $photos) {}

    public function execute(#[SensitiveParameter] Request $request): void
    {
        $outcome = new EmployeeMutationOutcome;
        $old = null;
        try {
            $this->mutation->execute($request, 'employee.delete', null, static function (EmployeeMutationContext $context) use (&$old): void {
                $employee = $context->employee;
                abort_unless($employee instanceof Employee, 404);
                if ($employee->user_id !== null) {
                    throw new BusinessException(__('employees.employee_referenced'), 409, 'EMPLOYEE_REFERENCED');
                }
                // No other owning Employee dependencies exist in V1.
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

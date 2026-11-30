<?php

namespace Modules\Employees\Actions;

use App\Exceptions\BusinessException;
use Illuminate\Http\Request;
use Modules\Employees\Enums\JobStatus;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Support\EmployeeInput;
use RuntimeException;
use SensitiveParameter;

final readonly class UpdateJobAction
{
    public function __construct(private EmployeeMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields): void
    {
        $this->mutation->assertAdmitted($request, 'job.update');
        $fields = EmployeeInput::canonicalJob($fields, true);
        $this->mutation->execute($request, 'job.update', null, static function (EmployeeMutationContext $context) use ($request, $fields): void {
            $job = $context->job($request->attributes->get('employees_target_id'));
            $status = JobStatus::from($fields['isActive']);
            if ($status === JobStatus::INACTIVE && $job->employees()->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
                throw new BusinessException(__('employees.job_referenced'), 409, 'JOB_REFERENCED');
            }
            $job->name = $fields['name'];
            $job->is_active = $status;
            if ($job->isDirty() && ! $job->save()) {
                throw new RuntimeException('Unable to update Job.');
            }
        }, new EmployeeMutationOutcome);
    }
}

<?php

namespace Modules\Employees\Actions;

use App\Exceptions\BusinessException;
use Illuminate\Http\Request;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use RuntimeException;
use SensitiveParameter;

final readonly class DeleteJobAction
{
    public function __construct(private EmployeeMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request): void
    {
        $this->mutation->execute($request, 'job.delete', null, static function (EmployeeMutationContext $context) use ($request): void {
            $job = $context->job($request->attributes->get('employees_target_id'));
            if ($job->employees()->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
                throw new BusinessException(__('employees.job_referenced'), 409, 'JOB_REFERENCED');
            }
            if ($job->delete() !== true) {
                throw new RuntimeException('Unable to delete Job.');
            }
        }, new EmployeeMutationOutcome);
    }
}

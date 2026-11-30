<?php

namespace Modules\Employees\Actions;

use Illuminate\Http\Request;
use Modules\Employees\Models\Job;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Support\EmployeeInput;
use RuntimeException;
use SensitiveParameter;

final readonly class CreateJobAction
{
    public function __construct(private EmployeeMutation $mutation) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields): void
    {
        $this->mutation->assertAdmitted($request, 'job.store');
        $fields = EmployeeInput::canonicalJob($fields, false);
        $this->mutation->execute($request, 'job.store', null, static function () use ($fields): void {
            $job = new Job(['name' => $fields['name']]);
            if (! $job->save() || ! $job->exists) {
                throw new RuntimeException('Unable to create Job.');
            }
        }, new EmployeeMutationOutcome);
    }
}

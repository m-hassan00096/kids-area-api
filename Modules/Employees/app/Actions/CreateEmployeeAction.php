<?php

namespace Modules\Employees\Actions;

use Illuminate\Http\Request;
use Modules\Employees\Enums\AttendanceType;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Services\Photos\EmployeePhotoLifecycle;
use Modules\Employees\Support\EmployeeInput;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class CreateEmployeeAction
{
    public function __construct(private EmployeeMutation $mutation, private EmployeePhotoLifecycle $photos) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?UploadedFile $photo = null): int
    {
        $this->mutation->assertAdmitted($request, 'employee.store');
        $fields = EmployeeInput::canonicalGeneral($fields, false);
        $outcome = new EmployeeMutationOutcome;
        $candidate = $photo === null ? null : $this->photos->stage($photo);
        try {
            return $this->mutation->execute($request, 'employee.store', $fields['jobId'], static function (EmployeeMutationContext $context) use ($fields, $candidate): int {
                $employee = new Employee([
                    'name' => $fields['name'],
                    'phone' => $fields['phone'],
                    'address' => $fields['address'],
                    'notes' => $fields['notes'],
                    'attendance_type' => AttendanceType::from($fields['attendanceType']),
                ]);
                $employee->job()->associate($context->job($fields['jobId']));
                $employee->photo_path = $candidate;
                if (! $employee->save() || ! $employee->exists) {
                    throw new RuntimeException('Unable to create Employee.');
                }

                return (int) $employee->id;
            }, $outcome);
        } finally {
            $this->photos->finish($candidate, null, $outcome->fileOutcome());
        }
    }
}

<?php

namespace Modules\Employees\Actions;

use Illuminate\Http\Request;
use Modules\Activities\Services\TrainerAssignmentGuard;
use Modules\Employees\Enums\AttendanceType;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Employees\Models\Employee;
use Modules\Employees\Services\EmployeeMutation;
use Modules\Employees\Services\EmployeeMutationContext;
use Modules\Employees\Services\EmployeeMutationOutcome;
use Modules\Employees\Services\Photos\EmployeePhotoLifecycle;
use Modules\Employees\Support\EmployeeInput;
use Modules\Identity\Services\LinkedEmployeeAccounts;
use RuntimeException;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final readonly class UpdateEmployeeAction
{
    public function __construct(
        private EmployeeMutation $mutation,
        private EmployeePhotoLifecycle $photos,
        private LinkedEmployeeAccounts $accounts,
        private TrainerAssignmentGuard $trainerAssignments,
    ) {}

    public function execute(#[SensitiveParameter] Request $request, #[SensitiveParameter] array $fields, #[SensitiveParameter] ?UploadedFile $photo = null): void
    {
        $this->mutation->assertAdmitted($request, 'employee.update');
        $fields = EmployeeInput::canonicalGeneral($fields, true);
        if ($photo !== null && $fields['removePhoto']) {
            EmployeeInput::invalid('photo');
        }
        $outcome = new EmployeeMutationOutcome;
        $candidate = $photo === null ? null : $this->photos->stage($photo);
        $old = null;
        try {
            $this->mutation->execute($request, 'employee.update', $fields['jobId'], function (EmployeeMutationContext $context) use ($fields, $candidate, &$old): void {
                $employee = $context->employee;
                abort_unless($employee instanceof Employee, 404);
                $status = EmployeeStatus::from($fields['isActive']);
                if ($status === EmployeeStatus::INACTIVE && $context->linkedUser?->is_active) {
                    abort_unless($context->canUpdateAccount, 403);
                }
                $attendance = AttendanceType::from($fields['attendanceType']);
                if (($employee->is_active !== $status && $status === EmployeeStatus::INACTIVE)
                    || ($employee->attendance_type === AttendanceType::CLASS_ATTENDANCE && $attendance !== AttendanceType::CLASS_ATTENDANCE)) {
                    $this->trainerAssignments->assertEmployeeStopLocked((int) $employee->id);
                }
                $employee->fill([
                    'name' => $fields['name'],
                    'phone' => $fields['phone'],
                    'address' => $fields['address'],
                    'notes' => $fields['notes'],
                    'attendance_type' => $attendance,
                ]);
                $employee->job()->associate($context->job($fields['jobId']));
                $employee->is_active = $status;
                if ($candidate !== null || $fields['removePhoto']) {
                    $old = $employee->photo_path;
                    $employee->photo_path = $candidate;
                }
                if ($employee->isDirty() && ! $employee->save()) {
                    throw new RuntimeException('Unable to update Employee.');
                }
                $this->accounts->syncName($context);
                if ($status === EmployeeStatus::INACTIVE) {
                    $this->accounts->disableForEmployee($context);
                }
            }, $outcome);
        } finally {
            $this->photos->finish($candidate, $old, $outcome->fileOutcome());
        }
    }
}

<?php

namespace Modules\Employees\Http\Requests;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\Employees\Support\EmployeeInput;
use Symfony\Component\HttpFoundation\File\UploadedFile;

abstract class EmployeeMutationRequest extends EmployeesWriteRequest
{
    abstract protected function updating(): bool;

    protected function capabilities(): array
    {
        return [$this->updating() ? 'employees.employees.update' : 'employees.employees.store'];
    }

    protected function canonicalize(array $data): array
    {
        $fields = EmployeeInput::general($data, $this->updating());
        if ($fields['removePhoto'] && $this->photo() !== null) {
            EmployeeInput::invalid('photo');
        }
        if (! DB::table('jobs')->useWritePdo()->where('id', $fields['jobId'])->where('is_active', 1)->exists()) {
            EmployeeInput::invalid('jobId');
        }
        if ($fields['phone'] !== null) {
            $rule = Rule::unique('employees', 'phone');
            if ($this->updating()) {
                $rule->ignore($this->targetId(), 'id');
            }
            if (Validator::make(['phone' => $fields['phone']], ['phone' => [$rule]])->fails()) {
                EmployeeInput::invalid('phone');
            }
        }

        return $fields;
    }

    public function photo(): ?UploadedFile
    {
        $file = $this->files->get('photo');

        return $file instanceof UploadedFile ? $file : null;
    }
}

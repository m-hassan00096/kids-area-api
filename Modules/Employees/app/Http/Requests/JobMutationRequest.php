<?php

namespace Modules\Employees\Http\Requests;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Modules\Employees\Support\EmployeeInput;

abstract class JobMutationRequest extends EmployeesWriteRequest
{
    abstract protected function updating(): bool;

    protected function capabilities(): array
    {
        return [$this->updating() ? 'employees.jobs.update' : 'employees.jobs.store'];
    }

    protected function canonicalize(array $data): array
    {
        $fields = EmployeeInput::job($data, $this->updating());
        $rule = Rule::unique('jobs', 'name');
        if ($this->updating()) {
            $rule->ignore($this->targetId(), 'id');
        }
        if (Validator::make(['name' => $fields['name']], ['name' => [$rule]])->fails()) {
            EmployeeInput::invalid('name');
        }

        return $fields;
    }
}

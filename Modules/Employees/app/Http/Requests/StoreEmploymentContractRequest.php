<?php

namespace Modules\Employees\Http\Requests;

use Modules\Employees\Support\ContractInput;
use SensitiveParameter;

final class StoreEmploymentContractRequest extends EmployeesWriteRequest
{
    protected function capabilities(): array
    {
        $required = ['employees.employees.show', 'employees.contracts.store'];
        $data = $this->attributes->get('employees_input');
        if (is_array($data) && array_key_exists('closePreviousContract', $data)) {
            $required[] = 'employees.contracts.terminate';
        }

        return $required;
    }

    protected function canonicalize(#[SensitiveParameter] array $data): array
    {
        return ContractInput::store($data);
    }
}

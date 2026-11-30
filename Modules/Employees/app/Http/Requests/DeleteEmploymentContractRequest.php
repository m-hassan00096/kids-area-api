<?php

namespace Modules\Employees\Http\Requests;

use Modules\Employees\Support\ContractInput;
use SensitiveParameter;

final class DeleteEmploymentContractRequest extends EmployeesWriteRequest
{
    protected function capabilities(): array
    {
        return ['employees.employees.show', 'employees.contracts.delete'];
    }

    protected function canonicalize(#[SensitiveParameter] array $data): array
    {
        return ContractInput::delete($data);
    }
}

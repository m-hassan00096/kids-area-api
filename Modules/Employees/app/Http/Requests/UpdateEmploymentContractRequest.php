<?php

namespace Modules\Employees\Http\Requests;

use Modules\Employees\Support\ContractInput;
use SensitiveParameter;

final class UpdateEmploymentContractRequest extends EmployeesWriteRequest
{
    protected function capabilities(): array
    {
        return ['employees.employees.show', 'employees.contracts.update'];
    }

    protected function canonicalize(#[SensitiveParameter] array $data): array
    {
        return ContractInput::update($data);
    }
}

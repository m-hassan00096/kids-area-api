<?php

namespace Modules\Employees\Http\Requests;

use Modules\Employees\Support\ContractInput;
use SensitiveParameter;

final class TerminateEmploymentContractRequest extends EmployeesWriteRequest
{
    protected function capabilities(): array
    {
        return ['employees.employees.show', 'employees.contracts.terminate'];
    }

    protected function canonicalize(#[SensitiveParameter] array $data): array
    {
        return ContractInput::terminate($data);
    }
}

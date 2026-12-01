<?php

namespace Modules\Employees\Http\Requests;

use Modules\Employees\Support\ContractInput;
use SensitiveParameter;

final class EmploymentContractsIndexRequest extends EmployeesWriteRequest
{
    protected function capabilities(): array
    {
        return ['employees.employees.show', 'employees.contracts.index'];
    }

    public function validationData(): array
    {
        return $this->query->all();
    }

    protected function canonicalize(#[SensitiveParameter] array $data): array
    {
        return ContractInput::index($data);
    }
}

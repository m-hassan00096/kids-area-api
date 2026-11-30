<?php

namespace Modules\Employees\Http\Requests;

final class StoreEmployeeRequest extends EmployeeMutationRequest
{
    protected function updating(): bool
    {
        return false;
    }
}

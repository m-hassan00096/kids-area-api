<?php

namespace Modules\Employees\Http\Requests;

final class UpdateEmployeeRequest extends EmployeeMutationRequest
{
    protected function updating(): bool
    {
        return true;
    }
}

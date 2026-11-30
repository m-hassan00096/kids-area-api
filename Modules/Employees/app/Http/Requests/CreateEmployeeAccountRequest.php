<?php

namespace Modules\Employees\Http\Requests;

final class CreateEmployeeAccountRequest extends EmployeeAccountRequest
{
    protected function updating(): bool
    {
        return false;
    }
}

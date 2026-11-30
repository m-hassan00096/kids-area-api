<?php

namespace Modules\Employees\Http\Requests;

final class UpdateEmployeeAccountRequest extends EmployeeAccountRequest
{
    protected function updating(): bool
    {
        return true;
    }
}

<?php

namespace Modules\Employees\Http\Requests;

final class EmployeeIndexRequest extends EmployeesIndexRequest
{
    protected function employees(): bool
    {
        return true;
    }
}

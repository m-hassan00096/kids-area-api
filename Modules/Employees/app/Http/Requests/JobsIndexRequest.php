<?php

namespace Modules\Employees\Http\Requests;

final class JobsIndexRequest extends EmployeesIndexRequest
{
    protected function employees(): bool
    {
        return false;
    }
}

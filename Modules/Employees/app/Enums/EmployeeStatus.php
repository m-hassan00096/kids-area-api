<?php

namespace Modules\Employees\Enums;

enum EmployeeStatus: int
{
    case INACTIVE = 0;
    case ACTIVE = 1;

    public function label(): string
    {
        return __('employees.enums.employee_status.'.strtolower($this->name));
    }
}

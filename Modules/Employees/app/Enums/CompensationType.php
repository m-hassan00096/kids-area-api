<?php

namespace Modules\Employees\Enums;

enum CompensationType: int
{
    case FIXED_MONTHLY = 1;
    case PER_CLASS = 2;
    case FIXED_PLUS_CLASS = 3;

    public function label(): string
    {
        return __('employees.enums.compensation_type.'.strtolower($this->name));
    }
}

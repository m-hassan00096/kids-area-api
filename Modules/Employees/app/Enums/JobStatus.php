<?php

namespace Modules\Employees\Enums;

enum JobStatus: int
{
    case INACTIVE = 0;
    case ACTIVE = 1;

    public function label(): string
    {
        return __('employees.enums.job_status.'.strtolower($this->name));
    }
}

<?php

namespace Modules\People\Enums;

enum GuardianStatus: int
{
    case INACTIVE = 0;
    case ACTIVE = 1;

    public function label(): string
    {
        return __('people.enums.guardian_status.'.strtolower($this->name));
    }
}

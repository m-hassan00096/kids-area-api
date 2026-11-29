<?php

namespace Modules\People\Enums;

enum ChildStatus: int
{
    case INACTIVE = 0;
    case ACTIVE = 1;

    public function label(): string
    {
        return __('people.enums.child_status.'.strtolower($this->name));
    }
}

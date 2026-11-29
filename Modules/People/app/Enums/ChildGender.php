<?php

namespace Modules\People\Enums;

enum ChildGender: int
{
    case MALE = 1;
    case FEMALE = 2;

    public function label(): string
    {
        return __('people.enums.child_gender.'.strtolower($this->name));
    }
}

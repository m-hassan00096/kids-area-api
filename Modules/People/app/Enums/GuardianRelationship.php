<?php

namespace Modules\People\Enums;

enum GuardianRelationship: int
{
    case FATHER = 1;
    case MOTHER = 2;
    case GRANDFATHER = 3;
    case GRANDMOTHER = 4;
    case BROTHER = 5;
    case SISTER = 6;
    case PATERNAL_UNCLE = 7;
    case PATERNAL_AUNT = 8;
    case MATERNAL_UNCLE = 9;
    case MATERNAL_AUNT = 10;
    case OTHER = 11;

    public function label(): string
    {
        return __('people.enums.guardian_relationship.'.strtolower($this->name));
    }
}

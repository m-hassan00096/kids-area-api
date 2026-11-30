<?php

namespace Modules\Employees\Enums;

enum AttendanceType: int
{
    case SHIFT = 1;
    // CLASS is reserved for PHP class-name resolution.
    case CLASS_ATTENDANCE = 2;

    public function label(): string
    {
        return __('employees.enums.attendance_type.'.match ($this) {
            self::SHIFT => 'shift',
            self::CLASS_ATTENDANCE => 'class',
        });
    }
}

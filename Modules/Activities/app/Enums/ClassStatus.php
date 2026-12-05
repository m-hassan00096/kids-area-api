<?php

namespace Modules\Activities\Enums;

enum ClassStatus: int
{
    case SCHEDULED = 0;
    case COMPLETED = 1;
    case CANCELLED = 2;

    public function label(): string
    {
        return __('activities.enums.class_status.'.match ($this) {
            self::SCHEDULED => 'scheduled',
            self::COMPLETED => 'completed',
            self::CANCELLED => 'cancelled',
        });
    }
}

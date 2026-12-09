<?php

namespace Modules\Activities\Support;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;

final class ClassCalendarBudget
{
    public const GROUPS = 500;

    public const SCHEDULES = 6000;

    public const MEMBERSHIPS = 12000;

    public const VERSION_WEEK_VISITS = 36000;

    public const MEMBERSHIP_CHECKS = 400000;

    public const IDENTITIES = 20000;

    public const REFERENCES = 20000;

    public const TRAINER_REFERENCES = 200000;

    public const CHUNK = 500;

    public static function check(int $count, int $maximum): void
    {
        if ($count > $maximum) {
            throw new BusinessException(ApiResponse::text('activities.class_calendar_limit'), 409, 'CLASS_CALENDAR_LIMIT');
        }
    }
}

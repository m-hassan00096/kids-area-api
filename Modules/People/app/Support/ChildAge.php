<?php

namespace Modules\People\Support;

use DateTimeInterface;

final class ChildAge
{
    public static function completedYears(?DateTimeInterface $birthDate, string $today): ?int
    {
        if ($birthDate === null) {
            return null;
        }

        $birth = $birthDate->format('Y-m-d');

        return max(0, (int) substr($today, 0, 4) - (int) substr($birth, 0, 4)
            - (int) (strcmp(substr($today, 5), substr($birth, 5)) < 0));
    }
}

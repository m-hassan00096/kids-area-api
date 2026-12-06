<?php

namespace Modules\Activities\Support;

use LogicException;

final class ClassCalendarIdentity
{
    public static function positiveId(mixed $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new LogicException('Unrepresentable persisted class projection identity.');
        }

        return $id;
    }
}

<?php

namespace Modules\Employees\Enums;

enum ContractStatus: int
{
    case UPCOMING = 1;
    case ACTIVE = 2;
    case EXPIRED = 3;

    // Inputs are validated ISO calendar dates. The caller captures business
    // today once per authoritative read or locked mutation.
    public static function forDates(string $startDate, ?string $endDate, string $today): self
    {
        if ($startDate > $today) {
            return self::UPCOMING;
        }

        return $endDate !== null && $endDate < $today ? self::EXPIRED : self::ACTIVE;
    }

    public function label(): string
    {
        return __('employees.enums.contract_status.'.strtolower($this->name));
    }
}

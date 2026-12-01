<?php

namespace Modules\Employees\Services\Select;

use App\Services\Select\SelectProvider;
use Modules\Employees\Enums\CompensationType;

final class CompensationTypeOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return in_array('employees.employees.show', $permissions, true)
            && array_intersect($permissions, ['employees.contracts.index', 'employees.contracts.show', 'employees.contracts.store', 'employees.contracts.update']) !== [];
    }

    public function options(): array
    {
        return array_map(static fn (CompensationType $value): array => ['value' => $value->value, 'label' => $value->label()], CompensationType::cases());
    }
}

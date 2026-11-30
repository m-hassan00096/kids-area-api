<?php

namespace Modules\Employees\Services\Select;

use App\Services\Select\SelectProvider;
use Modules\Employees\Enums\EmployeeStatus;

final class EmployeeStatusOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return array_intersect($permissions, ['employees.employees.index', 'employees.employees.show', 'employees.employees.update']) !== [];
    }

    public function options(): array
    {
        return array_map(static fn (EmployeeStatus $value): array => ['value' => $value->value, 'label' => $value->label()], EmployeeStatus::cases());
    }
}

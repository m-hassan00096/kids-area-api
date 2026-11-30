<?php

namespace Modules\Employees\Services\Select;

use App\Services\Select\SelectProvider;
use Modules\Employees\Enums\AttendanceType;

final class AttendanceTypeOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return array_intersect($permissions, ['employees.employees.index', 'employees.employees.show', 'employees.employees.store', 'employees.employees.update']) !== [];
    }

    public function options(): array
    {
        return array_map(static fn (AttendanceType $value): array => ['value' => $value->value, 'label' => $value->label()], AttendanceType::cases());
    }
}

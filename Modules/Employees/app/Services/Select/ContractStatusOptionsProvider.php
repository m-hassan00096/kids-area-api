<?php

namespace Modules\Employees\Services\Select;

use App\Services\Select\SelectProvider;
use Modules\Employees\Enums\ContractStatus;

final class ContractStatusOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return in_array('employees.employees.show', $permissions, true)
            && in_array('employees.contracts.index', $permissions, true);
    }

    public function options(): array
    {
        return array_map(static fn (ContractStatus $value): array => ['value' => $value->value, 'label' => $value->label()], ContractStatus::cases());
    }
}

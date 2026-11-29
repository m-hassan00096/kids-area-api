<?php

namespace Modules\People\Services\Select;

use App\Services\Select\SelectProvider;
use Modules\People\Enums\ChildStatus;

final class PeopleStatusOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return in_array('people.children.index', $permissions, true)
            || in_array('people.children.change_status', $permissions, true)
            || in_array('people.guardians.change_status', $permissions, true)
            || in_array('people.children.show', $permissions, true);
    }

    public function options(): array
    {
        return array_map(static fn (ChildStatus $value): array => [
            'value' => $value->value,
            'label' => $value->label(),
        ], [ChildStatus::ACTIVE, ChildStatus::INACTIVE]);
    }
}

<?php

namespace Modules\People\Services\Select;

use App\Services\Select\SelectProvider;
use Modules\People\Enums\GuardianRelationship;

final class GuardianRelationshipOptionsProvider implements SelectProvider
{
    public function allows(array $permissions): bool
    {
        return in_array('people.children.store', $permissions, true)
            || in_array('people.children.update', $permissions, true)
            || in_array('people.children.change_guardian', $permissions, true)
            || in_array('people.children.show', $permissions, true);
    }

    public function options(): array
    {
        return array_map(static fn (GuardianRelationship $value): array => [
            'value' => $value->value,
            'label' => $value->label(),
        ], GuardianRelationship::cases());
    }
}

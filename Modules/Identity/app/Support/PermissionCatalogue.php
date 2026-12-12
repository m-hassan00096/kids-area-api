<?php

namespace Modules\Identity\Support;

use Illuminate\Database\Query\Builder;
use LogicException;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;

final class PermissionCatalogue
{
    // Keep the legacy catalogue default until stage-aware seed and grant
    // wiring is introduced. An explicit full profile includes F04.
    public static function definitions(bool $includeClassExceptions = false): array
    {
        $definitions = [];
        $catalogues = [IdentityPermissions::CATALOGUE, ActivityPermissions::CATALOGUE, CustomerPermissions::CATALOGUE, FamilyPermissions::CATALOGUE, EmployeesPermissions::CATALOGUE, EmployeesPermissions::CONTRACT_CATALOGUE, ActivityPermissions::GROUP_CATALOGUE, ActivityPermissions::CLASS_CATALOGUE];
        if ($includeClassExceptions) {
            $catalogues[] = ActivityPermissions::EXCEPTION_CATALOGUE;
        }
        foreach ($catalogues as $catalogue) {
            if (array_intersect_key($definitions, $catalogue) !== []) {
                throw new LogicException('Duplicate permission catalogue key.');
            }
            $definitions += $catalogue;
        }

        return $definitions;
    }

    public static function keys(bool $includeClassExceptions = false): array
    {
        return array_keys(self::definitions($includeClassExceptions));
    }

    // Earlier provisioning stages accept either exact historical definitions
    // or the full definitions-only upgrade. Their callers still validate
    // every name, guard, alias and count against this selected inventory.
    public static function keysForPriorProvisioning(int $definitionCount): array
    {
        return self::keys(includeClassExceptions: $definitionCount === count(self::keys(includeClassExceptions: true)));
    }

    // The alias is a fixed internal SQL identifier supplied only by our queries.
    // Both indexed candidates and exact binary membership are required.
    public static function constrain(Builder $query): Builder
    {
        $keys = self::keys(includeClassExceptions: true);
        $placeholders = implode(', ', array_fill(0, count($keys), '?'));

        return $query->where('p.guard_name', 'web')->whereRaw('BINARY p.guard_name = ?', ['web'])
            ->whereIn('p.name', $keys)->whereRaw('BINARY p.name IN ('.$placeholders.')', $keys);
    }
}

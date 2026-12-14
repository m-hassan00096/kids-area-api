<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Support\PermissionCatalogue;

final class EmploymentContractsCatalogueGrants
{
    public const FEATURE_KEY = EmploymentContractsActivation::FEATURE_KEY;

    public function __construct(
        private readonly EmploymentContractsActivation $activation,
        private readonly IdentityAccess $access,
    ) {}

    public function complete(Role $manager, Role $reception, Collection $definitions, bool $fresh): bool
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Employment Contracts provisioning requires the caller-owned Identity transaction.');
        }
        $this->activation->assertPrerequisites();
        if ($manager->name !== 'manager' || $manager->guard_name !== 'web' || ! $manager->is_active
            || $reception->name !== 'reception' || $reception->guard_name !== 'web' || ! $reception->is_active
            || $manager->id === $reception->id) {
            $this->invalid();
        }
        $keys = PermissionCatalogue::keysForPriorProvisioning($definitions->count());
        if ($definitions->count() !== count($keys)
            || $definitions->contains(fn (Permission $permission) => $permission->guard_name !== 'web'
                || ! in_array($permission->name, $keys, true)
                || ! is_string($permission->alias_name) || trim($permission->alias_name) === '')
            || $definitions->pluck('name')->uniqueStrict()->count() !== count($keys)) {
            $this->invalid();
        }
        $validIds = $definitions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $stored = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->lockForUpdate()->get();
        if ($stored->contains(fn ($grant) => ! in_array((int) $grant->permission_id, $validIds, true))
            || DB::table('model_has_permissions')->lockForUpdate()->first() !== null) {
            $this->invalid();
        }
        $users = DB::table('users')->orderBy('id')->lockForUpdate()->get(['id', 'is_active']);
        $employees = DB::table('employees')->orderBy('id')->lockForUpdate()->get(['id', 'user_id', 'is_active']);
        $linked = $employees->whereNotNull('user_id')->keyBy('user_id');
        $managerBefore = $stored->where('role_id', $manager->id)->pluck('permission_id')->map(fn ($id) => (int) $id)->all();

        if ($this->activation->completed()) {
            if ($fresh) {
                $this->invalid();
            }
            // A completed marker never restores revoked defaults. Bootstrap
            // separately checks exact grants before it creates the first user.
            if ($users->isNotEmpty()) {
                $this->assertSafeUpgrade($users, $linked);
                $this->assertTargetViable();
            }

            return false;
        }

        if ($fresh) {
            // Earlier fresh-only provisioning grants the fixed pre-F04 catalogue
            // in this same transaction, not through a separate upgrade.
            $priorIds = $definitions->filter(fn (Permission $permission) => in_array($permission->name, PermissionCatalogue::keys(includeClassExceptions: false), true))
                ->pluck('id')->map(fn ($id) => (int) $id)->all();
            $this->assertFresh($users, $employees, $managerBefore, $priorIds);
            if (DB::table('employment_contracts')->lockForUpdate()->first(['id']) !== null) {
                $this->invalid();
            }
        } else {
            $byName = $definitions->keyBy('name');
            if ($users->isEmpty()) {
                // Reviewed F01 installation may be provisioned before founder
                // bootstrap. Require all original defaults and no business rows.
                $coreIds = $definitions->reject(fn (Permission $permission) => in_array($permission->name, [...EmployeesPermissions::contractKeys(), ...ActivityPermissions::groupKeys(), ...ActivityPermissions::classKeys(), ...ActivityPermissions::exceptionKeys()], true))
                    ->pluck('id')->map(fn ($id) => (int) $id)->all();
                if ($employees->isNotEmpty() || array_diff($coreIds, $managerBefore) !== []
                    || DB::table('employment_contracts')->lockForUpdate()->first(['id']) !== null) {
                    $this->invalid();
                }
            } else {
                $this->assertSafeUpgrade($users, $linked);
                $this->assertTargetViable();
            }
            $permissions = collect(EmployeesPermissions::contractKeys())->map(fn (string $name) => $byName->get($name));
            $missing = $permissions->reject(fn (Permission $permission) => in_array((int) $permission->id, $managerBefore, true));
            if ($missing->isNotEmpty()) {
                $manager->givePermissionTo($missing->values());
            }
            $expected = array_values(array_unique([...$managerBefore, ...$permissions->pluck('id')->map(fn ($id) => (int) $id)->all()]));
            sort($expected, SORT_NUMERIC);
            $actual = DB::table('role_has_permissions')->where('role_id', $manager->id)
                ->orderBy('permission_id')->lockForUpdate()->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
            $otherBefore = $stored->where('role_id', '!=', $manager->id)->values()->all();
            $otherAfter = DB::table('role_has_permissions')->where('role_id', '!=', $manager->id)
                ->orderBy('role_id')->orderBy('permission_id')->lockForUpdate()->get()->all();
            if ($actual !== $expected || $otherAfter != $otherBefore) {
                $this->invalid();
            }
            if ($users->isNotEmpty()) {
                $this->assertTargetViable();
            }
        }
        DB::table('identity_feature_provisions')->insert([
            'feature_key' => self::FEATURE_KEY,
            'completed_at' => now()->utc()->format('Y-m-d H:i:s'),
        ]);

        return true;
    }

    private function assertFresh(Collection $users, Collection $employees, array $granted, array $expected): void
    {
        sort($granted, SORT_NUMERIC);
        sort($expected, SORT_NUMERIC);
        if ($users->isNotEmpty() || $employees->isNotEmpty() || $granted !== $expected) {
            $this->invalid();
        }
    }

    private function assertSafeUpgrade(Collection $users, Collection $linked): void
    {
        if (! $users->contains(fn ($user) => (int) $user->id === 1) || $linked->has(1)) {
            $this->invalid();
        }
        foreach ($users as $user) {
            if ((int) $user->id === 1) {
                continue;
            }
            $employee = $linked->get($user->id);
            if ($employee === null || ((bool) $user->is_active && ! (bool) $employee->is_active)) {
                $this->invalid();
            }
        }
    }

    private function assertTargetViable(): void
    {
        if (! $this->access->currentHasAll(EmployeesActivation::targetEssential(), requireEmployeeLink: true)) {
            throw new BusinessException(__('identity.last_admin'), errorCode: 'IDENTITY_LAST_ADMIN');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}

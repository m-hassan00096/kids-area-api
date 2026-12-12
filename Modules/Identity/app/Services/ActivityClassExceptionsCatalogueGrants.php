<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Support\PermissionCatalogue;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;

final class ActivityClassExceptionsCatalogueGrants
{
    public const FEATURE_KEY = ActivitiesClassExceptionsActivation::FEATURE_KEY;

    public function __construct(
        private readonly ActivitiesClassExceptionsActivation $activation,
        private readonly IdentityAccess $access,
    ) {}

    public function complete(Role $manager, Role $reception, Collection $definitions, bool $fresh): bool
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Activity Class Exceptions provisioning requires the caller-owned Identity transaction.');
        }
        $this->activation->assertPrerequisites();
        if ($manager->name !== 'manager' || $manager->guard_name !== 'web' || ! $manager->is_active
            || $reception->name !== 'reception' || $reception->guard_name !== 'web' || ! $reception->is_active
            || $manager->id === $reception->id) {
            $this->invalid();
        }

        $keys = PermissionCatalogue::keys(includeClassExceptions: true);
        if ($definitions->count() !== count($keys)
            || $definitions->contains(fn (Permission $permission) => $permission->guard_name !== 'web'
                || ! in_array($permission->name, $keys, true)
                || ! is_string($permission->alias_name) || trim($permission->alias_name) === '')
            || $definitions->pluck('name')->uniqueStrict()->count() !== count($keys)) {
            $this->invalid();
        }
        $byName = $definitions->keyBy('name');
        $validIds = $definitions->pluck('id')->map(fn ($id) => (int) $id)->all();
        $stored = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->lockForUpdate()->get();
        if ($stored->contains(fn ($grant) => ! in_array((int) $grant->permission_id, $validIds, true))
            || DB::table('model_has_permissions')->lockForUpdate()->first() !== null) {
            $this->invalid();
        }

        $users = DB::table('users')->orderBy('id')->lockForUpdate()->get(['id', 'is_active']);
        $employees = DB::table('employees')->orderBy('id')->lockForUpdate()->get(['id', 'user_id', 'is_active']);
        $linked = $employees->whereNotNull('user_id')->keyBy('user_id');

        if ($this->activation->completed()) {
            if ($fresh) {
                $this->invalid();
            }
            if ($users->isNotEmpty()) {
                $this->assertSafeUpgrade($users, $linked);
                $this->assertTargetViable();
            }

            // Completion is permanent. Never recreate a revoked grant or alias.
            return false;
        }

        foreach (ActivityPermissions::EXCEPTION_CATALOGUE as $key => $alias) {
            if ($byName->get($key)->alias_name !== $alias) {
                $this->invalid();
            }
        }

        $managerBefore = $stored->where('role_id', $manager->id)->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
        $receptionBefore = $stored->where('role_id', $reception->id)->pluck('permission_id')->map(fn ($id) => (int) $id)->all();
        $priorIds = collect(PermissionCatalogue::keys(includeClassExceptions: false))
            ->map(fn (string $key) => (int) $byName->get($key)->id)->all();

        if ($users->isEmpty()) {
            if ($employees->isNotEmpty() || array_diff($priorIds, $managerBefore) !== []
                || DB::table('model_has_roles')->lockForUpdate()->first() !== null
                || DB::table('employment_contracts')->lockForUpdate()->first(['id']) !== null) {
                $this->invalid();
            }
            foreach (['activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers', 'activity_class_changes', 'activity_class_change_trainers', 'activity_class_command_receipts'] as $table) {
                if (DB::table($table)->lockForUpdate()->first() !== null) {
                    $this->invalid();
                }
            }
            if ($fresh) {
                $priorReception = [...ActivityPermissions::RECEPTION, ...CustomerPermissions::keys(), ...FamilyPermissions::RECEPTION, ...ActivityPermissions::GROUP_RECEPTION, ...ActivityPermissions::CLASS_RECEPTION];
                $receptionIds = collect($priorReception)->map(fn (string $key) => (int) $byName->get($key)->id)->all();
                if (array_diff($priorIds, $managerBefore) !== [] || array_diff($managerBefore, $priorIds) !== []
                    || array_diff($receptionIds, $receptionBefore) !== [] || array_diff($receptionBefore, $receptionIds) !== []) {
                    $this->invalid();
                }
            }
        } else {
            if ($fresh) {
                $this->invalid();
            }
            $this->assertSafeUpgrade($users, $linked);
            $this->assertTargetViable();
        }

        // The only new defaults are the four Manager links. Verify every
        // existing Reception/custom/Manager grant and add nothing else.
        $expected = $stored->map(fn ($grant) => (int) $grant->role_id.':'.(int) $grant->permission_id)->all();
        $permissions = collect(ActivityPermissions::exceptionKeys())->map(fn (string $key) => $byName->get($key));
        $missing = $permissions->reject(fn (Permission $permission) => in_array((int) $permission->id, $managerBefore, true));
        if ($missing->isNotEmpty()) {
            $manager->givePermissionTo($missing->values());
        }
        foreach ($permissions as $permission) {
            $expected[] = (int) $manager->id.':'.(int) $permission->id;
        }
        $expected = array_values(array_unique($expected));
        sort($expected, SORT_STRING);
        $actual = DB::table('role_has_permissions')->orderBy('role_id')->orderBy('permission_id')->lockForUpdate()->get()
            ->map(fn ($grant) => (int) $grant->role_id.':'.(int) $grant->permission_id)->all();
        sort($actual, SORT_STRING);
        if ($actual !== $expected) {
            $this->invalid();
        }
        if ($users->isNotEmpty()) {
            $this->assertTargetViable();
        }
        DB::table('identity_feature_provisions')->insert([
            'feature_key' => self::FEATURE_KEY,
            'completed_at' => now()->utc()->format('Y-m-d H:i:s'),
        ]);

        return true;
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

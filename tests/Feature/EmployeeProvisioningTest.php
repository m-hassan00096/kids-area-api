<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Actions\BootstrapManagerAction;
use Modules\Identity\Actions\ProvisionEmployeesCatalogueAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Services\IdentityAccess;
use Modules\Identity\Services\IdentityAccessMutation;
use Modules\Identity\Services\IdentityMutex;
use Modules\Identity\Support\IdentityPermissions;
use Modules\Identity\Support\PermissionCatalogue;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AuthenticationCommitFault;

class EmployeeProvisioningTest extends IdentityDatabaseTestCase
{
    public function test_fresh_seed_exact_catalogue_manager_defaults_and_founder_bootstrap(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertCount(10, EmployeesPermissions::keys());
        $this->assertCount(52, PermissionCatalogue::keys(includeClassExceptions: false));
        $this->assertEquals(PermissionCatalogue::definitions(includeClassExceptions: false), Permission::pluck('alias_name', 'name')->all());
        $manager = Role::findByName('manager', 'web');
        $reception = Role::findByName('reception', 'web');
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $this->keys($manager));
        $this->assertEqualsCanonicalizing([...ActivityPermissions::RECEPTION, ...CustomerPermissions::keys(), ...FamilyPermissions::RECEPTION, ...ActivityPermissions::GROUP_RECEPTION, ...ActivityPermissions::CLASS_RECEPTION], $this->keys($reception));
        $this->assertSame(['activities.catalogue.v1', 'activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('employees')->count());
        $this->assertSame(EmployeesActivation::targetEssential(), $this->applicable());
        $this->assertCount(9, $this->applicable());
        $this->assertFalse(app(ProvisionEmployeesCatalogueAction::class)->execute());

        $founder = app(BootstrapManagerAction::class)->execute([
            'name' => 'Synthetic founder', 'username' => 'Founder.Employee',
            'email' => null, 'phone' => null, 'password' => 'synthetic-founder-password',
            'password_confirmation' => 'synthetic-founder-password',
        ]);
        $this->assertSame(1, (int) $founder->id);
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $founder->getAllPermissions()->pluck('name')->all());
        $this->assertSame(0, DB::table('employees')->count());

        $manager->fresh()->revokePermissionTo('employees.jobs.delete');
        $before = $this->fingerprint();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
    }

    public function test_legacy_seed_definitions_then_command_adds_manager_grants_only_and_never_regrants(): void
    {
        [$manager, $reception, $custom, $founder] = $this->legacy();
        $staff = User::factory()->create(['is_active' => true]);
        $staff->syncRoles([$custom]);
        $this->link($staff);
        $managerBefore = $this->keys($manager);
        $receptionBefore = $this->keys($reception);
        $customBefore = $this->keys($custom);
        $this->assertSame(27, Permission::count());
        $this->assertSame(IdentityPermissions::ESSENTIAL, $this->applicable());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame(52, Permission::count());
        $this->assertSame($managerBefore, $this->keys($manager));
        $this->assertSame($receptionBefore, $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertNull($this->marker());

        $before = $this->fingerprint();
        $this->assertSame(1, Artisan::call('identity:provision-employees-catalogue'));
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, Artisan::call('identity:provision-employees-catalogue', ['--confirm-reviewed-upgrade' => true]));
        $this->assertNotNull($this->marker());
        $this->assertEqualsCanonicalizing([...$managerBefore, ...EmployeesPermissions::keys()], $this->keys($manager));
        $this->assertSame($receptionBefore, $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertSame('Synthetic custom alias', Permission::findByName('identity.users.view', 'web')->alias_name);
        $this->assertNotContains('identity.audit.view', $this->keys($manager));
        $this->assertSame(EmployeesActivation::targetEssential(), $this->applicable());
        $this->assertTrue(app(IdentityAccess::class)->allows($founder->id, 'employees.employees.store'));
        $this->assertFalse(app(IdentityAccess::class)->allows($staff->id, 'employees.employees.store'));
        $marker = $this->marker();
        $manager->fresh()->revokePermissionTo('employees.jobs.delete');
        $before = $this->fingerprint();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame($marker, $this->marker());
    }

    public function test_custom_only_six_path_does_not_activate_until_explicit_nine_correction(): void
    {
        [$manager, , $custom, $founder] = $this->legacy();
        $custom->syncPermissions(IdentityPermissions::ESSENTIAL);
        $founder->syncRoles([$custom]);
        app(SeedIdentityCatalogueAction::class)->execute();
        $before = $this->fingerprint();
        $this->refuse('IDENTITY_LAST_ADMIN');
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(IdentityPermissions::ESSENTIAL, $this->applicable());
        $this->assertNull($this->marker());
        $this->assertNotContains('employees.employees.store', $this->keys($manager));

        // Explicit fixture-only operator correction, never performed automatically.
        $custom->givePermissionTo(EmployeesPermissions::ESSENTIAL);
        $this->assertTrue(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $this->assertSame(EmployeesActivation::targetEssential(), $this->applicable());
        $before = $this->fingerprint();
        try {
            app(IdentityAccessMutation::class)->execute($founder->id, 'identity.roles.update', fn () => $custom->revokePermissionTo('employees.employees.store'));
            $this->fail('Last viable nine-set must remain intact.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_LAST_ADMIN', $failure->errorCode);
        }
        $this->assertSame($before, $this->fingerprint());
        $this->assertTrue(app(IdentityAccess::class)->allows($founder->id, 'employees.employees.store'));
    }

    public function test_postactivation_last_admin_cannot_be_replaced_by_an_unlinked_or_inactive_employee(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $manager = Role::findByName('manager', 'web');
        $founder = User::factory()->create(['is_active' => true]);
        $founder->syncRoles([$manager]);
        $custom = Role::create(['name' => 'Synthetic viable role', 'guard_name' => 'web']);
        $custom->syncPermissions(EmployeesActivation::targetEssential());
        $staff = User::factory()->create(['is_active' => true]);
        $staff->syncRoles([$custom]);

        $revoke = fn () => $manager->revokePermissionTo('employees.employees.store');
        $attempt = function () use ($founder, $revoke): void {
            try {
                app(IdentityAccessMutation::class)->execute($founder->id, 'identity.roles.update', $revoke);
                $this->fail('Invalid backup account must not count as viable.');
            } catch (BusinessException $failure) {
                $this->assertSame('IDENTITY_LAST_ADMIN', $failure->errorCode);
            }
        };

        $before = $this->fingerprint();
        $attempt();
        $this->assertSame($before, $this->fingerprint());
        $employeeId = $this->link($staff, false);
        $before = $this->fingerprint();
        $attempt();
        $this->assertSame($before, $this->fingerprint());
        DB::table('employees')->where('id', $employeeId)->update(['is_active' => true]);
        app(IdentityAccessMutation::class)->execute($founder->id, 'identity.roles.update', $revoke);
        $this->assertFalse(app(IdentityAccess::class)->allows($founder->id, 'employees.employees.store'));
        $this->assertTrue(app(IdentityAccess::class)->allows($staff->id, 'employees.employees.store'));
    }

    #[DataProvider('blockers')]
    public function test_unsafe_upgrade_fails_without_grants_or_marker(string $problem): void
    {
        [$manager, , , $founder] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        match ($problem) {
            'missing-founder' => $founder->delete(),
            'unlinked-staff' => User::factory()->create(['is_active' => false]),
            'founder-linked' => $this->link($founder),
            'inactive-linked' => $this->link(User::factory()->create(['is_active' => true]), false),
            'missing-prior-marker' => DB::table('identity_feature_provisions')->where('feature_key', 'people.children_guardians.v1')->delete(),
            'missing-migration' => DB::table('migrations')->where('migration', EmployeesActivation::MIGRATIONS[1])->delete(),
            'padded-marker' => DB::table('identity_feature_provisions')->insert(['feature_key' => EmployeesActivation::FEATURE_KEY.' ', 'completed_at' => now()]),
            'missing-definition' => Permission::findByName('employees.jobs.show', 'web')->delete(),
            'last-six' => $manager->revokePermissionTo('identity.users.view'),
            'direct-grant' => $founder->givePermissionTo('employees.jobs.show'),
        };
        $before = $this->fingerprint();
        $this->refuse('IDENTITY_SEED_REQUIRED');
        $this->assertSame($before, $this->fingerprint());
        $this->assertNotContains('employees.employees.store', $this->keys($manager));
    }

    public static function blockers(): array
    {
        return array_map(static fn (string $value): array => [$value], [
            'missing-founder', 'unlinked-staff', 'founder-linked', 'inactive-linked', 'missing-prior-marker',
            'missing-migration', 'padded-marker', 'missing-definition', 'last-six', 'direct-grant',
        ]);
    }

    public function test_marker_write_fault_rolls_back_all_ten_new_grants_and_cache(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $before = $this->fingerprint();
        app(PermissionRegistrar::class)->getPermissions();
        $connection = DB::connection();
        $armed = true;
        $connection->beforeExecuting(function (string $query, array $bindings) use ($connection, &$armed): void {
            $sql = strtolower(str_replace(chr(96), '', $query));
            if (! $armed || ! str_starts_with($sql, 'insert into identity_feature_provisions')
                || ! in_array(EmployeesActivation::FEATURE_KEY, $bindings, true)) {
                return;
            }
            $armed = false;
            $pdo = $connection->getPdo();
            $this->assertTrue($pdo->inTransaction());
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name LIKE ?');
            $stmt->execute(['employees.%']);
            $this->assertSame(10, (int) $stmt->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO identity_feature_provisions(feature_key, completed_at) VALUES (?, ?)');
            $stmt->execute([EmployeesActivation::FEATURE_KEY, '2026-11-30 00:00:00']);
        });
        try {
            app(ProvisionEmployeesCatalogueAction::class)->execute();
            $this->fail('Expected actual native duplicate marker rejection.');
        } catch (QueryException $failure) {
            $this->assertSame(1062, (int) ($failure->errorInfo[1] ?? 0));
        }
        $this->assertFalse($armed);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertNull($this->marker());
        $this->assertNotContains('employees.employees.store', $this->keys($manager));
        $this->assertTrue(app(ProvisionEmployeesCatalogueAction::class)->execute());
    }

    public function test_lost_acknowledgement_reports_unknown_and_replay_does_not_restore_revoked_grant(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $connection = DB::connection();
        $oldId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
        $connection->setPdo($fault);
        $this->refuse('IDENTITY_EMPLOYEES_PROVISION_UNCERTAIN');
        $this->assertSame(1, $fault->commits);
        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($oldId, (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
        $this->assertNotNull($this->marker());
        $this->assertEqualsCanonicalizing(EmployeesPermissions::keys(), array_values(array_intersect(EmployeesPermissions::keys(), $this->keys($manager))));
        $manager->fresh()->revokePermissionTo('employees.jobs.delete');
        $before = $this->fingerprint();
        $this->assertFalse(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
    }

    private function legacy(): array
    {
        $manager = Role::create(['name' => 'manager', 'guard_name' => 'web', 'is_active' => true]);
        $reception = Role::create(['name' => 'reception', 'guard_name' => 'web', 'is_active' => true]);
        $custom = Role::create(['name' => 'Synthetic Custom', 'guard_name' => 'web', 'is_active' => true]);
        $baseline = IdentityPermissions::CATALOGUE + ActivityPermissions::CATALOGUE + CustomerPermissions::CATALOGUE + FamilyPermissions::CATALOGUE;
        foreach ($baseline as $key => $alias) {
            $permission = Permission::create(['name' => $key, 'guard_name' => 'web', 'alias_name' => $key === 'identity.users.view' ? 'Synthetic custom alias' : $alias]);
            if ($key !== 'identity.audit.view') {
                $manager->givePermissionTo($permission);
            }
            if ($key === 'activities.index') {
                $reception->givePermissionTo($permission);
                $custom->givePermissionTo($permission);
            }
        }
        foreach (['activities.catalogue.v1', 'people.customers.v1', 'people.children_guardians.v1'] as $key) {
            DB::table('identity_feature_provisions')->insert(['feature_key' => $key, 'completed_at' => '2026-11-29 00:00:00']);
        }
        $founder = User::factory()->create(['is_active' => true]);
        $this->assertSame(1, (int) $founder->id);
        $founder->syncRoles([$manager]);

        return [$manager, $reception, $custom, $founder];
    }

    private function link(User $user, bool $active = true): int
    {
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic job '.$user->id]);

        return DB::table('employees')->insertGetId(['name' => $user->name, 'job_id' => $job, 'user_id' => $user->id, 'attendance_type' => 1, 'is_active' => $active]);
    }

    private function applicable(): array
    {
        return DB::transaction(function (): array {
            app(IdentityMutex::class)->lock();

            return app(EmployeesActivation::class)->applicableEssential();
        });
    }

    private function keys(Role $role): array
    {
        return $role->permissions()->orderBy('permissions.name')->pluck('name')->all();
    }

    private function marker(): ?array
    {
        $row = DB::table('identity_feature_provisions')->where('feature_key', EmployeesActivation::FEATURE_KEY)->first();

        return $row === null ? null : (array) $row;
    }

    private function refuse(string $code): void
    {
        try {
            app(ProvisionEmployeesCatalogueAction::class)->execute();
            $this->fail('Expected safe provisioning refusal.');
        } catch (BusinessException $failure) {
            $this->assertSame($code, $failure->errorCode);
        }
    }

    private function fingerprint(): string
    {
        $state = [];
        foreach ([
            'users' => ['id'], 'roles' => ['id'], 'permissions' => ['id'],
            'role_has_permissions' => ['role_id', 'permission_id'], 'model_has_roles' => ['model_type', 'model_id', 'role_id'],
            'model_has_permissions' => ['model_type', 'model_id', 'permission_id'], 'identity_feature_provisions' => ['feature_key'],
            'jobs' => ['id'], 'employees' => ['id'], 'migrations' => ['id'],
        ] as $table => $order) {
            $query = DB::table($table);
            foreach ($order as $column) {
                $query->orderBy($column);
            }
            $state[$table] = $query->get()->all();
        }

        return hash('sha256', json_encode($state, JSON_THROW_ON_ERROR));
    }
}

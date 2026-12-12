<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Actions\BootstrapManagerAction;
use Modules\Identity\Actions\ProvisionActivityClassesCatalogueAction;
use Modules\Identity\Actions\ProvisionActivityGroupsCatalogueAction;
use Modules\Identity\Actions\ProvisionEmployeesCatalogueAction;
use Modules\Identity\Actions\ProvisionEmploymentContractsCatalogueAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Services\EmploymentContractsActivation;
use Modules\Identity\Services\IdentityAccess;
use Modules\Identity\Services\IdentityMutex;
use Modules\Identity\Support\IdentityPermissions;
use Modules\Identity\Support\PermissionCatalogue;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AuthenticationCommitFault;

class EmploymentContractProvisioningTest extends IdentityDatabaseTestCase
{
    private const COMMAND = 'identity:provision-employment-contracts-catalogue';

    private const MIGRATION_PATH = 'Modules/Employees/database/migrations/2026_11_30_000016_create_employment_contracts_table.php';

    public function test_fresh_bootstrap_exact_catalogue_and_independent_activation(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertCount(10, EmployeesPermissions::keys());
        $this->assertSame([
            'employees.contracts.index', 'employees.contracts.show', 'employees.contracts.store',
            'employees.contracts.update', 'employees.contracts.delete', 'employees.contracts.terminate',
        ], EmployeesPermissions::contractKeys());
        $this->assertCount(52, PermissionCatalogue::keys(includeClassExceptions: false));
        $this->assertEquals(PermissionCatalogue::definitions(includeClassExceptions: false), Permission::pluck('alias_name', 'name')->all());
        $manager = Role::findByName('manager', 'web');
        $reception = Role::findByName('reception', 'web');
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $this->keys($manager));
        $this->assertEqualsCanonicalizing([...ActivityPermissions::RECEPTION, ...CustomerPermissions::keys(), ...FamilyPermissions::RECEPTION, ...ActivityPermissions::GROUP_RECEPTION, ...ActivityPermissions::CLASS_RECEPTION], $this->keys($reception));
        $this->assertSame(['activities.catalogue.v1', 'activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('employment_contracts')->count());
        $this->assertSame(9, count(EmployeesActivation::targetEssential()));
        $this->assertSame([], array_intersect(EmployeesActivation::targetEssential(), EmployeesPermissions::contractKeys()));
        $this->assertTrue(app(EmploymentContractsActivation::class)->readyForRead());
        $before = $this->fingerprint();
        $this->assertFalse(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $founder = $this->bootstrap();
        $this->assertSame(1, (int) $founder->id);
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $founder->getAllPermissions()->pluck('name')->all());
    }

    public function test_upgrade_adds_six_only_and_never_restores_revoked_grants(): void
    {
        [$manager, $reception, $custom, $founder] = $this->legacy();
        $staff = User::factory()->create(['is_active' => true]);
        $staff->syncRoles([$custom]);
        $this->linkEmployeeForViability($staff);
        $managerBefore = $this->keys($manager);
        $receptionBefore = $this->keys($reception);
        $customBefore = $this->keys($custom);
        $this->assertSame(37, Permission::count());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame(52, Permission::count());
        $this->assertSame($managerBefore, $this->keys($manager));
        $this->assertSame($receptionBefore, $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertFalse(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $this->assertNull($this->marker());
        $this->assertFalse(app(EmploymentContractsActivation::class)->readyForRead());
        $before = $this->fingerprint();
        $this->assertSame(1, Artisan::call(self::COMMAND));
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, Artisan::call(self::COMMAND, ['--confirm-reviewed-upgrade' => true]));
        $this->assertNotNull($this->marker());
        $this->assertEqualsCanonicalizing([...$managerBefore, ...EmployeesPermissions::contractKeys()], $this->keys($manager));
        $this->assertSame($receptionBefore, $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertSame('Synthetic custom alias', Permission::findByName('identity.users.view', 'web')->alias_name);
        $this->assertNotContains('identity.audit.view', $this->keys($manager));
        foreach (EmployeesPermissions::contractKeys() as $key) {
            $this->assertTrue(app(IdentityAccess::class)->allows($founder->id, $key));
            $this->assertFalse(app(IdentityAccess::class)->allows($staff->id, $key));
        }
        $this->assertTrue(app(EmploymentContractsActivation::class)->readyForRead());
        $marker = $this->marker();
        $manager->fresh()->revokePermissionTo('employees.contracts.terminate');
        $before = $this->fingerprint();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame($marker, $this->marker());
        $this->assertFalse(app(IdentityAccess::class)->allows($founder->id, 'employees.contracts.terminate'));
    }

    public function test_reviewed_unbootstrapped_f01_upgrade_preserves_core_gate_and_enables_bootstrap(): void
    {
        [$manager] = $this->legacy(false);
        $this->assertSame(37, Permission::count());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $this->assertNull($this->marker());
        try {
            $this->bootstrap();
            $this->fail('Founder bootstrap must wait for the independent F02 marker.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_SEED_REQUIRED', $failure->errorCode);
        }
        $this->assertSame(0, User::count());
        $this->assertTrue(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertEqualsCanonicalizing(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ActivityPermissions::groupKeys(), ActivityPermissions::classKeys()), $this->keys($manager));
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $this->bootstrap());
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->assertEqualsCanonicalizing(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ActivityPermissions::classKeys()), $this->keys($manager));
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $this->bootstrap());
        $this->assertSame(0, User::count());
        $this->assertTrue(app(ProvisionActivityClassesCatalogueAction::class)->execute());
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $this->keys($manager));
        $this->assertSame(1, (int) $this->bootstrap()->id);
    }

    public function test_activation_transition_matrix_preserves_f01_and_fails_closed(): void
    {
        $this->legacy();
        $activation = app(EmploymentContractsActivation::class);
        // This test's guarded disposable MySQL database only, never a live rollback.
        Schema::drop('employment_contracts');
        DB::table('migrations')->where('migration', EmploymentContractsActivation::MIGRATION)->delete();
        $this->assertFalse($activation->readyForRead());
        $this->assertFalse($this->deletionSchema());
        app(EmployeesActivation::class)->requireReadyForRead();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => [self::MIGRATION_PATH]]));
        $this->assertFalse($activation->readyForRead());
        $this->assertTrue($this->deletionSchema());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $activation->requireReadyForRead());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertTrue(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $activation->requireReadyForRead();
        $this->assertTrue($activation->readyForRead());
        $this->assertTrue($this->deletionSchema());
        DB::table('migrations')->where('migration', EmploymentContractsActivation::MIGRATION)->delete();
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $activation->readyForRead());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $this->deletionSchema());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        app(EmployeesActivation::class)->requireReadyForRead();
    }

    #[DataProvider('blockers')]
    public function test_invalid_prerequisites_leave_grants_and_marker_unchanged(string $problem): void
    {
        [$manager, , , $founder] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        match ($problem) {
            'missing-core-marker' => DB::table('identity_feature_provisions')->where('feature_key', EmployeesActivation::FEATURE_KEY)->delete(),
            'missing-migration' => DB::table('migrations')->where('migration', EmploymentContractsActivation::MIGRATION)->delete(),
            'missing-definition' => Permission::findByName('employees.contracts.terminate', 'web')->delete(),
            'padded-marker' => DB::table('identity_feature_provisions')->insert(['feature_key' => EmploymentContractsActivation::FEATURE_KEY.' ', 'completed_at' => now()]),
            'direct-grant' => $founder->givePermissionTo('employees.contracts.show'),
            'last-nine' => $manager->revokePermissionTo('employees.employees.store'),
        };
        $before = $this->fingerprint();
        $this->refuse($problem === 'last-nine' ? 'IDENTITY_LAST_ADMIN' : 'IDENTITY_SEED_REQUIRED', fn () => app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], array_values(array_intersect($this->keys($manager), EmployeesPermissions::contractKeys())));
    }

    public static function blockers(): array
    {
        return array_map(static fn (string $value): array => [$value], ['missing-core-marker', 'missing-migration', 'missing-definition', 'padded-marker', 'direct-grant', 'last-nine']);
    }

    public function test_native_marker_rejection_rolls_back_six_grants_and_cache(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $before = $this->fingerprint();
        app(PermissionRegistrar::class)->getPermissions();
        $connection = DB::connection();
        $wait = (int) $connection->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value;
        $armed = true;
        $connection->beforeExecuting(function (string $query, array $bindings) use ($connection, &$armed): void {
            $sql = strtolower(str_replace(chr(96), '', $query));
            if (! $armed || ! str_starts_with($sql, 'insert into identity_feature_provisions')
                || ! in_array(EmploymentContractsActivation::FEATURE_KEY, $bindings, true)) {
                return;
            }
            $armed = false;
            $pdo = $connection->getPdo();
            $this->assertTrue($pdo->inTransaction());
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name LIKE ?');
            $stmt->execute(['employees.contracts.%']);
            $this->assertSame(6, (int) $stmt->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO identity_feature_provisions(feature_key, completed_at) VALUES (?, ?)');
            $stmt->execute([EmploymentContractsActivation::FEATURE_KEY, '2026-11-30 00:00:00']);
        });
        try {
            app(ProvisionEmploymentContractsCatalogueAction::class)->execute();
            $this->fail('Expected native duplicate marker rejection.');
        } catch (QueryException $failure) {
            $this->assertSame(1062, (int) ($failure->errorInfo[1] ?? 0));
        }
        $this->assertFalse($armed);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($wait, (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
        $this->assertNull($this->marker());
        $this->assertNotContains('employees.contracts.show', $this->keys($manager));
        $this->assertTrue(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
    }

    public function test_lost_commit_acknowledgement_is_uncertain_and_never_regrants(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $connection = DB::connection();
        $oldId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
        $connection->setPdo($fault);
        $this->refuse('IDENTITY_CONTRACTS_PROVISION_UNCERTAIN', fn () => app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertSame(1, $fault->commits);
        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($oldId, (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
        $this->assertNotNull($this->marker());
        $this->assertEqualsCanonicalizing(EmployeesPermissions::contractKeys(), array_values(array_intersect(EmployeesPermissions::contractKeys(), $this->keys($manager))));
        $manager->fresh()->revokePermissionTo('employees.contracts.delete');
        $before = $this->fingerprint();
        $this->assertFalse(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
    }

    private function legacy(bool $withFounder = true): array
    {
        $manager = Role::create(['name' => 'manager', 'guard_name' => 'web', 'is_active' => true]);
        $reception = Role::create(['name' => 'reception', 'guard_name' => 'web', 'is_active' => true]);
        $custom = Role::create(['name' => 'Synthetic Custom', 'guard_name' => 'web', 'is_active' => true]);
        $definitions = IdentityPermissions::CATALOGUE + ActivityPermissions::CATALOGUE + CustomerPermissions::CATALOGUE + FamilyPermissions::CATALOGUE + EmployeesPermissions::CATALOGUE;
        $this->assertCount(37, $definitions);
        foreach ($definitions as $key => $alias) {
            $permission = Permission::create(['name' => $key, 'guard_name' => 'web', 'alias_name' => $key === 'identity.users.view' ? 'Synthetic custom alias' : $alias]);
            if (! $withFounder || $key !== 'identity.audit.view') {
                $manager->givePermissionTo($permission);
            }
            if (in_array($key, [...ActivityPermissions::RECEPTION, ...CustomerPermissions::keys(), ...FamilyPermissions::RECEPTION], true)) {
                $reception->givePermissionTo($permission);
            }
            if ($key === 'activities.index') {
                $custom->givePermissionTo($permission);
            }
        }
        foreach (['activities.catalogue.v1', 'people.customers.v1', 'people.children_guardians.v1', 'employees.core.v1'] as $key) {
            DB::table('identity_feature_provisions')->insert(['feature_key' => $key, 'completed_at' => '2026-11-29 00:00:00']);
        }
        $founder = null;
        if ($withFounder) {
            $founder = User::factory()->create(['is_active' => true]);
            $this->assertSame(1, (int) $founder->id);
            $founder->syncRoles([$manager]);
        }

        return [$manager, $reception, $custom, $founder];
    }

    private function bootstrap(): User
    {
        return app(BootstrapManagerAction::class)->execute([
            'name' => 'Synthetic founder', 'username' => 'Founder.Contract',
            'email' => null, 'phone' => null, 'password' => 'synthetic-founder-password',
            'password_confirmation' => 'synthetic-founder-password',
        ]);
    }

    private function deletionSchema(): bool
    {
        return DB::transaction(function (): bool {
            app(IdentityMutex::class)->lock();

            return app(EmploymentContractsActivation::class)->schemaForEmployeeDeletion();
        });
    }

    private function keys(Role $role): array
    {
        return $role->permissions()->orderBy('permissions.name')->pluck('permissions.name')->all();
    }

    private function marker(): ?array
    {
        $row = DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->first();

        return $row === null ? null : (array) $row;
    }

    private function refuse(string $code, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected safe provisioning or activation refusal.');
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
            'jobs' => ['id'], 'employees' => ['id'], 'migrations' => ['id'], 'employment_contracts' => ['id'],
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

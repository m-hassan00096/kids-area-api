<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Actions\ProvisionFamilyCatalogueAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\FamilyCatalogueGrants;
use Modules\Identity\Services\IdentityAccess;
use Modules\Identity\Support\IdentityPermissions;
use Modules\Identity\Support\PermissionCatalogue;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AuthenticationCommitFault;

class FamilyProvisioningTest extends IdentityDatabaseTestCase
{
    public function test_fresh_install_exact_defaults_and_four_completion_markers(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame([
            'people.children.index' => 'عرض قائمة الأطفال',
            'people.children.show' => 'عرض تفاصيل الطفل',
            'people.children.store' => 'تسجيل طفل',
            'people.children.update' => 'تعديل بيانات الطفل',
            'people.children.delete' => 'حذف طفل',
            'people.children.change_status' => 'تغيير حالة الطفل',
            'people.children.change_guardian' => 'تغيير ولي أمر الطفل',
            'people.guardians.update' => 'تعديل بيانات ولي الأمر',
            'people.guardians.change_status' => 'تغيير حالة ولي الأمر',
        ], FamilyPermissions::CATALOGUE);
        $this->assertCount(10, IdentityPermissions::keys());
        $this->assertSame([
            'identity.users.view', 'identity.users.create', 'identity.users.update',
            'identity.roles.index', 'identity.roles.show', 'identity.roles.update',
        ], IdentityPermissions::ESSENTIAL);
        $this->assertCount(5, ActivityPermissions::keys());
        $this->assertSame([
            'people.children.index', 'people.children.show', 'people.children.store',
            'people.children.update', 'people.guardians.update',
        ], FamilyPermissions::RECEPTION);
        $this->assertCount(52, PermissionCatalogue::keys(includeClassExceptions: false));
        $this->assertEquals(PermissionCatalogue::definitions(includeClassExceptions: false), Permission::pluck('alias_name', 'name')->all());
        $manager = Role::findByName('manager', 'web');
        $reception = Role::findByName('reception', 'web');
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $this->keys($manager));
        $this->assertEqualsCanonicalizing([...ActivityPermissions::RECEPTION, ...CustomerPermissions::keys(), ...FamilyPermissions::RECEPTION, ...ActivityPermissions::GROUP_RECEPTION, ...ActivityPermissions::CLASS_RECEPTION], $this->keys($reception));
        $this->assertSame(['activities.catalogue.v1', 'activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('model_has_permissions')->count());

        $manager->revokePermissionTo(Permission::findByName('people.children.store', 'web'));
        $reception->revokePermissionTo(Permission::findByName('people.children.update', 'web'));
        $before = $this->snapshot();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionFamilyCatalogueAction::class)->execute());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_upgrade_definitions_only_then_reviewed_grants_preserve_customization_and_live_authority(): void
    {
        [$manager, $reception, $custom] = $this->legacyCatalogue();
        $staff = User::factory()->create();
        $staff->syncRoles([$reception]);
        $customStaff = User::factory()->create();
        $customStaff->syncRoles([$custom]);
        $managerStaff = User::factory()->create();
        $managerStaff->syncRoles([$manager]);
        $before = $this->snapshot();
        $oldManager = $this->keys($manager);
        $oldReception = $this->keys($reception);
        $oldCustom = $this->keys($custom);
        $this->assertSame(18, Permission::count());
        $this->assertSame(1, Artisan::call('identity:provision-family-catalogue', ['--confirm-reviewed-upgrade' => true]));
        $this->assertSame($before, $this->snapshot());

        $seed = app(SeedIdentityCatalogueAction::class);
        $seed->execute();
        $seed->execute();
        $this->assertSame(52, Permission::count());
        $this->assertSame($oldManager, $this->keys($manager));
        $this->assertSame($oldReception, $this->keys($reception));
        $this->assertSame($oldCustom, $this->keys($custom));
        $this->assertNull($this->marker());
        $this->assertSame('عرض تجريبي مخصص', Permission::findByName('identity.users.view', 'web')->alias_name);
        $permission = Permission::findByName('people.children.show', 'web');
        $permission->update(['alias_name' => 'عرض طفل مخصص']);
        $beforeUpgrade = $this->snapshot();
        $this->assertSame(1, Artisan::call('identity:provision-family-catalogue'));
        $this->assertSame($beforeUpgrade, $this->snapshot());

        $access = app(IdentityAccess::class);
        foreach (FamilyPermissions::keys() as $key) {
            $this->assertFalse($access->allows($staff->id, $key));
            $this->assertFalse($access->allows($managerStaff->id, $key));
            $this->assertFalse($access->allows($customStaff->id, $key));
        }
        $this->assertSame(0, Artisan::call('identity:provision-family-catalogue', ['--confirm-reviewed-upgrade' => true]));
        $this->assertStringContainsString(__('identity.family_provision_completed'), Artisan::output());
        $this->assertEqualsCanonicalizing([...$oldManager, ...FamilyPermissions::keys()], $this->keys($manager));
        $this->assertEqualsCanonicalizing([...$oldReception, ...FamilyPermissions::RECEPTION], $this->keys($reception));
        $this->assertSame($oldCustom, $this->keys($custom));
        $this->assertNotContains('identity.audit.view', $this->keys($manager));
        $this->assertNotContains('activities.show', $this->keys($reception));
        $this->assertSame('عرض طفل مخصص', $permission->fresh()->alias_name);
        $afterUpgrade = $this->snapshot();
        foreach (['roles', 'users', 'model_has_roles', 'model_has_permissions', 'permissions', 'migrations'] as $table) {
            $this->assertSame($beforeUpgrade[$table], $afterUpgrade[$table]);
        }
        $this->assertSame($beforeUpgrade['identity_feature_provisions'][0], $afterUpgrade['identity_feature_provisions'][0]);
        $this->assertSame($beforeUpgrade['identity_feature_provisions'][1], $afterUpgrade['identity_feature_provisions'][2]);
        $this->assertCount(3, $afterUpgrade['identity_feature_provisions']);
        $this->assertNotNull($this->marker());
        foreach (FamilyPermissions::keys() as $key) {
            $this->assertSame(in_array($key, FamilyPermissions::RECEPTION, true), $access->allows($staff->id, $key));
            $this->assertTrue($access->allows($managerStaff->id, $key));
            $this->assertFalse($access->allows($customStaff->id, $key));
        }

        $reception->fresh()->revokePermissionTo($permission->fresh());
        $beforeRepeat = $this->snapshot();
        $seed->execute();
        $this->assertSame(0, Artisan::call('identity:provision-family-catalogue', ['--confirm-reviewed-upgrade' => true]));
        $this->assertStringContainsString(__('identity.family_provision_already_completed'), Artisan::output());
        $this->assertSame($beforeRepeat, $this->snapshot());
        $this->assertFalse($access->allows($staff->id, 'people.children.show'));
    }

    #[DataProvider('invalidPrerequisites')]
    public function test_invalid_prerequisites_do_not_grant_or_write_marker(string $problem): void
    {
        [$manager, $reception] = $this->legacyCatalogue();
        app(SeedIdentityCatalogueAction::class)->execute();
        match ($problem) {
            'activity-marker' => DB::table('identity_feature_provisions')->where('feature_key', 'activities.catalogue.v1')->delete(),
            'customer-marker' => DB::table('identity_feature_provisions')->where('feature_key', 'people.customers.v1')->delete(),
            'missing-schema-ledger' => DB::table('migrations')->where('migration', '2026_11_29_000013_create_children_table')->delete(),
            'direct-grant' => User::factory()->create()->givePermissionTo(Permission::findByName('people.children.show', 'web')),
            'unregistered-definition' => Permission::create(['name' => 'fixture.unregistered', 'guard_name' => 'web', 'alias_name' => 'Unregistered']),
            'inactive-role' => $reception->update(['is_active' => false]),
            'role-case' => $reception->update(['name' => 'RECEPTION']),
            'missing-definition' => Permission::findByName('people.children.update', 'web')->delete(),
            'wrong-guard' => Permission::findByName('people.children.update', 'web')->update(['guard_name' => 'other']),
            'wrong-case' => Permission::findByName('people.children.update', 'web')->update(['name' => 'PEOPLE.CHILDREN.UPDATE']),
            'blank-alias' => Permission::findByName('people.children.update', 'web')->update(['alias_name' => ' ']),
            'unregistered-grant' => $manager->givePermissionTo(Permission::create(['name' => 'fixture.unregistered', 'guard_name' => 'web', 'alias_name' => 'Unregistered'])),
        };
        $before = $this->snapshot();
        try {
            app(ProvisionFamilyCatalogueAction::class)->execute();
            $this->fail('Invalid prerequisites must refuse.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_SEED_REQUIRED', $failure->errorCode);
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertNull($this->marker());
        $this->assertSame(0, DB::transactionLevel());
    }

    public static function invalidPrerequisites(): array
    {
        return array_map(static fn (string $problem): array => [$problem], [
            'activity-marker', 'customer-marker', 'missing-schema-ledger', 'direct-grant', 'unregistered-definition', 'inactive-role', 'role-case', 'missing-definition', 'wrong-guard', 'wrong-case', 'blank-alias', 'unregistered-grant',
        ]);
    }

    public function test_native_marker_rejection_rolls_back_all_fourteen_upgrade_grants(): void
    {
        $this->legacyCatalogue();
        app(SeedIdentityCatalogueAction::class)->execute();
        $before = $this->snapshot();
        $wait = (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value;
        $this->rejectNextFamilyMarker(14);
        app(PermissionRegistrar::class)->getPermissions();
        try {
            app(ProvisionFamilyCatalogueAction::class)->execute();
            $this->fail('Expected native duplicate marker rejection.');
        } catch (QueryException $failure) {
            $this->assertSame(1062, (int) $failure->errorInfo[1]);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($wait, (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
        $this->assertSame($before, $this->snapshot());
        $this->assertNull($this->marker());
        $this->assertTrue(app(ProvisionFamilyCatalogueAction::class)->execute());
    }

    public function test_fresh_family_marker_failure_rolls_back_all_markers_and_catalogue_rows(): void
    {
        $before = $this->snapshot();
        $this->rejectNextFamilyMarker(14);
        try {
            app(SeedIdentityCatalogueAction::class)->execute();
            $this->fail('Expected native duplicate Family marker rejection.');
        } catch (QueryException $failure) {
            $this->assertSame(1062, (int) $failure->errorInfo[1]);
        }
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, DB::table('identity_feature_provisions')->count());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame(7, DB::table('identity_feature_provisions')->count());
    }

    public function test_lost_commit_acknowledgement_is_uncertain_and_never_replays_first_grant(): void
    {
        [$manager, $reception] = $this->legacyCatalogue();
        app(SeedIdentityCatalogueAction::class)->execute();
        $connection = DB::connection();
        $oldId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
        $connection->setPdo($fault);
        try {
            app(ProvisionFamilyCatalogueAction::class)->execute();
            $this->fail('Lost acknowledgement must be reported as uncertain.');
        } catch (BusinessException $failure) {
            $this->assertSame(503, $failure->httpStatus);
            $this->assertSame('IDENTITY_FAMILY_PROVISION_UNCERTAIN', $failure->errorCode);
        }
        $this->assertSame(1, $fault->commits);
        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($oldId, (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
        $this->assertNotNull($this->marker());
        foreach (FamilyPermissions::keys() as $key) {
            $this->assertContains($key, $this->keys($manager));
            $this->assertSame(in_array($key, FamilyPermissions::RECEPTION, true), in_array($key, $this->keys($reception), true));
        }
        $reception->fresh()->revokePermissionTo(Permission::findByName('people.children.update', 'web'));
        $before = $this->snapshot();
        $this->assertFalse(app(ProvisionFamilyCatalogueAction::class)->execute());
        $this->assertSame($before, $this->snapshot());
    }

    public function test_failed_reception_grant_rolls_back_manager_grants_and_marker(): void
    {
        $this->legacyCatalogue();
        app(SeedIdentityCatalogueAction::class)->execute();
        $before = $this->snapshot();
        $connection = DB::connection();
        $inserts = 0;
        $connection->beforeExecuting(function (string $query) use (&$inserts): void {
            $sql = strtolower(str_replace(chr(96), '', $query));
            if (str_starts_with($sql, 'insert into role_has_permissions') && ++$inserts === 2) {
                throw new RuntimeException('Synthetic second grant failure.');
            }
        });
        try {
            app(ProvisionFamilyCatalogueAction::class)->execute();
            $this->fail('The second grant must fail.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Synthetic second grant failure.', $failure->getMessage());
        }
        $this->assertSame(2, $inserts);
        $this->assertSame($before, $this->snapshot());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertNull($this->marker());
        $this->assertTrue(app(ProvisionFamilyCatalogueAction::class)->execute());
    }

    public function test_committed_grants_remain_committed_after_cache_invalidation_failure(): void
    {
        [$manager, $reception] = $this->legacyCatalogue();
        app(SeedIdentityCatalogueAction::class)->execute();
        $registrar = app(PermissionRegistrar::class);
        $oldManager = $this->keys($manager);
        $oldReception = $this->keys($reception);
        $armed = true;
        $warnings = [];
        Log::listen(static function (MessageLogged $event) use (&$warnings): void {
            if ($event->message === 'Family provisioning cache invalidation failed.') {
                $warnings[] = [$event->level, $event->context];
            }
        });
        DB::connection()->beforeExecuting(function (string $query) use (&$armed): void {
            if ($armed && DB::transactionLevel() === 0 && str_starts_with(strtolower($query), 'set session innodb_lock_wait_timeout = ')
                && DB::table('identity_feature_provisions')->where('feature_key', FamilyCatalogueGrants::FEATURE_KEY)->exists()) {
                $armed = false;
                app()->forgetInstance(PermissionRegistrar::class);
                app()->bind(PermissionRegistrar::class, static fn () => throw new RuntimeException('Synthetic postcommit cache failure.'));
            }
        });

        try {
            $this->assertTrue(app(ProvisionFamilyCatalogueAction::class)->execute());
            $this->assertFalse($armed);
            $this->assertSame([['warning', ['exception_class' => RuntimeException::class]]], $warnings);
        } finally {
            app()->instance(PermissionRegistrar::class, $registrar);
            $registrar->forgetCachedPermissions();
        }

        $this->assertEqualsCanonicalizing([...$oldManager, ...FamilyPermissions::keys()], $this->keys($manager));
        $this->assertEqualsCanonicalizing([...$oldReception, ...FamilyPermissions::RECEPTION], $this->keys($reception));
        $this->assertNotNull($this->marker());
        $reception->fresh()->revokePermissionTo(Permission::findByName('people.children.update', 'web'));
        $before = $this->snapshot();
        $this->assertFalse(app(ProvisionFamilyCatalogueAction::class)->execute());
        $this->assertSame($before, $this->snapshot());
    }

    private function rejectNextFamilyMarker(int $expectedGrants): void
    {
        $connection = DB::connection();
        $armed = true;
        $connection->beforeExecuting(function (string $query, array $bindings) use ($connection, $expectedGrants, &$armed): void {
            $sql = strtolower(str_replace(chr(96), '', $query));
            if (! $armed || ! str_starts_with($sql, 'insert into identity_feature_provisions')
                || ! in_array(FamilyCatalogueGrants::FEATURE_KEY, $bindings, true)) {
                return;
            }
            $armed = false;
            $pdo = $connection->getPdo();
            $this->assertTrue($pdo->inTransaction());
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name LIKE ? OR p.name LIKE ?');
            $stmt->execute(['people.children.%', 'people.guardians.%']);
            $this->assertSame($expectedGrants, (int) $stmt->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO identity_feature_provisions(feature_key, completed_at) VALUES (?, ?)');
            $stmt->execute([FamilyCatalogueGrants::FEATURE_KEY, '2026-11-28 08:00:00']);
        });
    }

    private function legacyCatalogue(): array
    {
        $manager = Role::create(['name' => 'manager', 'guard_name' => 'web', 'is_active' => true]);
        $reception = Role::create(['name' => 'reception', 'guard_name' => 'web', 'is_active' => true]);
        $custom = Role::create(['name' => 'Synthetic Custom', 'guard_name' => 'web', 'is_active' => true]);
        foreach (IdentityPermissions::CATALOGUE + ActivityPermissions::CATALOGUE + CustomerPermissions::CATALOGUE as $name => $alias) {
            $permission = Permission::create([
                'name' => $name, 'guard_name' => 'web',
                'alias_name' => $name === 'identity.users.view' ? 'عرض تجريبي مخصص' : $alias,
            ]);
            if ($name !== 'identity.audit.view') {
                $manager->givePermissionTo($permission);
            }
            if (in_array($name, ['activities.index', 'identity.users.view'], true)) {
                $reception->givePermissionTo($permission);
            }
            if ($name === 'activities.show') {
                $custom->givePermissionTo($permission);
            }
        }
        DB::table('identity_feature_provisions')->insert([
            ['feature_key' => 'activities.catalogue.v1', 'completed_at' => '2026-11-28 08:00:00'],
            ['feature_key' => 'people.customers.v1', 'completed_at' => '2026-11-28 08:00:00'],
        ]);

        return [$manager, $reception, $custom];
    }

    private function keys(Role $role): array
    {
        return $role->permissions()->orderBy('permissions.name')->pluck('permissions.name')->all();
    }

    private function marker(): ?array
    {
        $row = DB::table('identity_feature_provisions')->where('feature_key', FamilyCatalogueGrants::FEATURE_KEY)->first();

        return $row === null ? null : (array) $row;
    }

    private function snapshot(): array
    {
        $orders = [
            'roles' => ['id'], 'permissions' => ['id'], 'users' => ['id'],
            'role_has_permissions' => ['role_id', 'permission_id'], 'model_has_roles' => ['role_id', 'model_type', 'model_id'],
            'model_has_permissions' => ['permission_id', 'model_type', 'model_id'], 'identity_feature_provisions' => ['feature_key'],
            'migrations' => ['id'],
        ];
        $state = [];
        foreach ($orders as $table => $columns) {
            $query = DB::table($table);
            foreach ($columns as $column) {
                $query->orderBy($column);
            }
            $state[$table] = $query->get()->map(static fn (object $row): array => (array) $row)->all();
        }

        return $state;
    }
}

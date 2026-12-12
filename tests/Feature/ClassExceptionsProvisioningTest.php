<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Actions\BootstrapManagerAction;
use Modules\Identity\Actions\ProvisionActivityClassExceptionsCatalogueAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\ActivitiesClassExceptionsActivation;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Support\PermissionCatalogue;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AuthenticationCommitFault;
use Tests\Support\ClassExceptionFixtureMigrations;

final class ClassExceptionsProvisioningTest extends IdentityDatabaseTestCase
{
    public function test_full_fresh_seed_and_bootstrap_add_only_four_manager_defaults(): void
    {
        $this->migrateFull();
        app(SeedIdentityCatalogueAction::class)->execute();
        $manager = Role::findByName('manager', 'web');
        $reception = Role::findByName('reception', 'web');

        $this->assertSame(56, Permission::count());
        $this->assertEquals(PermissionCatalogue::definitions(includeClassExceptions: true), Permission::pluck('alias_name', 'name')->all());
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: true), $this->keys($manager));
        $this->assertEqualsCanonicalizing(['activities.classes.index', 'activities.classes.show', 'activities.classes.store', 'activities.classes.synchronize', 'activities.groups.index', 'activities.groups.show', 'activities.index', 'activities.show', 'people.children.index', 'people.children.show', 'people.children.store', 'people.children.update', 'people.customers.show', 'people.customers.store', 'people.customers.update', 'people.guardians.update'], $this->keys($reception));
        $this->assertSame(['activities.catalogue.v1', 'activities.class-exceptions.v1', 'activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('model_has_permissions')->count());
        $this->assertTrue(app(ActivitiesClassExceptionsActivation::class)->readyForRead());
        $this->assertCount(9, EmployeesActivation::targetEssential());

        $founder = $this->bootstrap();
        $this->assertSame(1, (int) $founder->id);
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: true), $founder->getAllPermissions()->pluck('name')->all());
        $this->assertSame(25, DB::table('migrations')->count());
        $this->assertSame(0, DB::table('activity_class_changes')->count());
        $this->assertSame(0, DB::table('activity_class_command_receipts')->count());
    }

    public function test_upgrade_adds_missing_manager_grants_only_and_never_regrants(): void
    {
        $founder = $this->upgrade();
        $manager = Role::findByName('manager', 'web');
        $reception = Role::findByName('reception', 'web');
        $manager->revokePermissionTo('identity.audit.view');
        $custom = Role::create(['name' => 'Synthetic F04 custom', 'guard_name' => 'web', 'is_active' => true]);
        $custom->givePermissionTo('activities.index', 'activities.classes.substitute');
        Permission::where('name', 'identity.users.view')->update(['alias_name' => 'Synthetic custom alias']);
        $manager->givePermissionTo('activities.classes.cancel');

        $managerBefore = $this->keys($manager);
        $receptionBefore = $this->keys($reception);
        $customBefore = $this->keys($custom);
        $aliases = Permission::orderBy('id')->pluck('alias_name', 'name')->all();
        $this->assertFalse(app(ActivitiesClassExceptionsActivation::class)->readyForRead());
        app(PermissionRegistrar::class)->getPermissions();

        $action = app(ProvisionActivityClassExceptionsCatalogueAction::class);
        $this->assertTrue($action->execute());
        $this->assertEqualsCanonicalizing(array_values(array_unique([...$managerBefore, ...ActivityPermissions::exceptionKeys()])), $this->keys($manager));
        $this->assertSame($receptionBefore, $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertSame($aliases, Permission::orderBy('id')->pluck('alias_name', 'name')->all());
        $this->assertTrue($founder->fresh()->hasPermissionTo('activities.classes.reschedule'));
        $this->assertTrue(app(ActivitiesClassExceptionsActivation::class)->readyForRead());

        $manager->fresh()->revokePermissionTo('activities.classes.reschedule');
        $before = $this->fingerprint();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse($action->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertFalse($founder->fresh()->hasPermissionTo('activities.classes.reschedule'));
        $this->assertNotContains('identity.audit.view', $this->keys($manager));
    }

    public function test_founderless_upgrade_requires_reviewed_provision_before_bootstrap(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->migrateFull();
        app(SeedIdentityCatalogueAction::class)->execute();
        $manager = Role::findByName('manager', 'web');
        $this->assertCount(52, $this->keys($manager));
        $this->assertSame(56, Permission::count());
        $before = $this->fingerprint();
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $this->bootstrap());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(1, Artisan::call('identity:provision-activity-class-exceptions'));
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, Artisan::call('identity:provision-activity-class-exceptions', ['--confirm-reviewed-upgrade' => true]), Artisan::output());
        $this->assertCount(56, $this->keys($manager));
        $this->assertSame(1, (int) $this->bootstrap()->id);
    }

    public function test_native_marker_rejection_rolls_back_four_grants_and_cache(): void
    {
        $founder = $this->upgrade();
        $before = $this->fingerprint();
        app(PermissionRegistrar::class)->getPermissions();
        $connection = DB::connection();
        $wait = (int) $connection->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value;
        $armed = true;
        $connection->beforeExecuting(function (string $query, array $bindings) use ($connection, &$armed): void {
            $sql = strtolower(str_replace(chr(96), '', $query));
            if (! $armed || ! str_starts_with($sql, 'insert into identity_feature_provisions')
                || ! in_array(ActivitiesClassExceptionsActivation::FEATURE_KEY, $bindings, true)) {
                return;
            }
            $armed = false;
            $pdo = $connection->getPdo();
            $this->assertTrue($pdo->inTransaction());
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name IN (?, ?, ?, ?)');
            $stmt->execute(ActivityPermissions::exceptionKeys());
            $this->assertSame(4, (int) $stmt->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO identity_feature_provisions(feature_key, completed_at) VALUES (?, ?)');
            $stmt->execute([ActivitiesClassExceptionsActivation::FEATURE_KEY, '2026-12-12 00:00:00']);
        });
        try {
            app(ProvisionActivityClassExceptionsCatalogueAction::class)->execute();
            $this->fail('Expected native duplicate marker rejection.');
        } catch (QueryException $failure) {
            $this->assertSame(1062, (int) ($failure->errorInfo[1] ?? 0));
        }
        $this->assertFalse($armed);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($wait, (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
        $this->assertFalse($founder->fresh()->hasPermissionTo('activities.classes.cancel'));
        $this->assertFalse(app(ActivitiesClassExceptionsActivation::class)->readyForRead());
        $this->assertTrue(app(ProvisionActivityClassExceptionsCatalogueAction::class)->execute());
    }

    public function test_lost_commit_acknowledgement_is_uncertain_and_never_regrants(): void
    {
        $this->upgrade();
        $connection = DB::connection();
        $oldId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
        $connection->setPdo($fault);
        $this->refuse('IDENTITY_CLASS_EXCEPTIONS_PROVISION_UNCERTAIN', fn () => app(ProvisionActivityClassExceptionsCatalogueAction::class)->execute());
        $this->assertSame(1, $fault->commits);
        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($oldId, (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
        $this->assertTrue(app(ActivitiesClassExceptionsActivation::class)->readyForRead());
        $manager = Role::findByName('manager', 'web');
        $this->assertEqualsCanonicalizing(ActivityPermissions::exceptionKeys(), array_values(array_intersect(ActivityPermissions::exceptionKeys(), $this->keys($manager))));
        $manager->revokePermissionTo('activities.classes.cancel');
        $before = $this->fingerprint();
        $this->assertFalse(app(ProvisionActivityClassExceptionsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
    }

    #[DataProvider('blockers')]
    public function test_invalid_prerequisites_leave_grants_and_marker_unchanged(string $problem, string $code): void
    {
        $founder = $this->upgrade();
        match ($problem) {
            'missing-prior-marker' => DB::table('identity_feature_provisions')->where('feature_key', 'activities.classes.v1')->delete(),
            'missing-definition' => Permission::where('name', 'activities.classes.cancel')->delete(),
            'wrong-alias' => Permission::where('name', 'activities.classes.cancel')->update(['alias_name' => 'Unexpected new alias']),
            'unknown-definition' => Permission::create(['name' => 'fixture.unknown', 'guard_name' => 'web', 'alias_name' => 'Synthetic unknown']),
            'inactive-reception' => Role::findByName('reception', 'web')->update(['is_active' => false]),
            'direct-grant' => $founder->givePermissionTo('activities.classes.cancel'),
            'no-viable-staff' => $founder->update(['is_active' => false]),
        };
        $before = $this->fingerprint();
        $this->refuse($code, fn () => app(ProvisionActivityClassExceptionsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassExceptionsActivation::FEATURE_KEY)->count());
    }

    public static function blockers(): array
    {
        return [
            ['missing-prior-marker', 'IDENTITY_SEED_REQUIRED'],
            ['missing-definition', 'IDENTITY_SEED_REQUIRED'],
            ['wrong-alias', 'IDENTITY_SEED_REQUIRED'],
            ['unknown-definition', 'IDENTITY_SEED_REQUIRED'],
            ['inactive-reception', 'IDENTITY_SEED_REQUIRED'],
            ['direct-grant', 'IDENTITY_SEED_REQUIRED'],
            ['no-viable-staff', 'IDENTITY_LAST_ADMIN'],
        ];
    }

    private function migrateFull(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => ClassExceptionFixtureMigrations::EXCEPTIONS]), Artisan::output());
    }

    private function upgrade(): User
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $founder = $this->bootstrap();
        $this->migrateFull();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame(56, Permission::count());
        $this->assertCount(52, $this->keys(Role::findByName('manager', 'web')));
        $this->assertSame(0, DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassExceptionsActivation::FEATURE_KEY)->count());

        return $founder;
    }

    private function bootstrap(): User
    {
        return app(BootstrapManagerAction::class)->execute([
            'name' => 'Synthetic founder',
            'username' => 'Founder.F04.Provision',
            'email' => null,
            'phone' => null,
            'password' => 'synthetic-founder-password',
            'password_confirmation' => 'synthetic-founder-password',
        ]);
    }

    private function keys(Role $role): array
    {
        return $role->permissions()->orderBy('permissions.name')->pluck('permissions.name')->all();
    }

    private function fingerprint(): string
    {
        $facts = [];
        foreach ([
            'roles' => ['id'],
            'permissions' => ['id'],
            'role_has_permissions' => ['role_id', 'permission_id'],
            'model_has_roles' => ['model_type', 'model_id', 'role_id'],
            'model_has_permissions' => ['model_type', 'model_id', 'permission_id'],
            'identity_feature_provisions' => ['feature_key'],
            'users' => ['id'],
        ] as $table => $columns) {
            $query = DB::table($table);
            foreach ($columns as $column) {
                $query->orderBy($column);
            }
            $facts[$table] = $query->get()->all();
        }

        return hash('sha256', json_encode($facts, JSON_THROW_ON_ERROR));
    }

    private function refuse(string $code, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected safe provisioning refusal.');
        } catch (BusinessException $failure) {
            $this->assertSame($code, $failure->errorCode);
        }
    }
}

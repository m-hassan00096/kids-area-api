<?php

namespace Tests\Feature;

use App\Exceptions\BusinessException;
use App\Http\Middleware\ProtectSensitiveQueries;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Activities\Http\Middleware\RequireActivityClassesCapability;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Actions\BootstrapManagerAction;
use Modules\Identity\Actions\ProvisionActivityClassesCatalogueAction;
use Modules\Identity\Actions\ProvisionActivityGroupsCatalogueAction;
use Modules\Identity\Actions\ProvisionEmploymentContractsCatalogueAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\ActivitiesClassesActivation;
use Modules\Identity\Services\ActivitiesGroupsActivation;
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
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Tests\Support\AuthenticationCommitFault;

class GroupsProvisioningTest extends IdentityDatabaseTestCase
{
    private const COMMAND = 'identity:provision-activity-groups-catalogue';

    private const MIGRATION_PATHS = [
        'Modules/Activities/database/migrations/2026_12_02_000017_create_activity_groups_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000018_create_activity_group_trainers_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000019_create_activity_group_schedules_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000020_create_activity_classes_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000021_create_activity_class_trainers_table.php',
    ];

    private const TABLES = [
        'activity_groups',
        'activity_group_trainers',
        'activity_group_schedules',
        'activity_classes',
        'activity_class_trainers',
    ];

    public function test_fresh_bootstrap_exact_catalogue_and_independent_activation(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertCount(10, EmployeesPermissions::keys());
        $this->assertCount(6, EmployeesPermissions::contractKeys());
        $this->assertCount(5, ActivityPermissions::keys());
        $this->assertSame([
            'activities.groups.index', 'activities.groups.show', 'activities.groups.store',
            'activities.groups.update', 'activities.groups.delete',
        ], ActivityPermissions::groupKeys());
        $this->assertSame(['activities.groups.index', 'activities.groups.show'], ActivityPermissions::GROUP_RECEPTION);
        $this->assertCount(52, PermissionCatalogue::keys(includeClassExceptions: false));
        $this->assertEquals(PermissionCatalogue::definitions(includeClassExceptions: false), Permission::pluck('alias_name', 'name')->all());
        $manager = Role::findByName('manager', 'web');
        $reception = Role::findByName('reception', 'web');
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $this->keys($manager));
        $this->assertEqualsCanonicalizing([...ActivityPermissions::RECEPTION, ...CustomerPermissions::keys(), ...FamilyPermissions::RECEPTION, ...ActivityPermissions::GROUP_RECEPTION, ...ActivityPermissions::CLASS_RECEPTION], $this->keys($reception));
        $this->assertSame(['activities.catalogue.v1', 'activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('employment_contracts')->count());
        foreach (self::TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
        $this->assertSame(9, count(EmployeesActivation::targetEssential()));
        $this->assertSame([], array_intersect(EmployeesActivation::targetEssential(), ActivityPermissions::groupKeys()));
        $this->assertTrue(app(ActivitiesGroupsActivation::class)->readyForRead());
        $before = $this->fingerprint();
        $this->assertFalse(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->assertTrue(app(ActivitiesClassesActivation::class)->readyForRead());
        $this->assertFalse(app(ProvisionActivityClassesCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $founder = $this->bootstrap();
        $this->assertSame(1, (int) $founder->id);
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $founder->getAllPermissions()->pluck('name')->all());
    }

    public function test_upgrade_adds_five_manager_two_reception_and_never_restores_revoked_grants(): void
    {
        [$manager, $reception, $custom, $founder] = $this->legacy();
        $staff = User::factory()->create(['is_active' => true]);
        $staff->syncRoles([$custom]);
        $this->linkEmployeeForViability($staff);
        $receptionStaff = User::factory()->create(['is_active' => true]);
        $receptionStaff->syncRoles([$reception]);
        $this->linkEmployeeForViability($receptionStaff);
        $managerBefore = $this->keys($manager);
        $receptionBefore = $this->keys($reception);
        $customBefore = $this->keys($custom);
        $this->assertSame(43, Permission::count());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame(52, Permission::count());
        $this->assertSame($managerBefore, $this->keys($manager));
        $this->assertSame($receptionBefore, $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertFalse(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertNull($this->marker());
        $this->assertFalse(app(ActivitiesGroupsActivation::class)->readyForRead());
        $before = $this->fingerprint();
        $this->assertSame(1, Artisan::call(self::COMMAND));
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, Artisan::call(self::COMMAND, ['--confirm-reviewed-upgrade' => true]));
        $this->assertNotNull($this->marker());
        $this->assertEqualsCanonicalizing([...$managerBefore, ...ActivityPermissions::groupKeys()], $this->keys($manager));
        $this->assertEqualsCanonicalizing([...$receptionBefore, ...ActivityPermissions::GROUP_RECEPTION], $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertSame('Synthetic custom alias', Permission::findByName('identity.users.view', 'web')->alias_name);
        $this->assertNotContains('identity.audit.view', $this->keys($manager));
        foreach (ActivityPermissions::groupKeys() as $key) {
            $this->assertTrue(app(IdentityAccess::class)->allows($founder->id, $key));
            $this->assertFalse(app(IdentityAccess::class)->allows($staff->id, $key));
            $this->assertSame(in_array($key, ActivityPermissions::GROUP_RECEPTION, true), app(IdentityAccess::class)->allows($receptionStaff->id, $key));
        }
        $this->assertTrue(app(ActivitiesGroupsActivation::class)->readyForRead());
        $marker = $this->marker();
        $manager->fresh()->revokePermissionTo('activities.groups.update');
        $reception->fresh()->revokePermissionTo('activities.groups.show');
        $before = $this->fingerprint();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame($marker, $this->marker());
        $this->assertFalse(app(IdentityAccess::class)->allows($founder->id, 'activities.groups.update'));
        $this->assertFalse(app(IdentityAccess::class)->allows($receptionStaff->id, 'activities.groups.show'));

        // F02 activation must not grant any F03 permission. Exercise the
        // separate reviewed command on the same guarded legacy fixture.
        $classes = app(ActivitiesClassesActivation::class);
        $this->assertFalse($classes->readyForRead());
        $this->assertSame([], array_values(array_intersect(ActivityPermissions::classKeys(), $this->keys($manager))));
        $this->assertSame([], array_values(array_intersect(ActivityPermissions::classKeys(), $this->keys($reception))));
        $managerBefore = $this->keys($manager);
        $receptionBefore = $this->keys($reception);
        $definitions = Permission::orderBy('id')->get(['id', 'name', 'alias_name'])->toArray();
        $before = $this->fingerprint();
        $this->assertSame(1, Artisan::call('identity:provision-activity-classes-catalogue'));
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, Artisan::call('identity:provision-activity-classes-catalogue', ['--confirm-reviewed-upgrade' => true]), Artisan::output());
        $this->assertTrue($classes->readyForRead());
        $this->assertEqualsCanonicalizing([...$managerBefore, ...ActivityPermissions::classKeys()], $this->keys($manager));
        $this->assertEqualsCanonicalizing([...$receptionBefore, ...ActivityPermissions::CLASS_RECEPTION], $this->keys($reception));
        $this->assertSame($customBefore, $this->keys($custom));
        $this->assertSame($definitions, Permission::orderBy('id')->get(['id', 'name', 'alias_name'])->toArray());
        $this->assertSame(9, count(EmployeesActivation::targetEssential()));
        $this->assertSame([], array_intersect(EmployeesActivation::targetEssential(), ActivityPermissions::classKeys()));
        foreach (ActivityPermissions::classKeys() as $key) {
            $this->assertTrue(app(IdentityAccess::class)->allows($founder->id, $key));
            $this->assertTrue(app(IdentityAccess::class)->allows($receptionStaff->id, $key));
            $this->assertFalse(app(IdentityAccess::class)->allows($staff->id, $key));
        }
        $manager->fresh()->revokePermissionTo('activities.classes.store');
        $reception->fresh()->revokePermissionTo('activities.classes.synchronize');
        $before = $this->fingerprint();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionActivityClassesCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertFalse(app(IdentityAccess::class)->allows($founder->id, 'activities.classes.store'));
        $this->assertFalse(app(IdentityAccess::class)->allows($receptionStaff->id, 'activities.classes.synchronize'));
    }

    public function test_reviewed_unbootstrapped_contract_upgrade_preserves_prior_gate_and_enables_bootstrap(): void
    {
        [$manager] = $this->legacy(false);
        $this->assertSame(43, Permission::count());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertFalse(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertNull($this->marker());
        try {
            $this->bootstrap();
            $this->fail('Founder bootstrap must wait for the independent Groups marker.');
        } catch (BusinessException $failure) {
            $this->assertSame('IDENTITY_SEED_REQUIRED', $failure->errorCode);
        }
        $this->assertSame(0, User::count());
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->assertEqualsCanonicalizing(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ActivityPermissions::classKeys()), $this->keys($manager));
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $this->bootstrap());
        $this->assertSame(0, User::count());
        $this->assertTrue(app(ProvisionActivityClassesCatalogueAction::class)->execute());
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $this->keys($manager));
        $this->assertSame(1, (int) $this->bootstrap()->id);
    }

    public function test_activation_transition_matrix_preserves_prior_features_and_fails_closed(): void
    {
        $this->legacy();
        $activation = app(ActivitiesGroupsActivation::class);
        $classes = app(ActivitiesClassesActivation::class);
        $this->assertFalse($classes->readyForRead());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $classes->requireReadyForRead());
        // Guarded disposable MySQL only: remove in reverse FK order.
        foreach (array_reverse(self::TABLES) as $table) {
            Schema::drop($table);
        }
        DB::table('migrations')->whereIn('migration', ActivitiesGroupsActivation::MIGRATIONS)->delete();
        $this->assertFalse($activation->readyForRead());
        $this->assertFalse($this->dependencySchema());
        app(EmploymentContractsActivation::class)->requireReadyForRead();
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => [self::MIGRATION_PATHS[0]]]));
        $this->assertFalse($activation->readyForRead());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $this->dependencySchema());
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => self::MIGRATION_PATHS]));
        $this->assertFalse($activation->readyForRead());
        $this->assertTrue($this->dependencySchema());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $activation->requireReadyForRead());
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $activation->requireReadyForRead();
        $this->assertTrue($activation->readyForRead());
        $this->assertTrue($this->dependencySchema());
        $this->assertFalse($classes->readyForRead());
        DB::transaction(function () use ($classes): void {
            app(IdentityMutex::class)->lock();
            $classes->assertPrerequisites();
            $this->assertFalse($classes->completed());
            $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $classes->requireCompleted());
        });
        $this->assertTrue(app(ProvisionActivityClassesCatalogueAction::class)->execute());
        DB::transaction(function () use ($classes): void {
            app(IdentityMutex::class)->lock();
            $this->assertTrue($classes->completed());
        });
        $this->assertTrue($classes->readyForRead());
        DB::statement('ALTER TABLE activity_groups DROP CHECK chk_ag_capacity');
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $classes->readyForRead());
        DB::transaction(function () use ($classes): void {
            app(IdentityMutex::class)->lock();
            $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $classes->requireCompleted());
        });
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $activation->readyForRead());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $this->dependencySchema());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => app(ProvisionActivityClassesCatalogueAction::class)->execute());
        app(EmploymentContractsActivation::class)->requireReadyForRead();
    }

    #[DataProvider('blockers')]
    public function test_invalid_prerequisites_leave_grants_and_marker_unchanged(string $problem): void
    {
        [$manager, , , $founder] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        match ($problem) {
            'missing-core-marker' => DB::table('identity_feature_provisions')->where('feature_key', EmployeesActivation::FEATURE_KEY)->delete(),
            'missing-contract-marker' => DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->delete(),
            'missing-migration' => DB::table('migrations')->where('migration', ActivitiesGroupsActivation::MIGRATIONS[0])->delete(),
            'missing-constraint' => DB::statement('ALTER TABLE activity_groups DROP CHECK chk_ag_capacity'),
            'missing-definition' => Permission::findByName('activities.groups.update', 'web')->delete(),
            'padded-marker' => DB::table('identity_feature_provisions')->insert(['feature_key' => ActivitiesGroupsActivation::FEATURE_KEY.' ', 'completed_at' => now()]),
            'direct-grant' => $founder->givePermissionTo('activities.groups.show'),
            'last-nine' => $manager->revokePermissionTo('employees.employees.store'),
        };
        $before = $this->fingerprint();
        $this->refuse($problem === 'last-nine' ? 'IDENTITY_LAST_ADMIN' : 'IDENTITY_SEED_REQUIRED', fn () => app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], array_values(array_intersect($this->keys($manager), ActivityPermissions::groupKeys())));
    }

    public static function blockers(): array
    {
        return array_map(static fn (string $value): array => [$value], ['missing-core-marker', 'missing-contract-marker', 'missing-migration', 'missing-constraint', 'missing-definition', 'padded-marker', 'direct-grant', 'last-nine']);
    }

    public function test_native_marker_rejection_rolls_back_seven_grants_and_cache(): void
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
                || ! in_array(ActivitiesGroupsActivation::FEATURE_KEY, $bindings, true)) {
                return;
            }
            $armed = false;
            $pdo = $connection->getPdo();
            $this->assertTrue($pdo->inTransaction());
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name LIKE ?');
            $stmt->execute(['activities.groups.%']);
            $this->assertSame(7, (int) $stmt->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO identity_feature_provisions(feature_key, completed_at) VALUES (?, ?)');
            $stmt->execute([ActivitiesGroupsActivation::FEATURE_KEY, '2026-11-30 00:00:00']);
        });
        try {
            app(ProvisionActivityGroupsCatalogueAction::class)->execute();
            $this->fail('Expected native duplicate marker rejection.');
        } catch (QueryException $failure) {
            $this->assertSame(1062, (int) ($failure->errorInfo[1] ?? 0));
        }
        $this->assertFalse($armed);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($wait, (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
        $this->assertNull($this->marker());
        $this->assertNotContains('activities.groups.show', $this->keys($manager));
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
    }

    public function test_lost_commit_acknowledgement_is_uncertain_and_never_regrants(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $connection = DB::connection();
        $oldId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
        $connection->setPdo($fault);
        $this->refuse('IDENTITY_GROUPS_PROVISION_UNCERTAIN', fn () => app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->assertSame(1, $fault->commits);
        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($oldId, (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
        $this->assertNotNull($this->marker());
        $this->assertEqualsCanonicalizing(ActivityPermissions::groupKeys(), array_values(array_intersect(ActivityPermissions::groupKeys(), $this->keys($manager))));
        $manager->fresh()->revokePermissionTo('activities.groups.delete');
        $before = $this->fingerprint();
        $this->assertFalse(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
    }

    public function test_classes_native_marker_rejection_rolls_back_eight_grants_and_cache(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $before = $this->fingerprint();
        app(PermissionRegistrar::class)->getPermissions();
        $connection = DB::connection();
        $wait = (int) $connection->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value;
        $armed = true;
        $connection->beforeExecuting(function (string $query, array $bindings) use ($connection, &$armed): void {
            $sql = strtolower(str_replace(chr(96), '', $query));
            if (! $armed || ! str_starts_with($sql, 'insert into identity_feature_provisions')
                || ! in_array(ActivitiesClassesActivation::FEATURE_KEY, $bindings, true)) {
                return;
            }
            $armed = false;
            $pdo = $connection->getPdo();
            $this->assertTrue($pdo->inTransaction());
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM role_has_permissions rp JOIN permissions p ON p.id = rp.permission_id WHERE p.name LIKE ?');
            $stmt->execute(['activities.classes.%']);
            $this->assertSame(8, (int) $stmt->fetchColumn());
            $stmt = $pdo->prepare('INSERT INTO identity_feature_provisions(feature_key, completed_at) VALUES (?, ?)');
            $stmt->execute([ActivitiesClassesActivation::FEATURE_KEY, '2026-11-30 00:00:00']);
        });
        try {
            app(ProvisionActivityClassesCatalogueAction::class)->execute();
            $this->fail('Expected native duplicate marker rejection.');
        } catch (QueryException $failure) {
            $this->assertSame(1062, (int) ($failure->errorInfo[1] ?? 0));
        }
        $this->assertFalse($armed);
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertSame($wait, (int) DB::selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value);
        $this->assertNull(DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassesActivation::FEATURE_KEY)->first());
        $this->assertNotContains('activities.classes.show', $this->keys($manager));
        $this->assertTrue(app(ProvisionActivityClassesCatalogueAction::class)->execute());
    }

    public function test_classes_lost_commit_acknowledgement_is_uncertain_and_never_regrants(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $connection = DB::connection();
        $oldId = (int) $connection->selectOne('SELECT CONNECTION_ID() AS id')->id;
        $fault = new AuthenticationCommitFault($connection->getPdo(), $connection);
        $connection->setPdo($fault);
        $this->refuse('IDENTITY_CLASSES_PROVISION_UNCERTAIN', fn () => app(ProvisionActivityClassesCatalogueAction::class)->execute());
        $this->assertSame(1, $fault->commits);
        $this->assertNull($connection->getRawPdo());
        $this->assertNotSame($oldId, (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id);
        $this->assertNotNull(DB::table('identity_feature_provisions')->where('feature_key', ActivitiesClassesActivation::FEATURE_KEY)->first());
        $this->assertEqualsCanonicalizing(ActivityPermissions::classKeys(), array_values(array_intersect(ActivityPermissions::classKeys(), $this->keys($manager))));
        $manager->fresh()->revokePermissionTo('activities.classes.synchronize');
        $before = $this->fingerprint();
        $this->assertFalse(app(ProvisionActivityClassesCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
    }

    #[DataProvider('classBlockers')]
    public function test_classes_prerequisites_refuse_without_changing_existing_grants(string $problem): void
    {
        [$manager, , , $founder] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        match ($problem) {
            'missing-core-marker' => DB::table('identity_feature_provisions')->where('feature_key', EmployeesActivation::FEATURE_KEY)->delete(),
            'missing-contract-marker' => DB::table('identity_feature_provisions')->where('feature_key', EmploymentContractsActivation::FEATURE_KEY)->delete(),
            'missing-group-marker' => DB::table('identity_feature_provisions')->where('feature_key', ActivitiesGroupsActivation::FEATURE_KEY)->delete(),
            'missing-definition' => Permission::findByName('activities.classes.show', 'web')->delete(),
            'padded-marker' => DB::table('identity_feature_provisions')->insert(['feature_key' => ActivitiesClassesActivation::FEATURE_KEY.' ', 'completed_at' => now()]),
            'direct-grant' => $founder->givePermissionTo('activities.classes.show'),
            'last-nine' => $manager->revokePermissionTo('employees.employees.store'),
        };
        $before = $this->fingerprint();
        $this->refuse($problem === 'last-nine' ? 'IDENTITY_LAST_ADMIN' : 'IDENTITY_SEED_REQUIRED', fn () => app(ProvisionActivityClassesCatalogueAction::class)->execute());
        $this->assertSame($before, $this->fingerprint());
        $this->assertSame([], array_values(array_intersect(ActivityPermissions::classKeys(), $this->keys($manager))));
    }

    public static function classBlockers(): array
    {
        return array_map(static fn (string $value): array => [$value], ['missing-core-marker', 'missing-contract-marker', 'missing-group-marker', 'missing-definition', 'padded-marker', 'direct-grant', 'last-nine']);
    }

    public function test_classes_capabilities_are_independent_and_admitted_before_readiness_or_target(): void
    {
        [$manager] = $this->legacy();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());
        $middleware = app(RequireActivityClassesCapability::class);
        $connection = DB::connection();
        $logging = $connection->logging();
        $connection->enableQueryLog();
        try {
            $count = count($connection->getQueryLog());
            foreach (ActivityPermissions::classKeys() as $capability) {
                $request = $this->classBoundaryRequest($capability, '1');
                $request->attributes->set('staff_context', ['role' => ['name' => 'manager'], 'permissions' => array_values(array_diff(ActivityPermissions::classKeys(), [$capability]))]);
                $this->refuseHttp(403, fn () => $middleware->handle($request, static fn () => new Response, $capability));
                $this->assertCount($count, $connection->getQueryLog());
                $this->assertFalse($request->attributes->has('activity_classes_target_id'));
                $this->assertFalse($request->attributes->has('activity_groups_target_id'));
            }
            $request = $this->classBoundaryRequest('activities.classes.index', '1');
            $this->refuseHttp(403, fn () => $middleware->handle($request, static fn () => new Response, 'activities.classes.index'));
            $request->attributes->set('staff_context', ['permissions' => ['activities.classes.cancel']]);
            $this->refuseHttp(403, fn () => $middleware->handle($request, static fn () => new Response, 'activities.classes.cancel'));
            $override = Request::create('/api/v1/activity-classes', 'POST', server: ['HTTP_X_HTTP_METHOD_OVERRIDE' => 'PUT']);
            $override->attributes->set('staff_context', ['permissions' => ['activities.classes.store']]);
            $this->refuseHttp(422, fn () => $middleware->handle($override, static fn () => new Response, 'activities.classes.store'));
            $this->assertCount($count, $connection->getQueryLog());
        } finally {
            if (! $logging) {
                $connection->disableQueryLog();
            }
        }

        $request = $this->classBoundaryRequest('activities.classes.show', '1');
        $request->attributes->set('staff_context', ['permissions' => ['activities.classes.show']]);
        $this->refuse('IDENTITY_SEED_REQUIRED', fn () => $middleware->handle($request, static fn () => new Response, 'activities.classes.show'));
        $this->assertFalse($request->attributes->has('activity_classes_target_id'));
        $this->assertTrue(app(ProvisionActivityClassesCatalogueAction::class)->execute());
        foreach (ActivityPermissions::classKeys() as $capability) {
            $request = $this->classBoundaryRequest($capability, (string) PHP_INT_MAX);
            $request->attributes->set('staff_context', ['permissions' => [$capability]]);
            $response = $middleware->handle($request, static fn () => new Response('admitted'), $capability);
            $this->assertSame('admitted', $response->getContent());
            $this->assertSame($capability === 'activities.classes.show' ? PHP_INT_MAX : null, $request->attributes->get('activity_classes_target_id'));
            $this->assertSame($capability === 'activities.classes.synchronize' ? PHP_INT_MAX : null, $request->attributes->get('activity_groups_target_id'));
        }

        foreach (['activities.classes.show', 'activities.classes.synchronize'] as $capability) {
            foreach (['0', '01', '-1', 'abc', (string) PHP_INT_MAX.'0'] as $bad) {
                $request = $this->classBoundaryRequest($capability, $bad);
                $request->attributes->set('staff_context', ['permissions' => [$capability]]);
                $this->refuseHttp(404, fn () => $middleware->handle($request, static fn () => new Response, $capability));
            }
        }
        $this->assertSame(0, DB::table('activity_classes')->count());
        $this->assertSame(0, DB::table('activity_groups')->count());
        $this->assertSame(0, DB::transactionLevel());
        $this->assertContains('activities.classes.store', $this->keys($manager));
    }

    public function test_classes_and_synchronize_privacy_suppress_queries_and_mark_error_responses(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $connection = DB::connection();
        $dispatcher = $connection->getEventDispatcher();
        $logging = $connection->logging();
        $connection->enableQueryLog();
        try {
            $before = count($connection->getQueryLog());
            foreach (['/api/v1/activity-classes', '/api/v1/activity-classes/1', '/api/v1/activity-groups/1/synchronize'] as $path) {
                $request = Request::create($path);
                $response = app(ProtectSensitiveQueries::class)->handle($request, function () use ($connection): Response {
                    $this->assertFalse($connection->logging());
                    $this->assertNull($connection->getEventDispatcher());
                    $connection->table('permissions')->where('name', 'activities.classes.index')->first();

                    return new Response;
                });
                $this->assertStringContainsString('private', (string) $response->headers->get('Cache-Control'));
                $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                $this->assertTrue($connection->logging());
                $this->assertSame($dispatcher, $connection->getEventDispatcher());
                $this->assertCount($before, $connection->getQueryLog());

                try {
                    app(ProtectSensitiveQueries::class)->handle($request, function () use ($connection): Response {
                        $this->assertFalse($connection->logging());
                        $this->assertNull($connection->getEventDispatcher());
                        $connection->table('permissions')->where('name', 'activities.classes.show')->first();
                        throw new HttpException(403);
                    });
                    $this->fail('Expected protected error.');
                } catch (HttpException $failure) {
                    $this->assertSame(403, $failure->getStatusCode());
                    $this->assertTrue($connection->logging());
                    $this->assertSame($dispatcher, $connection->getEventDispatcher());
                    $this->assertCount($before, $connection->getQueryLog());
                }

                foreach ([401, 403, 404, 409, 422, 503] as $status) {
                    $error = app(ExceptionHandler::class)->render($request, new HttpException($status));
                    $this->assertSame($status, $error->getStatusCode());
                    $this->assertStringContainsString('private', (string) $error->headers->get('Cache-Control'));
                    $this->assertStringContainsString('no-store', (string) $error->headers->get('Cache-Control'));
                    $this->assertNotNull($error->headers->get('X-Request-ID'));
                }
            }
        } finally {
            if (! $logging) {
                $connection->disableQueryLog();
            }
        }
    }

    private function classBoundaryRequest(string $capability, string $parameter): Request
    {
        $uri = match ($capability) {
            'activities.classes.show' => 'api/v1/activity-classes/{class}',
            'activities.classes.synchronize' => 'api/v1/activity-groups/{group}/synchronize',
            default => 'api/v1/activity-classes',
        };
        $method = in_array($capability, ['activities.classes.index', 'activities.classes.show'], true) ? 'GET' : 'POST';
        $request = Request::create('/'.str_replace(['{class}', '{group}'], $parameter, $uri), $method);
        $route = new Route([$method], $uri, static fn () => null);
        $route->bind($request);
        $request->setRouteResolver(static fn () => $route);

        return $request;
    }

    private function refuseHttp(int $status, callable $operation): void
    {
        try {
            $operation();
            $this->fail('Expected safe capability or target refusal.');
        } catch (HttpExceptionInterface $failure) {
            $this->assertSame($status, $failure->getStatusCode());
        }
    }

    private function legacy(bool $withFounder = true): array
    {
        $manager = Role::create(['name' => 'manager', 'guard_name' => 'web', 'is_active' => true]);
        $reception = Role::create(['name' => 'reception', 'guard_name' => 'web', 'is_active' => true]);
        $custom = Role::create(['name' => 'Synthetic Custom', 'guard_name' => 'web', 'is_active' => true]);
        $definitions = IdentityPermissions::CATALOGUE + ActivityPermissions::CATALOGUE + CustomerPermissions::CATALOGUE + FamilyPermissions::CATALOGUE + EmployeesPermissions::CATALOGUE + EmployeesPermissions::CONTRACT_CATALOGUE;
        $this->assertCount(43, $definitions);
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
        foreach (['activities.catalogue.v1', 'people.customers.v1', 'people.children_guardians.v1', 'employees.core.v1', 'employees.contracts.v1'] as $key) {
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
            'name' => 'Synthetic founder', 'username' => 'Founder.Groups',
            'email' => null, 'phone' => null, 'password' => 'synthetic-founder-password',
            'password_confirmation' => 'synthetic-founder-password',
        ]);
    }

    private function dependencySchema(): bool
    {
        return DB::transaction(function (): bool {
            app(IdentityMutex::class)->lock();

            return app(ActivitiesGroupsActivation::class)->schemaForDependencies();
        });
    }

    private function keys(Role $role): array
    {
        return $role->permissions()->orderBy('permissions.name')->pluck('permissions.name')->all();
    }

    private function marker(): ?array
    {
        $row = DB::table('identity_feature_provisions')->where('feature_key', ActivitiesGroupsActivation::FEATURE_KEY)->first();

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
            'activity_groups' => ['id'], 'activity_group_trainers' => ['id'], 'activity_group_schedules' => ['id'],
            'activity_classes' => ['id'], 'activity_class_trainers' => ['id'],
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

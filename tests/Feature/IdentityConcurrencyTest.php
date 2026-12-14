<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Actions\ProvisionActivityCatalogueAction;
use Modules\Identity\Actions\ProvisionActivityClassExceptionsCatalogueAction;
use Modules\Identity\Actions\ProvisionActivityGroupsCatalogueAction;
use Modules\Identity\Actions\ProvisionCustomerCatalogueAction;
use Modules\Identity\Actions\ProvisionEmployeesCatalogueAction;
use Modules\Identity\Actions\ProvisionEmploymentContractsCatalogueAction;
use Modules\Identity\Actions\ProvisionFamilyCatalogueAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Services\IdentityAccess;
use Modules\Identity\Services\IdentityMutex;
use Modules\Identity\Support\PermissionCatalogue;
use Modules\People\Support\FamilyPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\Support\ActivityProvisionFixtures;
use Tests\Support\ClassExceptionFixtureMigrations;

class IdentityConcurrencyTest extends IdentityDatabaseTestCase
{
    use ActivityProvisionFixtures;

    public function test_concurrent_first_seeders_produce_one_catalogue_and_explicit_grants(): void
    {
        [$first, $second] = $this->race(['mode' => 'seed'], ['mode' => 'seed']);

        $this->assertSame('ok', $first['code']);
        $this->assertSame('ok', $second['code']);
        $this->assertSame(2, Role::count());
        $this->assertSame(52, Permission::count());
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), Role::findByName('manager', 'web')->permissions()->pluck('name')->all());
        $this->assertEqualsCanonicalizing(['activities.classes.index', 'activities.classes.show', 'activities.classes.store', 'activities.classes.synchronize', 'activities.groups.index', 'activities.groups.show', 'activities.index', 'activities.show', 'people.children.index', 'people.children.show', 'people.children.store', 'people.children.update', 'people.customers.show', 'people.customers.store', 'people.customers.update', 'people.guardians.update'], Role::findByName('reception', 'web')->permissions()->pluck('name')->all());
        $this->assertSame(['activities.catalogue.v1', 'activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertSame(0, User::count());
    }

    public function test_overlapping_activity_provisions_serialize_once(): void
    {
        [$manager, $reception] = $this->legacyActivityRoles();
        [$first, $second] = $this->race(['mode' => 'provision'], ['mode' => 'provision']);
        $this->assertTrue($first['applied']);
        $this->assertFalse($second['applied']);
        $this->assertSame(1, DB::table('identity_feature_provisions')->count());
        $this->assertCount(14, $this->grantKeys($manager));
        $this->assertSame(['activities.index', 'activities.show'], $this->grantKeys($reception));
        $this->assertNotContains('identity.audit.view', $this->grantKeys($manager));
    }

    public function test_overlapping_customer_provisions_serialize_once(): void
    {
        [$manager, $reception] = $this->legacyActivityRoles();
        $this->assertTrue(app(ProvisionActivityCatalogueAction::class)->execute());
        [$first, $second] = $this->race(['mode' => 'customer-provision'], ['mode' => 'customer-provision']);
        $this->assertTrue($first['applied']);
        $this->assertFalse($second['applied']);
        $this->assertSame(['activities.catalogue.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertCount(17, $this->grantKeys($manager));
        $this->assertSame(['activities.index', 'activities.show', 'people.customers.show', 'people.customers.store', 'people.customers.update'], $this->grantKeys($reception));
        $this->assertNotContains('identity.audit.view', $this->grantKeys($manager));
        $reception->fresh()->revokePermissionTo(Permission::findByName('people.customers.update', 'web'));
        $this->assertFalse(app(ProvisionCustomerCatalogueAction::class)->execute());
        $this->assertNotContains('people.customers.update', $this->grantKeys($reception));
    }

    public function test_overlapping_family_provisions_serialize_once(): void
    {
        [$manager, $reception] = $this->legacyActivityRoles();
        $this->assertTrue(app(ProvisionActivityCatalogueAction::class)->execute());
        $this->assertTrue(app(ProvisionCustomerCatalogueAction::class)->execute());
        $managerBefore = $this->grantKeys($manager);
        $receptionBefore = $this->grantKeys($reception);
        [$first, $second] = $this->race(['mode' => 'family-provision'], ['mode' => 'family-provision']);
        $this->assertTrue($first['applied']);
        $this->assertFalse($second['applied']);
        $this->assertSame(['activities.catalogue.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertEqualsCanonicalizing([...$managerBefore, ...FamilyPermissions::keys()], $this->grantKeys($manager));
        $this->assertEqualsCanonicalizing([...$receptionBefore, ...FamilyPermissions::RECEPTION], $this->grantKeys($reception));
        $this->assertNotContains('identity.audit.view', $this->grantKeys($manager));
        $reception->fresh()->revokePermissionTo(Permission::findByName('people.children.update', 'web'));
        $this->assertFalse(app(ProvisionFamilyCatalogueAction::class)->execute());
        $this->assertNotContains('people.children.update', $this->grantKeys($reception));
    }

    public function test_provision_and_routine_seed_serialize_without_replacing_grants(): void
    {
        [$manager, $reception] = $this->legacyActivityRoles();
        [$first, $second] = $this->race(['mode' => 'provision'], ['mode' => 'seed']);
        $this->assertTrue($first['applied']);
        $this->assertSame('ok', $second['code']);
        $this->assertSame(1, DB::table('identity_feature_provisions')->count());
        $this->assertCount(14, $this->grantKeys($manager));
        $this->assertSame(['activities.index', 'activities.show'], $this->grantKeys($reception));
    }

    public function test_activity_revocation_after_provision_and_before_replay_both_win(): void
    {
        [$manager] = $this->legacyActivityRoles();
        $actor = User::factory()->create();
        $actor->syncRoles([$manager]);
        $change = ['mode' => 'access', 'actor' => $actor->id, 'permission' => 'identity.roles.update',
            'change' => 'revoke-activity', 'target' => $manager->id];
        [$first, $second] = $this->race(['mode' => 'provision'], $change);
        $this->assertTrue($first['applied']);
        $this->assertSame('ok', $second['code']);
        $this->assertNotContains('activities.store', $this->grantKeys($manager));
        $marker = (array) DB::table('identity_feature_provisions')->sole();

        $manager->fresh()->givePermissionTo(Permission::findByName('activities.store', 'web'));
        [$first, $second] = $this->race($change, ['mode' => 'provision']);
        $this->assertSame('ok', $first['code']);
        $this->assertFalse($second['applied']);
        $this->assertNotContains('activities.store', $this->grantKeys($manager));
        $this->assertSame($marker, (array) DB::table('identity_feature_provisions')->sole());
        $this->assertFalse(app(ProvisionActivityCatalogueAction::class)->execute());
    }

    #[DataProvider('provisionOutcomes')]
    public function test_shared_native_permission_cache_repopulated_before_provision_outcome_is_evicted(bool $commit): void
    {
        [$manager] = $this->legacyActivityRoles();
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-race-'.bin2hex(random_bytes(12));
        $cache = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-provision-cache-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($cache, 0700));
        $common = ['barrier' => $barrier, 'cache_directory' => $cache];
        $probe = function () use ($common, $manager): array {
            $process = $this->worker(['mode' => 'provision-cache-probe', 'hold' => false, 'target' => $manager->id] + $common);
            $this->assertSame(0, $process->run());
            $result = $this->event($process, 'result');
            $this->assertNotNull($result);
            $this->assertSame('ok', $result['code']);

            return $result;
        };
        $writer = $this->worker(['mode' => 'provision', 'hold' => true, 'fault_marker' => ! $commit] + $common);
        try {
            $warm = $probe();
            $this->assertFalse($warm['cachedBefore']);
            $this->assertTrue($warm['cachedAfter']);
            $this->assertFalse($warm['granted']);
            $writer->start();
            $this->awaitEvent($writer, 'ready');
            $this->awaitEvent($writer, 'held');
            $during = $probe();
            $this->assertFalse($during['cachedBefore'], 'Native grants must evict the old cache before commit.');
            $this->assertTrue($during['cachedAfter']);
            $this->assertFalse($during['granted'], 'Observer reads the old committed grant set during the transaction.');
            file_put_contents($barrier, 'release');
            $this->assertSame($commit ? 0 : 10, $writer->wait());
            $outcome = $this->event($writer, 'result');
            $this->assertSame($commit ? 'ok' : 'unexpected-query', $outcome['code']);
            if (! $commit) {
                $this->assertSame(1062, $outcome['native_code']);
            }
            $after = $probe();
            $this->assertFalse($after['cachedBefore'], 'Post-outcome eviction removes independently repopulated old cache.');
            $this->assertTrue($after['cachedAfter']);
            $this->assertSame($commit, $after['granted']);
            $this->assertSame($commit ? 1 : 0, DB::table('identity_feature_provisions')->count());
        } finally {
            file_put_contents($barrier, 'release');
            if ($writer->isRunning()) {
                $writer->stop(2);
            }
            unlink($barrier);
            if (is_dir($cache) && ! is_link($cache)) {
                File::deleteDirectory($cache);
            }
        }
    }

    #[DataProvider('provisionOutcomes')]
    public function test_family_shared_native_permission_cache_repopulated_before_provision_outcome_is_evicted(bool $commit): void
    {
        [$manager] = $this->legacyActivityRoles();
        $this->assertTrue(app(ProvisionActivityCatalogueAction::class)->execute());
        $this->assertTrue(app(ProvisionCustomerCatalogueAction::class)->execute());
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-race-'.bin2hex(random_bytes(12));
        $cache = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-provision-cache-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($cache, 0700));
        $common = ['barrier' => $barrier, 'cache_directory' => $cache];
        $probe = function () use ($common, $manager): array {
            $process = $this->worker(['mode' => 'provision-cache-probe', 'permission' => 'people.children.store', 'hold' => false, 'target' => $manager->id] + $common);
            $this->assertSame(0, $process->run());
            $result = $this->event($process, 'result');
            $this->assertNotNull($result);
            $this->assertSame('ok', $result['code']);

            return $result;
        };
        $writer = $this->worker(['mode' => 'family-provision', 'hold' => true, 'fault_marker' => ! $commit] + $common);
        try {
            $warm = $probe();
            $this->assertFalse($warm['cachedBefore']);
            $this->assertTrue($warm['cachedAfter']);
            $this->assertFalse($warm['granted']);
            $writer->start();
            $this->awaitEvent($writer, 'ready');
            $this->awaitEvent($writer, 'held');
            $during = $probe();
            $this->assertFalse($during['cachedBefore'], 'Native grants must evict the old cache before commit.');
            $this->assertTrue($during['cachedAfter']);
            $this->assertFalse($during['granted'], 'Observer reads the old committed grant set during the transaction.');
            file_put_contents($barrier, 'release');
            $this->assertSame($commit ? 0 : 10, $writer->wait());
            $outcome = $this->event($writer, 'result');
            $this->assertSame($commit ? 'ok' : 'unexpected-query', $outcome['code']);
            if (! $commit) {
                $this->assertSame(1062, $outcome['native_code']);
            }
            $after = $probe();
            $this->assertFalse($after['cachedBefore'], 'Post-outcome eviction removes independently repopulated old cache.');
            $this->assertTrue($after['cachedAfter']);
            $this->assertSame($commit, $after['granted']);
            $this->assertSame($commit ? 3 : 2, DB::table('identity_feature_provisions')->count());
        } finally {
            file_put_contents($barrier, 'release');
            if ($writer->isRunning()) {
                $writer->stop(2);
            }
            unlink($barrier);
            if (is_dir($cache) && ! is_link($cache)) {
                File::deleteDirectory($cache);
            }
        }
    }

    public function test_overlapping_employees_provisions_serialize_once(): void
    {
        [$manager, $reception] = $this->legacyEmployeesRoles();
        $managerBefore = $this->grantKeys($manager);
        $receptionBefore = $this->grantKeys($reception);
        [$first, $second] = $this->race(['mode' => 'employees-provision'], ['mode' => 'employees-provision']);
        $this->assertTrue($first['applied']);
        $this->assertFalse($second['applied']);
        $this->assertEqualsCanonicalizing([...$managerBefore, ...EmployeesPermissions::keys()], $this->grantKeys($manager));
        $this->assertSame($receptionBefore, $this->grantKeys($reception));
        $this->assertSame(1, DB::table('identity_feature_provisions')->where('feature_key', 'employees.core.v1')->count());
    }

    public function test_overlapping_contract_provisions_serialize_once(): void
    {
        [$manager, $reception] = $this->legacyEmployeesRoles();
        $this->assertTrue(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $managerBefore = $this->grantKeys($manager);
        $receptionBefore = $this->grantKeys($reception);
        $this->assertSame([], array_values(array_intersect($managerBefore, EmployeesPermissions::contractKeys())));
        [$first, $second] = $this->race(['mode' => 'contracts-provision'], ['mode' => 'contracts-provision']);
        $this->assertTrue($first['applied']);
        $this->assertFalse($second['applied']);
        $this->assertEqualsCanonicalizing([...$managerBefore, ...EmployeesPermissions::contractKeys()], $this->grantKeys($manager));
        $this->assertSame($receptionBefore, $this->grantKeys($reception));
        $this->assertSame(1, DB::table('identity_feature_provisions')->where('feature_key', 'employees.contracts.v1')->count());
    }

    public function test_employee_grant_revocation_after_activation_and_before_replay_wins(): void
    {
        [$manager, , $founder] = $this->legacyEmployeesRoles();
        $change = ['mode' => 'access', 'actor' => $founder->id, 'permission' => 'identity.roles.update',
            'change' => 'revoke-employee-job', 'target' => $manager->id];
        [$first, $second] = $this->race(['mode' => 'employees-provision'], $change);
        $this->assertTrue($first['applied']);
        $this->assertSame('ok', $second['code']);
        $this->assertNotContains('employees.jobs.delete', $this->grantKeys($manager));
        $marker = (array) DB::table('identity_feature_provisions')->where('feature_key', 'employees.core.v1')->sole();

        $manager->fresh()->givePermissionTo('employees.jobs.delete');
        [$first, $second] = $this->race($change, ['mode' => 'employees-provision']);
        $this->assertSame('ok', $first['code']);
        $this->assertFalse($second['applied']);
        $this->assertNotContains('employees.jobs.delete', $this->grantKeys($manager));
        $this->assertSame($marker, (array) DB::table('identity_feature_provisions')->where('feature_key', 'employees.core.v1')->sole());
    }

    private function legacyEmployeesRoles(): array
    {
        [$manager, $reception] = $this->legacyActivityRoles();
        $this->assertTrue(app(ProvisionActivityCatalogueAction::class)->execute());
        $this->assertTrue(app(ProvisionCustomerCatalogueAction::class)->execute());
        $this->assertTrue(app(ProvisionFamilyCatalogueAction::class)->execute());
        $founder = User::factory()->create(['is_active' => true]);
        $this->assertSame(1, (int) $founder->id);
        $founder->syncRoles([$manager]);

        return [$manager, $reception, $founder];
    }

    #[DataProvider('provisionOutcomes')]
    public function test_employees_shared_native_permission_cache_repopulated_before_provision_outcome_is_evicted(bool $commit): void
    {
        [$manager] = $this->legacyEmployeesRoles();
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-race-'.bin2hex(random_bytes(12));
        $cache = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-provision-cache-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($cache, 0700));
        $common = ['barrier' => $barrier, 'cache_directory' => $cache];
        $probe = function () use ($common, $manager): array {
            $process = $this->worker(['mode' => 'provision-cache-probe', 'permission' => 'employees.jobs.delete', 'hold' => false, 'target' => $manager->id] + $common);
            $this->assertSame(0, $process->run());
            $result = $this->event($process, 'result');
            $this->assertNotNull($result);
            $this->assertSame('ok', $result['code']);

            return $result;
        };
        $writer = $this->worker(['mode' => 'employees-provision', 'hold' => true, 'fault_marker' => ! $commit] + $common);
        try {
            $warm = $probe();
            $this->assertFalse($warm['cachedBefore']);
            $this->assertTrue($warm['cachedAfter']);
            $this->assertFalse($warm['granted']);
            $writer->start();
            $this->awaitEvent($writer, 'ready');
            $this->awaitEvent($writer, 'held');
            $during = $probe();
            $this->assertFalse($during['cachedBefore'], 'Native grants must evict the old cache before commit.');
            $this->assertTrue($during['cachedAfter']);
            $this->assertFalse($during['granted'], 'Observer reads the old committed grant set during the transaction.');
            file_put_contents($barrier, 'release');
            $this->assertSame($commit ? 0 : 10, $writer->wait());
            $outcome = $this->event($writer, 'result');
            $this->assertSame($commit ? 'ok' : 'unexpected-query', $outcome['code']);
            if (! $commit) {
                $this->assertSame(1062, $outcome['native_code']);
            }
            $after = $probe();
            $this->assertFalse($after['cachedBefore'], 'Post-outcome eviction removes independently repopulated old cache.');
            $this->assertTrue($after['cachedAfter']);
            $this->assertSame($commit, $after['granted']);
            $this->assertSame($commit ? 4 : 3, DB::table('identity_feature_provisions')->count());
        } finally {
            file_put_contents($barrier, 'release');
            if ($writer->isRunning()) {
                $writer->stop(2);
            }
            unlink($barrier);
            if (is_dir($cache) && ! is_link($cache)) {
                File::deleteDirectory($cache);
            }
        }
    }

    #[DataProvider('classProvisionContenders')]
    public function test_overlapping_classes_provision_and_seed_serialize_once(string $contender): void
    {
        [$manager, $reception] = $this->legacyGroupsRoles();
        $managerBefore = $this->grantKeys($manager);
        $receptionBefore = $this->grantKeys($reception);
        $this->assertSame([], array_values(array_intersect($managerBefore, ActivityPermissions::classKeys())));
        [$first, $second] = $this->race(['mode' => 'classes-provision'], ['mode' => $contender]);
        $this->assertTrue($first['applied']);
        $this->assertSame('ok', $second['code']);
        if ($contender === 'classes-provision') {
            $this->assertFalse($second['applied']);
        }
        $this->assertEqualsCanonicalizing([...$managerBefore, ...ActivityPermissions::classKeys()], $this->grantKeys($manager));
        $this->assertEqualsCanonicalizing([...$receptionBefore, ...ActivityPermissions::CLASS_RECEPTION], $this->grantKeys($reception));
        $this->assertSame(1, DB::table('identity_feature_provisions')->where('feature_key', 'activities.classes.v1')->count());
    }

    public static function classProvisionContenders(): array
    {
        return [['classes-provision'], ['seed']];
    }

    private function legacyGroupsRoles(): array
    {
        [$manager, $reception, $founder] = $this->legacyEmployeesRoles();
        $this->assertTrue(app(ProvisionEmployeesCatalogueAction::class)->execute());
        $this->assertTrue(app(ProvisionEmploymentContractsCatalogueAction::class)->execute());
        $this->assertTrue(app(ProvisionActivityGroupsCatalogueAction::class)->execute());

        return [$manager, $reception, $founder];
    }

    #[DataProvider('provisionOutcomes')]
    public function test_classes_shared_native_permission_cache_repopulated_before_provision_outcome_is_evicted(bool $commit): void
    {
        [$manager] = $this->legacyGroupsRoles();
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-race-'.bin2hex(random_bytes(12));
        $cache = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-provision-cache-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($cache, 0700));
        $common = ['barrier' => $barrier, 'cache_directory' => $cache];
        $probe = function () use ($common, $manager): array {
            $process = $this->worker(['mode' => 'provision-cache-probe', 'permission' => 'activities.classes.store', 'hold' => false, 'target' => $manager->id] + $common);
            $this->assertSame(0, $process->run());
            $result = $this->event($process, 'result');
            $this->assertNotNull($result);
            $this->assertSame('ok', $result['code']);

            return $result;
        };
        $writer = $this->worker(['mode' => 'classes-provision', 'hold' => true, 'fault_marker' => ! $commit] + $common);
        try {
            $warm = $probe();
            $this->assertFalse($warm['cachedBefore']);
            $this->assertTrue($warm['cachedAfter']);
            $this->assertFalse($warm['granted']);
            $writer->start();
            $this->awaitEvent($writer, 'ready');
            $this->awaitEvent($writer, 'held');
            $during = $probe();
            $this->assertFalse($during['cachedBefore'], 'Native grants must evict the old cache before commit.');
            $this->assertTrue($during['cachedAfter']);
            $this->assertFalse($during['granted'], 'Observer reads the old committed grant set during the transaction.');
            file_put_contents($barrier, 'release');
            $this->assertSame($commit ? 0 : 10, $writer->wait());
            $outcome = $this->event($writer, 'result');
            $this->assertSame($commit ? 'ok' : 'unexpected-query', $outcome['code']);
            if (! $commit) {
                $this->assertSame(1062, $outcome['native_code']);
            }
            $after = $probe();
            $this->assertFalse($after['cachedBefore'], 'Post-outcome eviction removes independently repopulated old cache.');
            $this->assertTrue($after['cachedAfter']);
            $this->assertSame($commit, $after['granted']);
            $this->assertSame($commit ? 7 : 6, DB::table('identity_feature_provisions')->count());
        } finally {
            file_put_contents($barrier, 'release');
            if ($writer->isRunning()) {
                $writer->stop(2);
            }
            unlink($barrier);
            if (is_dir($cache) && ! is_link($cache)) {
                File::deleteDirectory($cache);
            }
        }
    }

    public function test_concurrent_first_full_seeders_create_one_exception_marker_and_exact_defaults(): void
    {
        $this->migrateClassExceptions();
        [$first, $second] = $this->race(['mode' => 'seed'], ['mode' => 'seed']);

        $this->assertSame('ok', $first['code']);
        $this->assertSame('ok', $second['code']);
        $this->assertSame(2, Role::count());
        $this->assertSame(56, Permission::count());
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(), $this->grantKeys(Role::findByName('manager', 'web')));
        $this->assertEqualsCanonicalizing(['activities.classes.index', 'activities.classes.show', 'activities.classes.store', 'activities.classes.synchronize', 'activities.groups.index', 'activities.groups.show', 'activities.index', 'activities.show', 'people.children.index', 'people.children.show', 'people.children.store', 'people.children.update', 'people.customers.show', 'people.customers.store', 'people.customers.update', 'people.guardians.update'], $this->grantKeys(Role::findByName('reception', 'web')));
        $this->assertSame(['activities.catalogue.v1', 'activities.class-exceptions.v1', 'activities.classes.v1', 'activities.groups.v1', 'employees.contracts.v1', 'employees.core.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
        $this->assertSame(0, User::count());
        $this->assertSame(0, DB::table('model_has_permissions')->count());
        $this->assertCount(9, EmployeesActivation::targetEssential());
    }

    #[DataProvider('classExceptionsProvisionContenders')]
    public function test_overlapping_class_exceptions_provision_and_seed_serialize_once(string $firstMode, string $secondMode): void
    {
        [$manager, $reception] = $this->legacyClassExceptionsRoles();
        $managerBefore = $this->grantKeys($manager);
        $receptionBefore = $this->grantKeys($reception);
        $custom = Role::create(['name' => 'Synthetic F04 race custom', 'guard_name' => 'web', 'is_active' => true]);
        $custom->givePermissionTo('activities.index');
        $customBefore = $this->grantKeys($custom);
        $aliases = Permission::orderBy('id')->pluck('alias_name', 'name')->all();

        $this->assertSame([], array_values(array_intersect($managerBefore, ActivityPermissions::exceptionKeys())));
        [$first, $second] = $this->race(['mode' => $firstMode], ['mode' => $secondMode]);
        $this->assertSame('ok', $first['code']);
        $this->assertSame('ok', $second['code']);
        if ($firstMode === 'class-exceptions-provision') {
            $this->assertTrue($first['applied']);
            if ($secondMode === 'class-exceptions-provision') {
                $this->assertFalse($second['applied']);
            }
        } else {
            $this->assertTrue($second['applied']);
        }
        $this->assertEqualsCanonicalizing([...$managerBefore, ...ActivityPermissions::exceptionKeys()], $this->grantKeys($manager));
        $this->assertSame($receptionBefore, $this->grantKeys($reception));
        $this->assertSame($customBefore, $this->grantKeys($custom));
        $this->assertSame($aliases, Permission::orderBy('id')->pluck('alias_name', 'name')->all());
        $this->assertSame(1, DB::table('identity_feature_provisions')->where('feature_key', 'activities.class-exceptions.v1')->count());

        $manager->fresh()->revokePermissionTo('activities.classes.cancel');
        $this->assertFalse(app(ProvisionActivityClassExceptionsCatalogueAction::class)->execute());
        $this->assertNotContains('activities.classes.cancel', $this->grantKeys($manager));
    }

    public static function classExceptionsProvisionContenders(): array
    {
        return [
            ['class-exceptions-provision', 'class-exceptions-provision'],
            ['class-exceptions-provision', 'seed'],
            ['seed', 'class-exceptions-provision'],
        ];
    }

    private function migrateClassExceptions(): void
    {
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => ClassExceptionFixtureMigrations::EXCEPTIONS]), Artisan::output());
        $this->assertSame(25, DB::table('migrations')->count());
    }

    private function legacyClassExceptionsRoles(): array
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $manager = Role::findByName('manager', 'web');
        $reception = Role::findByName('reception', 'web');
        $founder = User::factory()->create(['is_active' => true]);
        $this->assertSame(1, (int) $founder->id);
        $founder->syncRoles([$manager]);
        $this->migrateClassExceptions();
        app(SeedIdentityCatalogueAction::class)->execute();
        $this->assertSame(56, Permission::count());
        $this->assertCount(52, $this->grantKeys($manager));
        $this->assertSame(0, DB::table('identity_feature_provisions')->where('feature_key', 'activities.class-exceptions.v1')->count());

        return [$manager, $reception];
    }

    #[DataProvider('provisionOutcomes')]
    public function test_class_exceptions_shared_native_permission_cache_repopulated_before_provision_outcome_is_evicted(bool $commit): void
    {
        [$manager] = $this->legacyClassExceptionsRoles();
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-race-'.bin2hex(random_bytes(12));
        $cache = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-provision-cache-'.bin2hex(random_bytes(12));
        $this->assertTrue(mkdir($cache, 0700));
        $common = ['barrier' => $barrier, 'cache_directory' => $cache];
        $probe = function () use ($common, $manager): array {
            $process = $this->worker(['mode' => 'provision-cache-probe', 'permission' => 'activities.classes.cancel', 'hold' => false, 'target' => $manager->id] + $common);
            $this->assertSame(0, $process->run());
            $result = $this->event($process, 'result');
            $this->assertNotNull($result);
            $this->assertSame('ok', $result['code']);

            return $result;
        };
        $writer = $this->worker(['mode' => 'class-exceptions-provision', 'hold' => true, 'fault_marker' => ! $commit] + $common);
        try {
            $warm = $probe();
            $this->assertFalse($warm['cachedBefore']);
            $this->assertTrue($warm['cachedAfter']);
            $this->assertFalse($warm['granted']);
            $writer->start();
            $this->awaitEvent($writer, 'ready');
            $this->awaitEvent($writer, 'held');
            $during = $probe();
            $this->assertFalse($during['cachedBefore'], 'Native grants must evict the old cache before commit.');
            $this->assertTrue($during['cachedAfter']);
            $this->assertFalse($during['granted'], 'Observer reads the old committed grant set during the transaction.');
            file_put_contents($barrier, 'release');
            $this->assertSame($commit ? 0 : 10, $writer->wait());
            $outcome = $this->event($writer, 'result');
            $this->assertSame($commit ? 'ok' : 'unexpected-query', $outcome['code']);
            if (! $commit) {
                $this->assertSame(1062, $outcome['native_code']);
            }
            $after = $probe();
            $this->assertFalse($after['cachedBefore'], 'Post-outcome eviction removes independently repopulated old cache.');
            $this->assertTrue($after['cachedAfter']);
            $this->assertSame($commit, $after['granted']);
            $this->assertSame($commit ? 8 : 7, DB::table('identity_feature_provisions')->count());
        } finally {
            file_put_contents($barrier, 'release');
            if ($writer->isRunning()) {
                $writer->stop(2);
            }
            unlink($barrier);
            if (is_dir($cache) && ! is_link($cache)) {
                File::deleteDirectory($cache);
            }
        }
    }

    public static function provisionOutcomes(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('founderNames')]
    public function test_overlapping_founder_commands_commit_only_one_id_one(string $secondName): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();

        [$first, $second] = $this->race(
            ['mode' => 'bootstrap', 'username' => 'Founder.A'],
            ['mode' => 'bootstrap', 'username' => $secondName],
        );

        $this->assertSame('ok', $first['code']);
        $this->assertSame('existing-user', $second['code']);
        $founder = User::sole();
        $this->assertSame(1, $founder->id);
        $this->assertTrue($founder->is_active);
        $this->assertSame('Founder.A', $founder->username);
        $this->assertSame(['manager'], $founder->roles()->pluck('name')->all());
        $this->assertSame(1, DB::table('model_has_roles')->count());
        $this->assertSame(0, DB::table('model_has_permissions')->count());
        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), $founder->getAllPermissions()->pluck('name')->all());
    }

    public static function founderNames(): array
    {
        return [['Founder.B'], ['Founder.A']];
    }

    #[DataProvider('uniqueRaces')]
    public function test_real_concurrent_duplicate_constraints(array $firstData, array $secondData, string $index): void
    {
        [$first, $second] = $this->race(
            ['mode' => 'unique', 'attributes' => $firstData + ['is_active' => false]],
            ['mode' => 'unique', 'attributes' => $secondData],
        );

        $this->assertSame('ok', $first['code']);
        $this->assertSame('duplicate', $second['code']);
        $this->assertSame($index, $second['index']);
        $this->assertSame(1, User::count());
    }

    public static function uniqueRaces(): array
    {
        return [
            [['username' => 'Exact.Name'], ['username' => 'Exact.Name'], 'users_username_unique'],
            [['email' => 'Ahmed@Gmail.com'], ['email' => 'ahmed@gmail.com'], 'users_email_unique'],
            [['phone' => '00012345678'], ['phone' => '00012345678'], 'users_phone_unique'],
        ];
    }

    public function test_concurrent_grant_change_and_deactivation_cannot_strand_administration(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();
        $manager = Role::findByName('manager', 'web');
        $founder = User::factory()->create();
        $founder->syncRoles([$manager]);
        $manager->revokePermissionTo(Permission::where('name', 'identity.users.view')->sole());

        $roleA = Role::create(['name' => 'custom-a', 'guard_name' => 'web']);
        $roleB = Role::create(['name' => 'custom-b', 'guard_name' => 'web']);
        $permissions = Permission::whereIn('name', EmployeesActivation::targetEssential())->get();
        $roleA->syncPermissions($permissions);
        $roleB->syncPermissions($permissions);
        $a = User::factory()->create();
        $a->syncRoles([$roleA]);
        $b = User::factory()->create();
        $b->syncRoles([$roleB]);
        $this->linkEmployeeForViability($a);
        $this->linkEmployeeForViability($b);

        // A separately authorized operator stays able to attempt both mutations but is not viable.
        $operatorRole = Role::create(['name' => 'operator', 'guard_name' => 'web']);
        $operatorRole->syncPermissions(Permission::whereIn('name', ['identity.roles.update', 'identity.users.update'])->get());
        $operator = User::factory()->create();
        $operator->syncRoles([$operatorRole]);

        [$first, $second] = $this->race(
            ['mode' => 'access', 'actor' => $operator->id, 'permission' => 'identity.roles.update', 'change' => 'revoke', 'target' => $roleA->id],
            ['mode' => 'access', 'actor' => $operator->id, 'permission' => 'identity.users.update', 'change' => 'deactivate', 'target' => $b->id],
        );

        $this->assertSame('ok', $first['code']);
        $this->assertSame('IDENTITY_LAST_ADMIN', $second['code']);
        $this->assertSame(409, $second['status']);
        $this->assertFalse(app(IdentityAccess::class)->allows($a->id, 'identity.users.view'));
        $this->assertTrue($b->fresh()->is_active);
        $this->assertTrue(DB::transaction(function () use ($b): bool {
            app(IdentityMutex::class)->lock();

            return app(IdentityAccess::class)->currentHasAll(EmployeesActivation::targetEssential(), $b->id, requireEmployeeLink: true);
        }));
    }

    /**
     * The first worker holds a real transaction at a test-only barrier. The second
     * starts a separate connection and is observed executing the contested SQL
     * on MySQL before the first worker is released. No parent transaction or sleep-only race.
     */
    private function race(array $first, array $second): array
    {
        $barrier = sys_get_temp_dir().DIRECTORY_SEPARATOR.'identity-race-'.bin2hex(random_bytes(12));
        $a = $this->worker($first + ['hold' => true, 'barrier' => $barrier]);
        $b = $this->worker($second + ['hold' => false, 'barrier' => $barrier]);

        try {
            $a->start();
            $firstReady = $this->awaitEvent($a, 'ready');
            $this->awaitEvent($a, 'held');

            $b->start();
            $secondReady = $this->awaitEvent($b, 'ready');
            $this->awaitEvent($b, 'attempt');

            $this->assertNotSame($firstReady['connection_id'], $secondReady['connection_id']);
            $this->assertNotSame((int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id, $secondReady['connection_id']);
            $this->awaitContestedQuery($b, $secondReady['connection_id'], $second['mode']);
            $this->assertTrue($a->isRunning(), 'The first transaction must still be held.');

            file_put_contents($barrier, 'release');
            $firstExit = $a->wait();
            $secondExit = $b->wait();
            $firstResult = $this->event($a, 'result');
            $secondResult = $this->event($b, 'result');
            $this->assertNotNull($firstResult, 'First process did not return a safe result.');
            $this->assertNotNull($secondResult, 'Second process did not return a safe result.');
            $this->assertSame(0, $firstExit, json_encode($firstResult));
            $this->assertSame($secondResult['code'] === 'ok' ? 0 : ($second['mode'] === 'bootstrap' ? 1 : 10), $secondExit, json_encode($secondResult));

            return [$firstResult, $secondResult];
        } finally {
            // Release and terminate only these synthetic workers, even after failed assertions.
            file_put_contents($barrier, 'release');
            if ($a->isRunning()) {
                $a->stop(2);
            }
            if ($b->isRunning()) {
                $b->stop(2);
            }
            unlink($barrier);
        }
    }

    private function worker(array $data): Process
    {
        $connection = DB::connection();

        return new Process(
            [PHP_BINARY, base_path('tests/Support/identity-worker.php')],
            base_path(),
            [
                'APP_ENV' => 'testing',
                'DB_CONNECTION' => 'mysql',
                'DB_HOST' => (string) $connection->getConfig('host'),
                'DB_PORT' => (string) $connection->getConfig('port'),
                'DB_DATABASE' => 'kids_area_test',
                'DB_USERNAME' => 'kids_area_ci',
                'DB_PASSWORD' => (string) $connection->getConfig('password'),
                'DB_URL' => '',
                'CACHE_STORE' => 'array',
                'SESSION_DRIVER' => 'array',
                'QUEUE_CONNECTION' => 'sync',
            ],
            json_encode($data, JSON_THROW_ON_ERROR),
            25,
        );
    }

    private function event(Process $process, string $event): ?array
    {
        foreach (explode(PHP_EOL, $process->getOutput()) as $line) {
            $data = json_decode($line, true);
            if (is_array($data) && ($data['event'] ?? null) === $event) {
                return $data;
            }
        }

        return null;
    }

    private function awaitEvent(Process $process, string $event): array
    {
        $deadline = microtime(true) + 8;
        do {
            $process->checkTimeout();
            if (($result = $this->event($process, $event)) !== null) {
                return $result;
            }
            if (! $process->isRunning()) {
                break;
            }
            usleep(20000);
        } while (microtime(true) < $deadline);

        $this->fail('Worker did not reach '.$event.': '.json_encode($this->event($process, 'result')));
    }

    private function awaitContestedQuery(Process $process, int $connectionId, string $mode): void
    {
        $deadline = microtime(true) + 5;
        do {
            if (! $process->isRunning()) {
                break;
            }

            // MySQL allows an unprivileged account to inspect its own sessions.
            foreach (DB::select('SHOW FULL PROCESSLIST') as $entry) {
                $row = array_change_key_case((array) $entry);
                if ((int) $row['id'] !== $connectionId || ! in_array($row['command'], ['Query', 'Execute'], true)) {
                    continue;
                }

                $query = strtolower(str_replace(chr(96), '', (string) $row['info']));
                $contested = match ($mode) {
                    'seed' => str_starts_with($query, 'insert into roles'),
                    'unique' => str_starts_with($query, 'insert into users'),
                    'access', 'bootstrap', 'provision', 'customer-provision', 'family-provision', 'employees-provision', 'contracts-provision', 'classes-provision', 'class-exceptions-provision' => str_contains($query, 'from roles') && str_contains($query, 'for update'),
                };
                if ($contested) {
                    $this->assertTrue($process->isRunning());

                    return;
                }
            }

            usleep(20000);
        } while (microtime(true) < $deadline);

        $this->fail('Second independent MySQL connection was not observed executing the contested query while the first transaction was held.');
    }
}

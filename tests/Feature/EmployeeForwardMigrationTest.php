<?php

namespace Tests\Feature;

use App\Services\Images\NormalizedImage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Models\User;
use Modules\Identity\Services\Avatar\AvatarStorage;
use Modules\Identity\Services\Avatar\NormalizedAvatar;
use Modules\Identity\Support\IdentityPermissions;
use Modules\People\Services\Photos\ChildPhotoStorage;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;
use Tests\Support\AvatarFixtures;

class EmployeeForwardMigrationTest extends IdentityDatabaseTestCase
{
    private const EMPLOYEE_MIGRATIONS = [
        'Modules/Employees/database/migrations/2026_11_30_000014_create_jobs_table.php',
        'Modules/Employees/database/migrations/2026_11_30_000015_create_employees_table.php',
    ];

    private const ORDERS = [
        'activities' => ['id'],
        'children' => ['id'],
        'customers' => ['id'],
        'guardians' => ['id'],
        'identity_feature_provisions' => ['feature_key'],
        'identity_login_throttles' => ['scope', 'key_digest'],
        'migrations' => ['id'],
        'model_has_permissions' => ['permission_id', 'model_type', 'model_id'],
        'model_has_roles' => ['role_id', 'model_type', 'model_id'],
        'permissions' => ['id'],
        'role_has_permissions' => ['role_id', 'permission_id'],
        'roles' => ['id'],
        'sessions' => ['id'],
        'users' => ['id'],
    ];

    private ?string $avatarRoot = null;

    private ?string $avatarKey = null;

    private ?string $childRoot = null;

    private ?string $childKey = null;

    protected function fixtureMigrationPaths(): array
    {
        // Historical thirteen-migration baseline; never use the live aggregate
        // catalogue or the current seeder to manufacture legacy expectations.
        return [
            'Modules/Identity/database/migrations/2026_11_25_000001_create_users_table.php',
            'Modules/Identity/database/migrations/2026_11_25_000002_create_permission_tables.php',
            'Modules/Identity/database/migrations/2026_11_25_000003_enforce_single_staff_role.php',
            'Modules/Identity/database/migrations/2026_11_25_000004_add_auth_version_to_users.php',
            'Modules/Identity/database/migrations/2026_11_25_000005_create_sessions_table.php',
            'Modules/Identity/database/migrations/2026_11_25_000006_create_identity_login_throttles_table.php',
            'Modules/Identity/database/migrations/2026_11_25_000007_add_avatar_key_to_users.php',
            'Modules/Identity/database/migrations/2026_11_26_000008_remove_alias_name_from_roles.php',
            'Modules/Identity/database/migrations/2026_11_26_000009_create_identity_feature_provisions_table.php',
            'Modules/Activities/database/migrations/2026_11_26_000010_create_activities_table.php',
            'Modules/People/database/migrations/2026_11_28_000011_create_customers_table.php',
            'Modules/People/database/migrations/2026_11_29_000012_create_guardians_table.php',
            'Modules/People/database/migrations/2026_11_29_000013_create_children_table.php',
        ];
    }

    public function test_employee_forward_migration_preserves_the_populated_thirteen_migration_baseline(): void
    {
        $this->assertSame('3306', (string) DB::connection()->getConfig('port'));
        $this->assertEmpty(DB::connection()->getConfig('unix_socket'));
        $this->assertSame(array_keys(self::ORDERS), $this->tables());
        $this->assertFalse(Schema::hasTable('jobs'));
        $this->assertFalse(Schema::hasTable('employees'));
        $this->assertSame(
            array_map(static fn (string $path): string => basename($path, '.php'), $this->fixtureMigrationPaths()),
            DB::table('migrations')->orderBy('id')->pluck('migration')->all(),
        );
        foreach (array_keys(self::ORDERS) as $table) {
            if ($table !== 'migrations') {
                $this->assertSame(0, DB::table($table)->count());
            }
        }

        $this->populateHistoricalFixture();
        $this->avatarRoot = sys_get_temp_dir().'/kids-employees-forward-'.bin2hex(random_bytes(10));
        $this->assertTrue(mkdir($this->avatarRoot, 0700));
        config()->set('filesystems.disks.identity-avatars.root', $this->avatarRoot);
        Storage::forgetDisk('identity-avatars');
        $bytes = AvatarFixtures::image('png');
        $storage = app(AvatarStorage::class);
        $this->avatarKey = $storage->stage(new NormalizedAvatar('png', $bytes));
        $this->assertSame(1, DB::table('users')->where('username', 'Fixture.manager')->update(['avatar_key' => $this->avatarKey]));
        $avatarDigest = hash('sha256', $storage->read($this->avatarKey)->bytes);

        $this->childRoot = sys_get_temp_dir().'/kids-employees-child-'.bin2hex(random_bytes(10));
        $this->assertTrue(mkdir($this->childRoot, 0700));
        config()->set('filesystems.disks.people-child-photos.root', $this->childRoot);
        Storage::forgetDisk('people-child-photos');
        $childStorage = app(ChildPhotoStorage::class);
        $this->childKey = $childStorage->stage(new NormalizedImage('png', $bytes));
        $this->assertSame(1, DB::table('children')->where('name', 'Synthetic child')->update(['photo_path' => $this->childKey]));
        $childDigest = hash('sha256', $childStorage->read($this->childKey)->bytes);

        $before = $this->snapshot();
        $this->assertCount(13, $before['rows']['migrations']);
        $this->assertCount(27, $before['rows']['permissions']);
        $this->assertCount(4, $before['rows']['roles']);
        $this->assertCount(4, $before['rows']['users']);
        $this->assertCount(2, $before['rows']['activities']);
        $this->assertCount(3, $before['rows']['identity_feature_provisions']);
        $this->assertCount(1, $before['rows']['guardians']);
        $this->assertCount(1, $before['rows']['children']);
        $this->assertCount(3, $before['rows']['customers']);

        $runnerTemp = getenv('RUNNER_TEMP');
        $this->assertIsString($runnerTemp);
        $this->assertTrue(is_dir($runnerTemp) && is_writable($runnerTemp));
        $path = $runnerTemp.DIRECTORY_SEPARATOR.'employees-baseline-'.bin2hex(random_bytes(8)).'.json';
        $backup = json_encode(['database' => $before, 'syntheticAvatar' => base64_encode($bytes), 'syntheticChildPhoto' => base64_encode($childStorage->read($this->childKey)->bytes)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $handle = fopen($path, 'xb');
        $this->assertIsResource($handle);

        try {
            try {
                $this->assertTrue(chmod($path, 0600));
                $this->assertSame(strlen($backup), fwrite($handle, $backup));
                $this->assertTrue(fflush($handle));
            } finally {
                fclose($handle);
            }
            $this->assertSame($backup, file_get_contents($path), 'Synthetic backup round-trip failed.');
            $restored = json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($avatarDigest, hash('sha256', base64_decode($restored['syntheticAvatar'], true)));
            $this->assertSame($childDigest, hash('sha256', base64_decode($restored['syntheticChildPhoto'], true)));

            // The parent CREATE is independently committed. Resume forward with the
            // Employee migration, without rolling back or resetting the parent.
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => [self::EMPLOYEE_MIGRATIONS[0]]]));
            $this->assertTrue(Schema::hasTable('jobs'));
            $this->assertFalse(Schema::hasTable('employees'));
            $this->assertSame(14, DB::table('migrations')->count());
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => self::EMPLOYEE_MIGRATIONS]));
            $after = $this->snapshot();
            $this->assertCount(15, $after['rows']['migrations']);
            $this->assertTrue($before['rows']['migrations'] == array_slice($after['rows']['migrations'], 0, 13), 'Historical migration records changed.');
            $this->assertSame(array_map(static fn (string $path): string => basename($path, '.php'), self::EMPLOYEE_MIGRATIONS), array_map(static fn (object $row): string => $row->migration, array_slice($after['rows']['migrations'], 13)));
            $normalizeSequence = static fn (array $ddl): array => array_map(
                static fn (string $value): string => preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $value),
                $ddl,
            );
            $this->assertSame($normalizeSequence($before['schema']['migrations']), $normalizeSequence($after['schema']['migrations']));

            // Assert every old table separately without dumping any row values,
            // credentials or session payloads into test failure diagnostics.
            foreach (array_keys(self::ORDERS) as $table) {
                if ($table === 'migrations') {
                    continue;
                }
                $this->assertTrue($before['schema'][$table] === $after['schema'][$table], 'Historical schema changed: '.$table);
                $this->assertTrue($before['rows'][$table] == $after['rows'][$table], 'Historical rows changed: '.$table);
            }
            $expectedTables = [...array_keys(self::ORDERS), 'employees', 'jobs'];
            sort($expectedTables, SORT_STRING);
            $this->assertSame($expectedTables, $this->tables());
            $this->assertSame(['id', 'name', 'mobile', 'is_active', 'created_at', 'updated_at'], Schema::getColumnListing('customers'));
            $this->assertSame(3, DB::table('customers')->count());
            $this->assertSame(0, DB::table('jobs')->count());
            $this->assertSame(0, DB::table('employees')->count());
            $this->assertSame(27, DB::table('permissions')->count());
            $this->assertSame(0, DB::table('permissions')->where('name', 'like', 'employees.%')->count());
            $this->assertSame(['activities.catalogue.v1', 'people.children_guardians.v1', 'people.customers.v1'], DB::table('identity_feature_provisions')->orderBy('feature_key')->pluck('feature_key')->all());
            $this->assertSame($avatarDigest, hash('sha256', $storage->read($this->avatarKey)->bytes));
            $this->assertSame($childDigest, hash('sha256', $childStorage->read($this->childKey)->bytes));
            $newSchema = [$this->employeeTableSnapshot('jobs'), $this->employeeTableSnapshot('employees')];
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => self::EMPLOYEE_MIGRATIONS]));
            $this->assertTrue($after == $this->snapshot(), 'Repeated forward migration changed the historical snapshot.');
            $this->assertSame($newSchema, [$this->employeeTableSnapshot('jobs'), $this->employeeTableSnapshot('employees')]);
            $this->assertSame($avatarDigest, hash('sha256', $storage->read($this->avatarKey)->bytes));
            $this->assertSame($childDigest, hash('sha256', $childStorage->read($this->childKey)->bytes));

            fwrite(STDOUT, 'EMPLOYEE_FORWARD_MIGRATION '.json_encode([
                'mysql' => DB::selectOne('SELECT VERSION() AS version')->version,
                'baselineTablesPreserved' => array_keys(self::ORDERS),
                'baselineCounts' => array_map('count', $before['rows']),
                'oldMigrationRecordsPreserved' => 13,
                'newMigrationRecords' => 2,
                'newTables' => ['jobs', 'employees'],
                'newTablesEmpty' => true,
                'independentParentCreateAndForwardResume' => true,
                'syntheticAvatarReferenceAndBytesPreserved' => true,
                'syntheticChildPhotoReferenceAndBytesPreserved' => true,
                'oldSchemaPreserved' => true,
                'oldRowsPreserved' => true,
                'customRoleAndAliasesPreserved' => true,
                'priorMarkersPreserved' => true,
                'backupRoundTrip' => true,
                'migrationRepeatNoOp' => true,
                'scope' => 'synthetic guarded fixture; no production data or new permission grants',
            ], JSON_THROW_ON_ERROR).PHP_EOL);
        } finally {
            unlink($path);
        }
    }

    private function populateHistoricalFixture(): void
    {
        $now = '2026-11-28 08:00:00';
        $definitions = IdentityPermissions::CATALOGUE + ActivityPermissions::CATALOGUE + CustomerPermissions::CATALOGUE + FamilyPermissions::CATALOGUE;
        $this->assertCount(10, IdentityPermissions::CATALOGUE);
        $this->assertCount(5, ActivityPermissions::CATALOGUE);
        $this->assertCount(3, CustomerPermissions::CATALOGUE);
        $this->assertCount(9, FamilyPermissions::CATALOGUE);
        $this->assertCount(27, $definitions);
        $permissions = [];
        foreach ($definitions as $name => $alias) {
            $permissions[$name] = DB::table('permissions')->insertGetId([
                'name' => $name,
                'guard_name' => 'web',
                'alias_name' => $name === 'identity.users.view' ? 'عرض تجريبي مخصص' : $alias,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        $roles = [];
        foreach (['manager' => true, 'reception' => true, 'Synthetic.Custom' => true, 'Synthetic.Disabled' => false] as $name => $active) {
            $roles[$name] = DB::table('roles')->insertGetId([
                'name' => $name, 'guard_name' => 'web', 'is_active' => $active,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $grants = [
            'manager' => array_values(array_diff(array_keys($definitions), ['identity.audit.view', 'people.customers.update'])),
            'reception' => ['activities.index', 'identity.users.view', 'people.customers.show'],
            'Synthetic.Custom' => ['activities.show', 'identity.roles.show', 'people.customers.update'],
            'Synthetic.Disabled' => ['activities.index'],
        ];
        foreach ($grants as $name => $keys) {
            foreach ($keys as $key) {
                DB::table('role_has_permissions')->insert(['role_id' => $roles[$name], 'permission_id' => $permissions[$key]]);
            }
        }

        $users = [];
        foreach ($roles as $name => $roleId) {
            $users[$name] = DB::table('users')->insertGetId([
                'name' => 'Synthetic forward fixture', 'username' => 'Fixture.'.$name,
                'email' => null, 'phone' => null, 'password' => Hash::make('test-fixture-only-password'),
                'is_active' => $name !== 'Synthetic.Disabled', 'auth_version' => 3,
                'created_at' => $now, 'updated_at' => $now,
            ]);
            DB::table('model_has_roles')->insert([
                'role_id' => $roleId, 'model_type' => (new User)->getMorphClass(), 'model_id' => $users[$name],
            ]);
        }
        // The session payload is an opaque synthetic row for preservation only.
        // This test does not claim authentication/session behavior verification.
        DB::table('sessions')->insert([
            'id' => str_repeat('a', 40), 'user_id' => $users['manager'], 'ip_address' => '127.0.0.1',
            'user_agent' => 'Synthetic fixture', 'payload' => 'synthetic-opaque-payload',
            'last_activity' => 1795852800, 'auth_user_id' => $users['manager'],
            'auth_version' => 3, 'auth_last_activity' => 1795852800,
        ]);
        DB::table('identity_login_throttles')->insert([
            'scope' => 0, 'key_digest' => str_repeat('a', 64), 'failure_times' => '[1795852800000]',
            'blocked_until_ms' => null, 'expires_at_ms' => 1795852860000,
        ]);
        DB::table('activities')->insert([
            ['name' => 'نشاط تجريبي', 'supports_hourly' => 1, 'supports_subscription' => 0, 'hourly_rate' => '30.00', 'monthly_price' => null, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Synthetic inactive subscription', 'supports_hourly' => 0, 'supports_subscription' => 1, 'hourly_rate' => null, 'monthly_price' => '100.00', 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now],
        ]);
        DB::table('customers')->insert([
            ['name' => 'Synthetic active customer', 'mobile' => '00000000001', 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Synthetic inactive customer', 'mobile' => '00000000002', 'is_active' => 0, 'created_at' => $now, 'updated_at' => $now],
            ['name' => 'Synthetic nullable customer', 'mobile' => null, 'is_active' => 1, 'created_at' => $now, 'updated_at' => $now],
        ]);
        $guardian = DB::table('guardians')->insertGetId(['name' => 'Synthetic guardian', 'phone' => '00000000004']);
        DB::table('children')->insert(['guardian_id' => $guardian, 'name' => 'Synthetic child', 'gender' => 1]);
        DB::table('identity_feature_provisions')->insert([
            ['feature_key' => 'activities.catalogue.v1', 'completed_at' => $now],
            ['feature_key' => 'people.customers.v1', 'completed_at' => $now],
            ['feature_key' => 'people.children_guardians.v1', 'completed_at' => $now],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->avatarRoot !== null) {
            if ($this->avatarKey !== null) {
                app(AvatarStorage::class)->delete($this->avatarKey);
            }
            if (is_dir($this->avatarRoot)) {
                rmdir($this->avatarRoot);
            }
            Storage::forgetDisk('identity-avatars');
        }
        if ($this->childRoot !== null) {
            if ($this->childKey !== null) {
                app(ChildPhotoStorage::class)->delete($this->childKey);
            }
            if (is_dir($this->childRoot)) {
                rmdir($this->childRoot);
            }
            Storage::forgetDisk('people-child-photos');
        }
        parent::tearDown();
    }

    private function employeeTableSnapshot(string $table): array
    {
        return [
            'ddl' => (array) DB::selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96)),
            'count' => DB::table($table)->count(),
        ];
    }

    private function tables(): array
    {
        return DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')
            ->orderBy('TABLE_NAME')->pluck('TABLE_NAME')->all();
    }

    private function snapshot(): array
    {
        $rows = [];
        $schema = [];
        foreach (self::ORDERS as $table => $columns) {
            $query = DB::table($table);
            foreach ($columns as $column) {
                $query->orderBy($column);
            }
            $rows[$table] = $query->get()->all();
            $schema[$table] = (array) DB::selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96));
        }

        return ['rows' => $rows, 'schema' => $schema];
    }
}

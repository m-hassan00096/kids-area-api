<?php

namespace Tests\Feature;

use App\Services\Images\NormalizedImage;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Services\Photos\EmployeePhotoStorage;
use Modules\Identity\Models\User;
use Modules\Identity\Services\Avatar\AvatarStorage;
use Modules\Identity\Services\Avatar\NormalizedAvatar;
use Modules\Identity\Support\IdentityPermissions;
use Modules\People\Services\Photos\ChildPhotoStorage;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;
use Tests\Support\AvatarFixtures;
use Tests\Support\EmployeePhotoFixture;

class GroupsForwardMigrationTest extends IdentityDatabaseTestCase
{
    private const MIGRATIONS = [
        'Modules/Activities/database/migrations/2026_12_02_000017_create_activity_groups_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000018_create_activity_group_trainers_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000019_create_activity_group_schedules_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000020_create_activity_classes_table.php',
        'Modules/Activities/database/migrations/2026_12_02_000021_create_activity_class_trainers_table.php',
    ];

    private const NEW_TABLES = [
        'activity_groups',
        'activity_group_trainers',
        'activity_group_schedules',
        'activity_classes',
        'activity_class_trainers',
    ];

    private const ORDERS = [
        'activities' => ['id'],
        'children' => ['id'],
        'customers' => ['id'],
        'employees' => ['id'],
        'employment_contracts' => ['id'],
        'guardians' => ['id'],
        'identity_feature_provisions' => ['feature_key'],
        'identity_login_throttles' => ['scope', 'key_digest'],
        'jobs' => ['id'],
        'migrations' => ['id'],
        'model_has_permissions' => ['permission_id', 'model_type', 'model_id'],
        'model_has_roles' => ['role_id', 'model_type', 'model_id'],
        'permissions' => ['id'],
        'role_has_permissions' => ['role_id', 'permission_id'],
        'roles' => ['id'],
        'sessions' => ['id'],
        'users' => ['id'],
    ];

    private ?string $root = null;

    protected function fixtureMigrationPaths(): array
    {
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
            'Modules/Employees/database/migrations/2026_11_30_000014_create_jobs_table.php',
            'Modules/Employees/database/migrations/2026_11_30_000015_create_employees_table.php',
            'Modules/Employees/database/migrations/2026_11_30_000016_create_employment_contracts_table.php',
        ];
    }

    public function test_groups_forward_migrations_preserve_populated_contract_baseline(): void
    {
        $this->assertSame(array_keys(self::ORDERS), $this->tables());
        foreach (self::NEW_TABLES as $table) {
            $this->assertFalse(Schema::hasTable($table));
        }
        $this->assertSame(array_map(static fn (string $path): string => basename($path, '.php'), $this->fixtureMigrationPaths()), DB::table('migrations')->orderBy('id')->pluck('migration')->all());
        $this->populateHistoricalFixture();

        $this->root = sys_get_temp_dir().'/kids-groups-forward-'.bin2hex(random_bytes(10));
        EmployeePhotoFixture::configure($this->root);
        $this->assertTrue(mkdir($this->root.'/app/private/identity-avatars', 0700));
        $this->assertTrue(mkdir($this->root.'/app/private/people/children', 0700, true));
        config()->set('filesystems.disks.identity-avatars.root', $this->root.'/app/private/identity-avatars');
        config()->set('filesystems.disks.people-child-photos.root', $this->root.'/app/private/people/children');
        Storage::forgetDisk('identity-avatars');
        Storage::forgetDisk('people-child-photos');
        $bytes = AvatarFixtures::image('png');
        $avatar = app(AvatarStorage::class);
        $child = app(ChildPhotoStorage::class);
        $employee = app(EmployeePhotoStorage::class);
        $avatarKey = $avatar->stage(new NormalizedAvatar('png', $bytes));
        $childKey = $child->stage(new NormalizedImage('png', $bytes));
        $employeeKey = $employee->stage(new NormalizedImage('png', $bytes));
        $this->assertSame(1, DB::table('users')->where('username', 'Fixture.manager')->update(['avatar_key' => $avatarKey]));
        $this->assertSame(1, DB::table('children')->where('name', 'Synthetic child')->update(['photo_path' => $childKey]));
        $this->assertSame(1, DB::table('employees')->where('name', 'Synthetic linked employee')->update(['photo_path' => $employeeKey]));
        $digests = static fn (): array => [
            hash('sha256', $avatar->read($avatarKey)->bytes),
            hash('sha256', $child->read($childKey)->bytes),
            hash('sha256', $employee->read($employeeKey)->bytes),
        ];
        $beforeDigests = $digests();
        $before = $this->snapshot();
        $this->assertCount(16, $before['rows']['migrations']);
        $this->assertCount(43, $before['rows']['permissions']);
        $this->assertCount(4, $before['rows']['roles']);
        $this->assertCount(4, $before['rows']['users']);
        $this->assertCount(5, $before['rows']['identity_feature_provisions']);
        $this->assertCount(2, $before['rows']['employment_contracts']);
        $this->assertCount(4, $before['rows']['employees']);
        $this->assertCount(1, $before['rows']['jobs']);
        $this->assertCount(1, $before['rows']['sessions']);
        $this->assertNotEmpty($before['rows']['role_has_permissions']);

        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => self::MIGRATIONS]));
        $after = $this->snapshot();
        $this->assertCount(21, $after['rows']['migrations']);
        $this->assertEquals($before['rows']['migrations'], array_slice($after['rows']['migrations'], 0, 16));
        $this->assertSame(array_map(static fn (string $path): string => basename($path, '.php'), self::MIGRATIONS), array_column(array_slice($after['rows']['migrations'], 16), 'migration'));
        foreach (array_keys(self::ORDERS) as $table) {
            if ($table === 'migrations') {
                $normalize = static fn (array $ddl): array => array_map(static fn (string $value): string => preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $value), $ddl);
                $this->assertSame($normalize($before['schema'][$table]), $normalize($after['schema'][$table]));

                continue;
            }
            $this->assertEquals($before['rows'][$table], $after['rows'][$table], $table);
            $this->assertSame($before['schema'][$table], $after['schema'][$table], $table);
        }
        $expected = [...array_keys(self::ORDERS), ...self::NEW_TABLES];
        sort($expected, SORT_STRING);
        $this->assertSame($expected, $this->tables());
        $newSchema = [];
        foreach (self::NEW_TABLES as $table) {
            $this->assertSame(0, DB::table($table)->count());
            $newSchema[$table] = (array) DB::selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96));
        }
        $this->assertSame($beforeDigests, $digests());
        $this->assertSame(0, Artisan::call('migrate', ['--force' => true, '--path' => self::MIGRATIONS]));
        $this->assertEquals($after, $this->snapshot());
        foreach (self::NEW_TABLES as $table) {
            $this->assertSame($newSchema[$table], (array) DB::selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96)));
            $this->assertSame(0, DB::table($table)->count());
        }
        $this->assertSame($beforeDigests, $digests());
        fwrite(STDOUT, 'GROUPS_FORWARD_MIGRATION '.json_encode([
            'oldMigrationRecordsPreserved' => 16,
            'newMigrationRecords' => 5,
            'oldTablesPreserved' => array_keys(self::ORDERS),
            'newTablesEmpty' => true,
            'syntheticPublicAndPrivatePhotoBytesPreserved' => true,
            'migrationRepeatNoOp' => true,
        ], JSON_THROW_ON_ERROR).PHP_EOL);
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
        // Frozen F01 keys, independent of later F02 catalogue expansion.
        $definitions += [
            'employees.jobs.index' => 'عرض قائمة الوظائف',
            'employees.jobs.show' => 'عرض تفاصيل الوظيفة',
            'employees.jobs.store' => 'إضافة وظيفة',
            'employees.jobs.update' => 'تعديل وظيفة',
            'employees.jobs.delete' => 'حذف وظيفة',
            'employees.employees.index' => 'عرض قائمة الموظفين',
            'employees.employees.show' => 'عرض تفاصيل الموظف',
            'employees.employees.store' => 'إضافة موظف',
            'employees.employees.update' => 'تعديل بيانات الموظف',
            'employees.employees.delete' => 'حذف موظف',
        ];
        $this->assertCount(37, $definitions);
        // Frozen Employees F02 definitions; independent of Activities F02 grants.
        $definitions += [
            'employees.contracts.index' => 'عرض قائمة عقود الموظفين',
            'employees.contracts.show' => 'عرض تفاصيل عقد الموظف',
            'employees.contracts.store' => 'إضافة عقد موظف',
            'employees.contracts.update' => 'تعديل عقد موظف',
            'employees.contracts.delete' => 'حذف عقد موظف',
            'employees.contracts.terminate' => 'إنهاء عقد موظف',
        ];
        $this->assertCount(43, $definitions);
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
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic F01 job']);
        DB::table('employees')->insert([
            ['job_id' => $job, 'user_id' => $users['reception'], 'name' => 'Synthetic linked employee', 'attendance_type' => 1, 'is_active' => 1],
            ['job_id' => $job, 'user_id' => $users['Synthetic.Custom'], 'name' => 'Synthetic custom employee', 'attendance_type' => 2, 'is_active' => 1],
            ['job_id' => $job, 'user_id' => $users['Synthetic.Disabled'], 'name' => 'Synthetic inactive employee', 'attendance_type' => 1, 'is_active' => 0],
            ['job_id' => $job, 'user_id' => null, 'name' => 'Synthetic unlinked employee', 'attendance_type' => 2, 'is_active' => 1],
        ]);
        DB::table('employment_contracts')->insert([
            [
                'employee_id' => DB::table('employees')->where('name', 'Synthetic custom employee')->value('id'),
                'compensation_type' => 3,
                'monthly_salary' => '1250.00',
                'class_rate' => '75.00',
                'start_date' => '2026-11-28',
                'end_date' => null,
                'created_by_user_id' => $users['manager'],
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'employee_id' => DB::table('employees')->where('name', 'Synthetic unlinked employee')->value('id'),
                'compensation_type' => 2,
                'monthly_salary' => null,
                'class_rate' => '80.00',
                'start_date' => '2027-01-01',
                'end_date' => '2027-12-31',
                'created_by_user_id' => $users['manager'],
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
        DB::table('identity_feature_provisions')->insert([
            ['feature_key' => 'activities.catalogue.v1', 'completed_at' => $now],
            ['feature_key' => 'people.customers.v1', 'completed_at' => $now],
            ['feature_key' => 'people.children_guardians.v1', 'completed_at' => $now],
            ['feature_key' => 'employees.core.v1', 'completed_at' => $now],
            ['feature_key' => 'employees.contracts.v1', 'completed_at' => $now],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->root !== null && is_dir($this->root) && ! is_link($this->root)) {
            $this->assertTrue(File::deleteDirectory($this->root));
        }
        parent::tearDown();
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

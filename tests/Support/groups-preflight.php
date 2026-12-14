<?php

use App\Services\Select\SelectRegistry;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Support\PermissionCatalogue;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $failure): void {
    $driverCode = $failure instanceof QueryException ? (int) ($failure->errorInfo[1] ?? 0) : 0;
    fwrite(STDERR, 'Groups preflight aborted: '.$failure::class.' driver_code='.$driverCode.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

function requireGroupsPreflight(bool $condition, string $reason): void
{
    if (! $condition) {
        fwrite(STDERR, $reason.PHP_EOL);
        throw new RuntimeException($reason);
    }
}

function emitGroupsPreflight(string $label, array $data): void
{
    echo $label.' '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
}

function groupsPreflightRejected(string $label, Closure $operation, int|array $code, string|array|null $constraint = null): void
{
    try {
        $operation();
    } catch (QueryException $failure) {
        $actual = (int) ($failure->errorInfo[1] ?? 0);
        $matchedConstraint = null;
        foreach ((array) $constraint as $expectedConstraint) {
            if (str_contains((string) ($failure->errorInfo[2] ?? ''), $expectedConstraint)) {
                $matchedConstraint = $expectedConstraint;
                break;
            }
        }
        $matches = $constraint === null || $matchedConstraint !== null;
        emitGroupsPreflight('GROUPS_PREFLIGHT_REJECTION', [
            'case' => $label,
            'code' => $actual,
            'constraint' => $constraint,
            'matchedConstraint' => $matchedConstraint,
            'constraintMatched' => $matches,
        ]);
        requireGroupsPreflight(in_array($actual, (array) $code, true) && $matches, 'Unexpected MySQL rejection: '.$label);

        return;
    }

    requireGroupsPreflight(false, 'Unexpected accepted invalid fixture: '.$label);
}

$db = DB::connection();
requireGroupsPreflight(getenv('GITHUB_ACTIONS') === 'true'
    && getenv('GROUPS_PREFLIGHT_ISOLATED_JOB') === '1'
    && getenv('DB_URL') === '' && ! $db->getConfig('unix_socket')
    && $app->environment('testing') && $db->getDriverName() === 'mysql'
    && $db->getConfig('host') === '127.0.0.1' && (string) $db->getConfig('port') === '3306'
    && $db->getDatabaseName() === 'kids_area_test' && $db->getConfig('username') === 'kids_area_ci'
    && config('permission.teams') === false, 'Unsafe Groups preflight environment.');

$server = $db->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset, @@character_set_connection AS connection_charset');
requireGroupsPreflight($server->db === 'kids_area_test' && str_starts_with($server->principal, 'kids_area_ci@')
    && preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version) === 1
    && version_compare($version[0], '8.0.16', '>=')
    && $server->engine === 'InnoDB'
    && (str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') || str_contains($server->sql_mode, 'STRICT_ALL_TABLES'))
    && str_contains($server->sql_mode, 'NO_ZERO_DATE')
    && str_contains($server->sql_mode, 'NO_ZERO_IN_DATE')
    && $server->utc_offset === '00:00:00' && config('app.timezone') === 'UTC'
    && $server->connection_charset === 'utf8mb4', 'Unsafe or incompatible Groups preflight server.');
requireGroupsPreflight((int) $db->selectOne('SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->total === 0,
    'Groups preflight requires a new empty isolated service database; never resets one.');
$packages = [];
foreach (['laravel/framework', 'laravel/sanctum', 'nwidart/laravel-modules', 'spatie/laravel-permission', 'spatie/laravel-query-builder', 'phpunit/phpunit', 'laravel/pint'] as $package) {
    if ($package === 'laravel/pint') {
        $packages[$package] = require __DIR__.'/isolated-pint-version.php';

        continue;
    }

    $packages[$package] = InstalledVersions::getPrettyVersion($package);
}
emitGroupsPreflight('GROUPS_PREFLIGHT_ENV', ['php' => PHP_VERSION, 'mysql' => $server->version, 'engine' => $server->engine, 'strictMode' => $server->sql_mode, 'utcOffset' => $server->utc_offset, 'packages' => $packages]);

// Explicit prior migration paths: no new registered migration or destructive reset.
$baselinePaths = [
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
requireGroupsPreflight(Artisan::call('migrate', ['--force' => true, '--path' => $baselinePaths]) === 0, 'Groups baseline migration failed.');
$expectedMigrations = array_map(static fn (string $path): string => basename($path, '.php'), $baselinePaths);
requireGroupsPreflight($db->table('migrations')->orderBy('id')->pluck('migration')->all() === $expectedMigrations, 'Unexpected baseline migration records.');
$baselineTables = ['activities', 'children', 'customers', 'employees', 'employment_contracts', 'guardians', 'identity_feature_provisions', 'identity_login_throttles', 'jobs', 'migrations', 'model_has_permissions', 'model_has_roles', 'permissions', 'role_has_permissions', 'roles', 'sessions', 'users'];
$engines = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->orderBy('TABLE_NAME')->pluck('ENGINE', 'TABLE_NAME')->all();
requireGroupsPreflight(array_keys($engines) === $baselineTables && array_unique(array_values($engines)) === ['InnoDB'], 'Unexpected baseline table or engine.');
$parents = $db->select("SELECT TABLE_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('activities','employees') AND COLUMN_NAME = 'id' ORDER BY TABLE_NAME");
requireGroupsPreflight(count($parents) === 2, 'Missing real parent IDs.');
foreach ($parents as $parent) {
    requireGroupsPreflight($parent->type === 'bigint unsigned' && $parent->nullable === 'NO', 'Unexpected FK parent type.');
}
$providers = (new ReflectionProperty(SelectRegistry::class, 'providers'))->getValue(app(SelectRegistry::class));
requireGroupsPreflight(count(PermissionCatalogue::keys(includeClassExceptions: false)) === 52
    && count(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ActivityPermissions::classKeys())) === 48
    && count(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ActivityPermissions::groupKeys(), ActivityPermissions::classKeys())) === 43 && count($providers) === 20
    && isset($providers['groups'], $providers['activeGroups'], $providers['trainers'])
    && count(EmployeesActivation::targetEssential()) === 9 && count($app->make('router')->getRoutes()) === 61, 'Unexpected groups baseline runtime inventory.');
$snapshot = static function () use ($db, $baselineTables): array {
    $state = [];
    foreach ($baselineTables as $table) {
        $state[$table] = [
            'ddl' => array_map(static fn (string $value): string => preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $value), (array) $db->selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96))),
            'count' => $db->table($table)->count(),
        ];
    }
    $state['migrationRows'] = $db->table('migrations')->orderBy('id')->get()->all();

    return $state;
};
$before = $snapshot();
foreach ($baselineTables as $table) {
    requireGroupsPreflight($before[$table]['count'] === ($table === 'migrations' ? 16 : 0), 'Unexpected baseline rows.');
}
emitGroupsPreflight('GROUPS_PREFLIGHT_BASELINE', ['migrations' => count($expectedMigrations), 'tables' => count($baselineTables), 'historicalRoutes' => 52, 'routes' => 61, 'definitions' => 43, 'currentDefinitions' => 52, 'historicalProviders' => 17, 'providers' => 20, 'essentials' => 9]);

// Exact candidate CREATEs from reviewed plan.md; not registered migrations.
emitGroupsPreflight('GROUPS_PREFLIGHT_CREATE', ['table' => 'activity_groups']);
$db->statement(<<<'SQL'
    CREATE TABLE activity_groups (
     id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
     activity_id BIGINT UNSIGNED NOT NULL,
     name VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_as_ci NOT NULL,
     capacity INT UNSIGNED NULL,
     start_date DATE NOT NULL,
     end_date DATE NULL,
     is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
     created_at TIMESTAMP NULL,
     updated_at TIMESTAMP NULL,
     PRIMARY KEY (id),
     UNIQUE KEY uq_ag_activity_name (activity_id,name),
     KEY ix_ag_activity_active (activity_id,is_active),
     CONSTRAINT fk_ag_activity FOREIGN KEY (activity_id)
       REFERENCES activities(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT chk_ag_name CHECK (CHAR_LENGTH(TRIM(name))>0),
     CONSTRAINT chk_ag_capacity CHECK (capacity IS NULL OR capacity>0),
     CONSTRAINT chk_ag_dates CHECK (end_date IS NULL OR end_date>=start_date),
     CONSTRAINT chk_ag_active CHECK (is_active IN (0,1))
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

emitGroupsPreflight('GROUPS_PREFLIGHT_CREATE', ['table' => 'activity_group_trainers']);
$db->statement(<<<'SQL'
    CREATE TABLE activity_group_trainers (
     id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
     group_id BIGINT UNSIGNED NOT NULL,
     employee_id BIGINT UNSIGNED NOT NULL,
     effective_from DATE NOT NULL,
     effective_to DATE NULL,
     created_at TIMESTAMP NULL,
     updated_at TIMESTAMP NULL,
     PRIMARY KEY (id),
     UNIQUE KEY uq_agt_version (group_id,employee_id,effective_from),
     KEY ix_agt_group_period (group_id,effective_from,effective_to),
     KEY ix_agt_employee_period (employee_id,effective_from,effective_to),
     CONSTRAINT fk_agt_group FOREIGN KEY (group_id)
       REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT fk_agt_employee FOREIGN KEY (employee_id)
       REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT chk_agt_period CHECK (effective_to IS NULL OR effective_to>effective_from)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

emitGroupsPreflight('GROUPS_PREFLIGHT_CREATE', ['table' => 'activity_group_schedules']);
$db->statement(<<<'SQL'
    CREATE TABLE activity_group_schedules (
     id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
     group_id BIGINT UNSIGNED NOT NULL,
     slot_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
     day_of_week TINYINT UNSIGNED NOT NULL,
     start_time TIME NOT NULL,
     end_time TIME NOT NULL,
     effective_from DATE NOT NULL,
     effective_to DATE NULL,
     created_at TIMESTAMP NULL,
     updated_at TIMESTAMP NULL,
     PRIMARY KEY (id),
     UNIQUE KEY uq_ags_version (group_id,slot_key,effective_from),
     UNIQUE KEY uq_ags_group_id_slot (group_id,id,slot_key),
     KEY ix_ags_group_day_period (group_id,day_of_week,effective_from),
     CONSTRAINT fk_ags_group FOREIGN KEY (group_id)
       REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT chk_ags_day CHECK (day_of_week BETWEEN 0 AND 6),
     CONSTRAINT chk_ags_times CHECK (
       start_time>='00:00:00' AND end_time<'24:00:00'
       AND end_time>start_time
       AND SECOND(start_time)=0 AND SECOND(end_time)=0
     ),
     CONSTRAINT chk_ags_period CHECK (effective_to IS NULL OR effective_to>effective_from)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

emitGroupsPreflight('GROUPS_PREFLIGHT_CREATE', ['table' => 'activity_classes']);
$db->statement(<<<'SQL'
    CREATE TABLE activity_classes (
     id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
     group_id BIGINT UNSIGNED NOT NULL,
     schedule_id BIGINT UNSIGNED NULL,
     slot_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
     occurrence_week DATE NULL,
     starts_at DATETIME NOT NULL,
     ends_at DATETIME NOT NULL,
     status TINYINT UNSIGNED NOT NULL DEFAULT 0,
     is_exceptional TINYINT UNSIGNED NOT NULL DEFAULT 0,
     created_at TIMESTAMP NULL,
     updated_at TIMESTAMP NULL,
     PRIMARY KEY (id),
     UNIQUE KEY uq_ac_occurrence (group_id,slot_key,occurrence_week),
     KEY ix_ac_schedule (group_id,schedule_id,slot_key),
     KEY ix_ac_group_start (group_id,starts_at),
     KEY ix_ac_start_status (starts_at,status),
     CONSTRAINT fk_ac_group FOREIGN KEY (group_id)
       REFERENCES activity_groups(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT fk_ac_schedule FOREIGN KEY (group_id,schedule_id,slot_key)
       REFERENCES activity_group_schedules(group_id,id,slot_key)
       ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT chk_ac_status CHECK (status IN (0,1,2)),
     CONSTRAINT chk_ac_time CHECK (ends_at>starts_at),
     CONSTRAINT chk_ac_identity CHECK (
       (is_exceptional=0 AND schedule_id IS NOT NULL AND slot_key IS NOT NULL
        AND occurrence_week IS NOT NULL)
       OR (is_exceptional=1 AND schedule_id IS NULL AND slot_key IS NULL
        AND occurrence_week IS NULL)
     ),
     CONSTRAINT chk_ac_week CHECK (occurrence_week IS NULL OR DAYOFWEEK(occurrence_week)=1)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

emitGroupsPreflight('GROUPS_PREFLIGHT_CREATE', ['table' => 'activity_class_trainers']);
$db->statement(<<<'SQL'
    CREATE TABLE activity_class_trainers (
     id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
     class_id BIGINT UNSIGNED NOT NULL,
     employee_id BIGINT UNSIGNED NOT NULL,
     created_at TIMESTAMP NULL,
     updated_at TIMESTAMP NULL,
     PRIMARY KEY (id),
     UNIQUE KEY uq_act_class_employee (class_id,employee_id),
     KEY ix_act_employee_class (employee_id,class_id),
     CONSTRAINT fk_act_class FOREIGN KEY (class_id)
       REFERENCES activity_classes(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT fk_act_employee FOREIGN KEY (employee_id)
       REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

$expected = [
    'activity_groups' => [
        'columns' => ['id', 'activity_id', 'name', 'capacity', 'start_date', 'end_date', 'is_active', 'created_at', 'updated_at'],
        'indexes' => ['PRIMARY' => ['id'], 'ix_ag_activity_active' => ['activity_id', 'is_active'], 'uq_ag_activity_name' => ['activity_id', 'name']],
        'fks' => ['fk_ag_activity' => 'activities'],
        'checks' => ['chk_ag_active', 'chk_ag_capacity', 'chk_ag_dates', 'chk_ag_name'],
    ],
    'activity_group_trainers' => [
        'columns' => ['id', 'group_id', 'employee_id', 'effective_from', 'effective_to', 'created_at', 'updated_at'],
        'indexes' => ['PRIMARY' => ['id'], 'ix_agt_employee_period' => ['employee_id', 'effective_from', 'effective_to'], 'ix_agt_group_period' => ['group_id', 'effective_from', 'effective_to'], 'uq_agt_version' => ['group_id', 'employee_id', 'effective_from']],
        'fks' => ['fk_agt_employee' => 'employees', 'fk_agt_group' => 'activity_groups'],
        'checks' => ['chk_agt_period'],
    ],
    'activity_group_schedules' => [
        'columns' => ['id', 'group_id', 'slot_key', 'day_of_week', 'start_time', 'end_time', 'effective_from', 'effective_to', 'created_at', 'updated_at'],
        'indexes' => ['PRIMARY' => ['id'], 'ix_ags_group_day_period' => ['group_id', 'day_of_week', 'effective_from'], 'uq_ags_group_id_slot' => ['group_id', 'id', 'slot_key'], 'uq_ags_version' => ['group_id', 'slot_key', 'effective_from']],
        'fks' => ['fk_ags_group' => 'activity_groups'],
        'checks' => ['chk_ags_day', 'chk_ags_period', 'chk_ags_times'],
    ],
    'activity_classes' => [
        'columns' => ['id', 'group_id', 'schedule_id', 'slot_key', 'occurrence_week', 'starts_at', 'ends_at', 'status', 'is_exceptional', 'created_at', 'updated_at'],
        'indexes' => ['PRIMARY' => ['id'], 'ix_ac_group_start' => ['group_id', 'starts_at'], 'ix_ac_schedule' => ['group_id', 'schedule_id', 'slot_key'], 'ix_ac_start_status' => ['starts_at', 'status'], 'uq_ac_occurrence' => ['group_id', 'slot_key', 'occurrence_week']],
        'fks' => ['fk_ac_group' => 'activity_groups', 'fk_ac_schedule' => 'activity_group_schedules'],
        'checks' => ['chk_ac_identity', 'chk_ac_status', 'chk_ac_time', 'chk_ac_week'],
    ],
    'activity_class_trainers' => [
        'columns' => ['id', 'class_id', 'employee_id', 'created_at', 'updated_at'],
        'indexes' => ['PRIMARY' => ['id'], 'ix_act_employee_class' => ['employee_id', 'class_id'], 'uq_act_class_employee' => ['class_id', 'employee_id']],
        'fks' => ['fk_act_class' => 'activity_classes', 'fk_act_employee' => 'employees'],
        'checks' => [],
    ],
];
foreach ($expected as $table => $definition) {
    $columns = $db->select('SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLLATION_NAME AS collation_name, COLUMN_DEFAULT AS default_value FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION', [$table]);
    requireGroupsPreflight(array_map(static fn (object $column): string => $column->name, $columns) === $definition['columns'], 'Unexpected columns: '.$table);
    $metadata = [];
    foreach ($columns as $column) {
        $metadata[$column->name] = [$column->type, $column->nullable, $column->collation_name, $column->default_value];
        if ($column->name === 'id' || str_ends_with($column->name, '_id')) {
            requireGroupsPreflight($column->type === 'bigint unsigned', 'Unexpected ID type: '.$table);
        }
    }
    $indexes = [];
    foreach ($db->select('SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY INDEX_NAME, SEQ_IN_INDEX', [$table]) as $index) {
        $indexes[$index->name][] = $index->column_name;
        requireGroupsPreflight((int) $index->non_unique === (str_starts_with($index->name, 'ix_') ? 1 : 0), 'Unexpected unique flag: '.$table);
    }
    ksort($indexes, SORT_STRING);
    requireGroupsPreflight($indexes === $definition['indexes'], 'Unexpected indexes: '.$table);
    $fks = [];
    foreach ($db->select('SELECT CONSTRAINT_NAME AS name, REFERENCED_TABLE_NAME AS parent, DELETE_RULE AS delete_rule, UPDATE_RULE AS update_rule FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY CONSTRAINT_NAME', [$table]) as $fk) {
        $fks[$fk->name] = $fk->parent;
        requireGroupsPreflight($fk->delete_rule === 'RESTRICT' && $fk->update_rule === 'RESTRICT', 'Unexpected FK actions: '.$table);
    }
    requireGroupsPreflight($fks === $definition['fks'], 'Unexpected FK targets: '.$table);
    $constraints = $db->select("SELECT CONSTRAINT_NAME AS name, ENFORCED AS enforced FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_TYPE = 'CHECK' ORDER BY CONSTRAINT_NAME", [$table]);
    requireGroupsPreflight(array_map(static fn (object $row): string => $row->name, $constraints) === $definition['checks'], 'Unexpected CHECK inventory: '.$table);
    foreach ($constraints as $constraint) {
        requireGroupsPreflight($constraint->enforced === 'YES', 'Unenforced CHECK: '.$table);
    }
    emitGroupsPreflight('GROUPS_PREFLIGHT_DDL', ['table' => $table, 'columns' => $metadata, 'indexes' => $indexes, 'foreignKeys' => $fks, 'checks' => $definition['checks']]);
}
$composite = $db->select("SELECT COLUMN_NAME AS child, REFERENCED_COLUMN_NAME AS parent FROM information_schema.KEY_COLUMN_USAGE WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'activity_classes' AND CONSTRAINT_NAME = 'fk_ac_schedule' ORDER BY ORDINAL_POSITION");
requireGroupsPreflight(array_map(static fn (object $row): array => [$row->child, $row->parent], $composite) === [['group_id', 'group_id'], ['schedule_id', 'id'], ['slot_key', 'slot_key']], 'Composite FK mismatch.');
$collation = $db->selectOne("SELECT COLLATION_NAME AS name, PAD_ATTRIBUTE AS pad FROM information_schema.COLLATIONS WHERE COLLATION_NAME = 'utf8mb4_0900_as_ci'");
requireGroupsPreflight($collation !== null && $collation->pad === 'NO PAD', 'Unexpected name collation.');

$passed = [];
$db->beginTransaction();
try {
    $activity = $db->table('activities')->insertGetId(['name' => 'Synthetic activity A', 'supports_hourly' => 0, 'supports_subscription' => 1, 'monthly_price' => '100.00']);
    $otherActivity = $db->table('activities')->insertGetId(['name' => 'Synthetic activity B', 'supports_hourly' => 0, 'supports_subscription' => 1, 'monthly_price' => '100.00']);
    $job = $db->table('jobs')->insertGetId(['name' => 'Synthetic unrelated job']);
    $employee = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic employee', 'attendance_type' => 2]);
    $otherEmployee = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic other', 'attendance_type' => 2]);
    $groupDefaults = ['activity_id' => $activity, 'name' => 'Synthetic group', 'capacity' => null, 'start_date' => '2027-01-03', 'end_date' => null, 'is_active' => 0];
    $group = $db->table('activity_groups')->insertGetId($groupDefaults);
    $otherGroup = $db->table('activity_groups')->insertGetId(array_replace($groupDefaults, ['activity_id' => $otherActivity, 'capacity' => 4294967295, 'end_date' => '2027-01-03']));
    $trainer = ['group_id' => $group, 'employee_id' => $employee, 'effective_from' => '2027-01-03', 'effective_to' => null];
    $db->table('activity_group_trainers')->insert($trainer);
    $slot = 'd57ea6d6-463b-4d85-a37f-4475b8d25f87';
    $schedule = ['group_id' => $group, 'slot_key' => $slot, 'day_of_week' => 0, 'start_time' => '00:00:00', 'end_time' => '01:00:00', 'effective_from' => '2027-01-03', 'effective_to' => null];
    $scheduleId = $db->table('activity_group_schedules')->insertGetId($schedule);
    $otherScheduleId = $db->table('activity_group_schedules')->insertGetId(array_replace($schedule, ['group_id' => $otherGroup]));
    $class = ['group_id' => $group, 'schedule_id' => $scheduleId, 'slot_key' => $slot, 'occurrence_week' => '2027-01-03', 'starts_at' => '2027-01-03 10:00:00', 'ends_at' => '2027-01-03 11:00:00'];
    $classId = $db->table('activity_classes')->insertGetId($class);
    $assignment = ['class_id' => $classId, 'employee_id' => $employee];
    $db->table('activity_class_trainers')->insert($assignment);
    $db->table('activity_class_trainers')->insert(array_replace($assignment, ['employee_id' => $otherEmployee]));
    $exception = array_replace($class, ['is_exceptional' => 1, 'schedule_id' => null, 'slot_key' => null, 'occurrence_week' => null]);
    $db->table('activity_classes')->insert($exception);
    $db->table('activity_classes')->insert(array_replace($exception, ['starts_at' => '2027-01-04 10:00:00', 'ends_at' => '2027-01-04 11:00:00']));
    requireGroupsPreflight($db->table('activity_classes')->count() === 3 && (int) $db->table('activity_classes')->where('id', $classId)->value('status') === 0, 'Ordinary/exceptional identity or default status invalid.');
    $passed[] = 'valid_cross_activity_name_capacity_null_max_ordinary_exceptional_null_identity';
    $rejectInsert = static function (string $label, string $table, array $row, int|array $code, ?string $constraint = null) use ($db, &$passed): void {
        groupsPreflightRejected($label, static fn () => $db->table($table)->insert($row), $code, $constraint);
        $passed[] = $label;
    };
    $rejectGroup = static function (string $label, array $changes, int|array $code, ?string $constraint = null) use ($rejectInsert, $groupDefaults): void {
        $rejectInsert($label, 'activity_groups', array_replace($groupDefaults, ['name' => 'Group '.$label], $changes), $code, $constraint);
    };
    $rejectGroup('duplicate_disabled_group', ['name' => 'synthetic GROUP', 'is_active' => 1], 1062, 'uq_ag_activity_name');
    $rejectGroup('empty_name', ['name' => ''], 3819, 'chk_ag_name');
    $rejectGroup('space_name', ['name' => '   '], 3819, 'chk_ag_name');
    $rejectGroup('name_overflow', ['name' => str_repeat('ع', 256)], 1406);
    $rejectGroup('capacity_zero', ['capacity' => 0], 3819, 'chk_ag_capacity');
    $rejectGroup('capacity_negative', ['capacity' => 0 - 1], 1264);
    $rejectGroup('capacity_overflow', ['capacity' => 4294967296], 1264);
    $rejectGroup('end_before_start', ['end_date' => '2027-01-02'], 3819, 'chk_ag_dates');
    $rejectGroup('bad_date', ['start_date' => '2027-02-30'], 1292);
    $rejectGroup('zero_date', ['start_date' => '0000-00-00'], 1292);
    $rejectGroup('bad_active', ['is_active' => 2], 3819, 'chk_ag_active');
    $rejectGroup('missing_activity', ['activity_id' => 999999], 1452, 'fk_ag_activity');

    $rejectInsert('duplicate_trainer_version', 'activity_group_trainers', $trainer, 1062, 'uq_agt_version');
    $rejectInsert('empty_trainer_period', 'activity_group_trainers', array_replace($trainer, ['effective_from' => '2027-02-01', 'effective_to' => '2027-02-01']), 3819, 'chk_agt_period');
    $rejectInsert('missing_trainer_employee', 'activity_group_trainers', array_replace($trainer, ['employee_id' => 999999]), 1452, 'fk_agt_employee');
    $rejectInsert('missing_trainer_group', 'activity_group_trainers', array_replace($trainer, ['group_id' => 999999]), 1452, 'fk_agt_group');

    $rejectInsert('duplicate_schedule_version', 'activity_group_schedules', $schedule, 1062, 'uq_ags_version');
    foreach ([
        ['bad_weekday', ['day_of_week' => 7], 'chk_ags_day'],
        ['negative_time', ['start_time' => '-01:00:00'], 'chk_ags_times'],
        ['midnight_end', ['end_time' => '24:00:00'], 'chk_ags_times'],
        ['seconds_not_minutes', ['end_time' => '01:00:01'], 'chk_ags_times'],
        ['equal_times', ['end_time' => '00:00:00'], 'chk_ags_times'],
        ['reversed_times', ['start_time' => '02:00:00'], 'chk_ags_times'],
        ['empty_schedule_period', ['effective_to' => '2027-02-01'], 'chk_ags_period'],
    ] as [$label, $changes, $constraint]) {
        $rejectInsert($label, 'activity_group_schedules', array_replace($schedule, ['effective_from' => '2027-02-01'], $changes), 3819, $constraint);
    }
    $rejectInsert('missing_schedule_group', 'activity_group_schedules', array_replace($schedule, ['group_id' => 999999]), 1452, 'fk_ags_group');
    $laterSchedule = $db->table('activity_group_schedules')->insertGetId(array_replace($schedule, ['effective_from' => '2027-02-01']));
    $rejectInsert('same_occurrence_other_version', 'activity_classes', array_replace($class, ['schedule_id' => $laterSchedule]), 1062, 'uq_ac_occurrence');
    $rejectClass = static function (string $label, array $changes, int|array $code, ?string $constraint = null) use ($rejectInsert, $class): void {
        $rejectInsert($label, 'activity_classes', array_replace($class, ['occurrence_week' => '2027-01-10'], $changes), $code, $constraint);
    };
    $rejectClass('wrong_schedule_group', ['schedule_id' => $otherScheduleId], 1452, 'fk_ac_schedule');
    $rejectClass('wrong_schedule_slot', ['slot_key' => 'b57ea6d6-463b-4d85-a37f-4475b8d25f87'], 1452, 'fk_ac_schedule');
    $rejectClass('ordinary_null_slot', ['slot_key' => null], 3819, 'chk_ac_identity');
    $rejectClass('ordinary_null_schedule', ['schedule_id' => null], 3819, 'chk_ac_identity');
    $rejectClass('ordinary_null_week', ['occurrence_week' => null], 3819, 'chk_ac_identity');
    $rejectClass('exceptional_with_identity', ['is_exceptional' => 1], 3819, 'chk_ac_identity');
    $rejectClass('bad_exception_flag', ['is_exceptional' => 2], 3819, 'chk_ac_identity');
    $rejectClass('non_sunday_week', ['occurrence_week' => '2027-01-11'], 3819, 'chk_ac_week');
    $rejectClass('bad_class_status', ['status' => 3], 3819, 'chk_ac_status');
    $rejectClass('equal_class_times', ['ends_at' => $class['starts_at']], 3819, 'chk_ac_time');
    $rejectInsert('duplicate_assignment', 'activity_class_trainers', $assignment, 1062, 'uq_act_class_employee');
    $rejectInsert('missing_assignment_employee', 'activity_class_trainers', array_replace($assignment, ['employee_id' => 999999]), 1452, 'fk_act_employee');
    $rejectInsert('missing_assignment_class', 'activity_class_trainers', array_replace($assignment, ['class_id' => 999999]), 1452, 'fk_act_class');

    foreach ([
        ['restrict_activity', 'activities', $activity, 'fk_ag_activity'],
        ['restrict_employee', 'employees', $employee, null],
        ['restrict_group', 'activity_groups', $group, null],
        ['restrict_schedule', 'activity_group_schedules', $scheduleId, 'fk_ac_schedule'],
        ['restrict_class', 'activity_classes', $classId, 'fk_act_class'],
    ] as [$label, $table, $id, $constraint]) {
        groupsPreflightRejected($label, static fn () => $db->table($table)->where('id', $id)->delete(), 1451, $constraint);
        $passed[] = $label;
    }
    groupsPreflightRejected('invalid_update', static fn () => $db->table('activity_groups')->where('id', $group)->update(['capacity' => 0]), 3819, 'chk_ag_capacity');
    requireGroupsPreflight($db->table('activity_groups')->where('id', $group)->value('capacity') === null, 'Rejected update altered group.');
    $passed[] = 'invalid_update';

    $observations = [
        ['english-case', 'Swimming', 'swimming', true, true],
        ['trimmed-edges', Str::trim(' Swimming '), 'Swimming', true, true],
        ['arabic-identical', 'ألعاب الأطفال', 'ألعاب الأطفال', true, true],
        ['english-accent', 'Cafe', 'Café', false, false],
        ['arabic-diacritic', 'الرسم', 'الرَسم', false, false],
        ['internal-spaces', 'كرة قدم', 'كرة  قدم', false, false],
        ['alef-hamza', 'ا', 'أ', false, false],
        ['alef-hamza-below', 'ا', 'إ', false, false],
        ['alef-madda', 'ا', 'آ', false, false],
        ['yeh-maqsura', 'ي', 'ى', false, false],
        ['heh-teh-marbuta', 'ه', 'ة', false, false],
        ['tatweel', 'الرسم', 'الـرسم', true, false],
        ['canonical-accent', 'Café', "Cafe\u{0301}", true, false],
        ['mixed-script', 'سباحة Swim', 'سباحة SWIM', true, true],
        ['supplementary', '🎨', '🎭', false, false],
        ['nbsp-internal', 'كرة قدم', "كرة\u{00A0}قدم", true, true],
        ['trailing-space-db-only', 'Swimming', 'Swimming ', false, false],
        ['unicode-trim', Str::trim("\u{00A0}Swimming\u{2003}"), 'Swimming', true, true],
    ];

    foreach ($observations as [$label, $left, $right, $expectedEqual, $expectedLike]) {
        $left = $label.' '.$left;
        $right = $label.' '.$right;
        $equality = $db->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci AS eq', [$left, $right]);
        $like = $db->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_0900_as_ci AS matched', [$left, $right]);
        $db->table('activity_groups')->insert(array_replace($groupDefaults, ['name' => $left]));
        $candidate = array_replace($groupDefaults, ['name' => $right, 'is_active' => 1]);
        if ($expectedEqual) {
            $rejectInsert('collation_'.$label, 'activity_groups', $candidate, 1062, 'uq_ag_activity_name');
        } else {
            $db->table('activity_groups')->insert($candidate);
        }
        $db->table('activity_groups')->insert(array_replace($candidate, ['activity_id' => $otherActivity]));
        requireGroupsPreflight((bool) $equality->eq === $expectedEqual && (bool) $like->matched === $expectedLike, 'Collation or LIKE changed: '.$label);
        emitGroupsPreflight('GROUPS_PREFLIGHT_COLLATION', ['case' => $label, 'equal' => $expectedEqual, 'like' => $expectedLike, 'sameActivityConflict' => $expectedEqual, 'otherActivityAllowed' => true]);
    }
    $passed[] = 'name_collation_matrix';
} finally {
    $db->rollBack();
}
requireGroupsPreflight($snapshot() == $before, 'Baseline schema or rows changed.');
foreach (array_keys($expected) as $table) {
    requireGroupsPreflight($db->table($table)->count() === 0, 'Candidate fixture rows remained: '.$table);
}
emitGroupsPreflight('GROUPS_PREFLIGHT_RESULT', ['passed' => $passed, 'count' => count($passed), 'candidateTables' => count($expected), 'collationPairs' => count($observations), 'baselineRowsAndSchemaPreserved' => true, 'migrationRecordsUnchanged' => 16, 'scope' => 'candidate DDL only; no registered migration or F02 acceptance']);

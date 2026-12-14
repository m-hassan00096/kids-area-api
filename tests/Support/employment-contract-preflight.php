<?php

use App\Services\Select\SelectRegistry;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Support\PermissionCatalogue;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $failure): void {
    fwrite(STDERR, 'Contract preflight aborted: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

function requireContractPreflight(bool $condition, string $reason): void
{
    if (! $condition) {
        fwrite(STDERR, $reason.PHP_EOL);
        throw new RuntimeException($reason);
    }
}

function emitContractPreflight(string $label, array $data): void
{
    echo $label.' '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
}

function contractPreflightRejected(string $label, Closure $operation, int|array $code, string|array|null $constraint = null): void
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
        emitContractPreflight('CONTRACT_PREFLIGHT_REJECTION', [
            'case' => $label,
            'code' => $actual,
            'constraint' => $constraint,
            'matchedConstraint' => $matchedConstraint,
            'constraintMatched' => $matches,
        ]);
        requireContractPreflight(in_array($actual, (array) $code, true) && $matches, 'Unexpected MySQL rejection: '.$label);

        return;
    }

    requireContractPreflight(false, 'Unexpected accepted invalid fixture: '.$label);
}

$db = DB::connection();
requireContractPreflight(getenv('GITHUB_ACTIONS') === 'true'
    && getenv('CONTRACT_PREFLIGHT_ISOLATED_JOB') === '1'
    && getenv('DB_URL') === '' && ! $db->getConfig('unix_socket')
    && $app->environment('testing') && $db->getDriverName() === 'mysql'
    && $db->getConfig('host') === '127.0.0.1' && (string) $db->getConfig('port') === '3306'
    && $db->getDatabaseName() === 'kids_area_test' && $db->getConfig('username') === 'kids_area_ci'
    && config('permission.teams') === false, 'Unsafe Contract preflight environment.');

$server = $db->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset, @@character_set_connection AS connection_charset');
requireContractPreflight($server->db === 'kids_area_test' && str_starts_with($server->principal, 'kids_area_ci@')
    && preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version) === 1
    && version_compare($version[0], '8.0.16', '>=')
    && $server->engine === 'InnoDB'
    && (str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') || str_contains($server->sql_mode, 'STRICT_ALL_TABLES'))
    && str_contains($server->sql_mode, 'NO_ZERO_DATE')
    && str_contains($server->sql_mode, 'NO_ZERO_IN_DATE')
    && $server->utc_offset === '00:00:00' && config('app.timezone') === 'UTC'
    && $server->connection_charset === 'utf8mb4', 'Unsafe or incompatible Contract preflight server.');
requireContractPreflight((int) $db->selectOne('SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->total === 0,
    'Contract preflight requires a new empty isolated service database; never resets one.');
$packages = [];
foreach (['laravel/framework', 'laravel/sanctum', 'nwidart/laravel-modules', 'spatie/laravel-permission', 'spatie/laravel-query-builder', 'phpunit/phpunit', 'laravel/pint'] as $package) {
    if ($package === 'laravel/pint') {
        $packages[$package] = require __DIR__.'/isolated-pint-version.php';

        continue;
    }

    $packages[$package] = InstalledVersions::getPrettyVersion($package);
}
emitContractPreflight('CONTRACT_PREFLIGHT_ENV', ['php' => PHP_VERSION, 'mysql' => $server->version, 'engine' => $server->engine, 'strictMode' => $server->sql_mode, 'utcOffset' => $server->utc_offset, 'packages' => $packages]);

// Exact F01 migration baseline, independent of F02 discovery.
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
];
requireContractPreflight(Artisan::call('migrate', ['--force' => true, '--path' => $baselinePaths]) === 0, 'F01 baseline migration failed.');
$expectedMigrations = array_map(static fn (string $path): string => basename($path, '.php'), $baselinePaths);
requireContractPreflight($db->table('migrations')->orderBy('id')->pluck('migration')->all() === $expectedMigrations, 'Unexpected baseline migration records.');
$baselineTables = ['activities', 'children', 'customers', 'employees', 'guardians', 'identity_feature_provisions', 'identity_login_throttles', 'jobs', 'migrations', 'model_has_permissions', 'model_has_roles', 'permissions', 'role_has_permissions', 'roles', 'sessions', 'users'];
$engines = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->orderBy('TABLE_NAME')->pluck('ENGINE', 'TABLE_NAME')->all();
requireContractPreflight(array_keys($engines) === $baselineTables && array_unique(array_values($engines)) === ['InnoDB'], 'Unexpected baseline tables/engines.');
$parents = $db->select("SELECT TABLE_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('employees','users') AND COLUMN_NAME = 'id' ORDER BY TABLE_NAME");
requireContractPreflight(count($parents) === 2, 'Missing parent ID columns.');
foreach ($parents as $parent) {
    requireContractPreflight($parent->type === 'bigint unsigned' && $parent->nullable === 'NO', 'Unexpected FK parent type.');
}
$providers = (new ReflectionProperty(SelectRegistry::class, 'providers'))->getValue(app(SelectRegistry::class));
requireContractPreflight(count(PermissionCatalogue::keys(includeClassExceptions: false)) === 52
    && count(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ActivityPermissions::classKeys())) === 48
    && count(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), ActivityPermissions::groupKeys(), ActivityPermissions::classKeys())) === 43
    && count(array_diff(PermissionCatalogue::keys(includeClassExceptions: false), EmployeesPermissions::contractKeys(), ActivityPermissions::groupKeys(), ActivityPermissions::classKeys())) === 37
    && count(EmployeesPermissions::contractKeys()) === 6 && count($providers) === 20
    && isset($providers['compensationTypes'], $providers['contractStatuses'], $providers['groups'], $providers['activeGroups'], $providers['trainers'])
    && count($app->make('router')->getRoutes()) === 61, 'Unexpected current F03 runtime inventory.');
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
    requireContractPreflight($before[$table]['count'] === ($table === 'migrations' ? 15 : 0), 'Unexpected baseline rows.');
}
emitContractPreflight('CONTRACT_PREFLIGHT_BASELINE', ['migrations' => $expectedMigrations, 'tables' => $baselineTables, 'historicalRoutes' => 46, 'routes' => 61, 'definitions' => 37, 'currentDefinitions' => 52, 'historicalProviders' => 15, 'providers' => 20]);

// Reviewed candidate DDL only; not a registered migration.
$db->statement(<<<'SQL'
    CREATE TABLE employment_contracts (
     id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
     employee_id BIGINT UNSIGNED NOT NULL,
     compensation_type TINYINT UNSIGNED NOT NULL,
     monthly_salary DECIMAL(12,2) NULL,
     class_rate DECIMAL(12,2) NULL,
     start_date DATE NOT NULL,
     end_date DATE NULL,
     notes TEXT NULL,
     termination_reason TEXT NULL,
     version INT UNSIGNED NOT NULL DEFAULT 1,
     created_by_user_id BIGINT UNSIGNED NOT NULL,
     updated_by_user_id BIGINT UNSIGNED NULL,
     created_at TIMESTAMP NOT NULL,
     updated_at TIMESTAMP NOT NULL,
     PRIMARY KEY (id),
     UNIQUE KEY uq_contracts_employee_start (employee_id,start_date),
     KEY ix_contracts_created_by (created_by_user_id),
     KEY ix_contracts_updated_by (updated_by_user_id),
     CONSTRAINT fk_contracts_employee FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT fk_contracts_created_by FOREIGN KEY (created_by_user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT fk_contracts_updated_by FOREIGN KEY (updated_by_user_id) REFERENCES users(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
     CONSTRAINT chk_contracts_type CHECK (compensation_type IN (1,2,3)),
     CONSTRAINT chk_contracts_dates CHECK (end_date IS NULL OR end_date >= start_date),
     CONSTRAINT chk_contracts_compensation CHECK (
      (compensation_type=1 AND monthly_salary IS NOT NULL AND monthly_salary>0 AND class_rate IS NULL)
      OR (compensation_type=2 AND monthly_salary IS NULL AND class_rate IS NOT NULL AND class_rate>0)
      OR (compensation_type=3 AND monthly_salary IS NOT NULL AND monthly_salary>0 AND class_rate IS NOT NULL AND class_rate>0)
     ),
     CONSTRAINT chk_contracts_version CHECK (version>0),
     CONSTRAINT chk_contracts_notes_length CHECK (notes IS NULL OR CHAR_LENGTH(notes)<=2000),
     CONSTRAINT chk_contracts_reason CHECK (termination_reason IS NULL OR (CHAR_LENGTH(TRIM(termination_reason))>0 AND CHAR_LENGTH(termination_reason)<=2000))
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

$columns = $db->select("SELECT COLUMN_NAME AS name, COLUMN_TYPE AS type, IS_NULLABLE AS nullable, COLUMN_DEFAULT AS default_value FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' ORDER BY ORDINAL_POSITION");
$actual = [];
foreach ($columns as $column) {
    $actual[$column->name] = [$column->type, $column->nullable];
}
$expected = [
    'id' => ['bigint unsigned', 'NO'],
    'employee_id' => ['bigint unsigned', 'NO'],
    'compensation_type' => ['tinyint unsigned', 'NO'],
    'monthly_salary' => ['decimal(12,2)', 'YES'],
    'class_rate' => ['decimal(12,2)', 'YES'],
    'start_date' => ['date', 'NO'],
    'end_date' => ['date', 'YES'],
    'notes' => ['text', 'YES'],
    'termination_reason' => ['text', 'YES'],
    'version' => ['int unsigned', 'NO'],
    'created_by_user_id' => ['bigint unsigned', 'NO'],
    'updated_by_user_id' => ['bigint unsigned', 'YES'],
    'created_at' => ['timestamp', 'NO'],
    'updated_at' => ['timestamp', 'NO'],
];
requireContractPreflight($actual === $expected && (string) $columns[9]->default_value === '1', 'Candidate columns/default mismatch.');
$indexes = $db->select("SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, COLUMN_NAME AS column_name FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' ORDER BY INDEX_NAME, SEQ_IN_INDEX");
$indexMap = [];
foreach ($indexes as $index) {
    $indexMap[$index->name][] = [$index->column_name, (int) $index->non_unique];
}
ksort($indexMap, SORT_STRING);
$expectedIndexes = [
    'PRIMARY' => [['id', 0]],
    'ix_contracts_created_by' => [['created_by_user_id', 1]],
    'ix_contracts_updated_by' => [['updated_by_user_id', 1]],
    'uq_contracts_employee_start' => [['employee_id', 0], ['start_date', 0]],
];
requireContractPreflight($indexMap === $expectedIndexes, 'Candidate indexes mismatch.');
$fks = $db->select("SELECT CONSTRAINT_NAME AS name, REFERENCED_TABLE_NAME AS parent, DELETE_RULE AS delete_rule, UPDATE_RULE AS update_rule FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' ORDER BY CONSTRAINT_NAME");
requireContractPreflight(count($fks) === 3, 'Candidate FK count mismatch.');
$fkMap = [];
foreach ($fks as $fk) {
    $fkMap[$fk->name] = $fk->parent;
    requireContractPreflight($fk->delete_rule === 'RESTRICT' && $fk->update_rule === 'RESTRICT', 'Candidate FK rule mismatch.');
}
requireContractPreflight($fkMap === ['fk_contracts_created_by' => 'users', 'fk_contracts_employee' => 'employees', 'fk_contracts_updated_by' => 'users'], 'Candidate FK target mismatch.');
$checks = $db->select("SELECT CONSTRAINT_NAME AS name, ENFORCED AS enforced FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'employment_contracts' AND CONSTRAINT_TYPE = 'CHECK' ORDER BY CONSTRAINT_NAME");
requireContractPreflight(array_map(static fn (object $row): string => $row->name, $checks) === ['chk_contracts_compensation', 'chk_contracts_dates', 'chk_contracts_notes_length', 'chk_contracts_reason', 'chk_contracts_type', 'chk_contracts_version'], 'Candidate CHECK inventory mismatch.');
foreach ($checks as $check) {
    requireContractPreflight($check->enforced === 'YES', 'Candidate CHECK not enforced.');
}
emitContractPreflight('CONTRACT_PREFLIGHT_DDL', ['columns' => $actual, 'indexes' => $indexMap, 'foreignKeys' => $fkMap, 'checks' => count($checks)]);

$passed = [];
$db->beginTransaction();
try {
    $actor = $db->table('users')->insertGetId(['name' => 'Synthetic actor', 'username' => 'contract.fixture', 'password' => 'synthetic-not-a-login']);
    $job = $db->table('jobs')->insertGetId(['name' => 'Synthetic contract job']);
    $employee = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic employee', 'attendance_type' => 1]);
    $other = $db->table('employees')->insertGetId(['job_id' => $job, 'name' => 'Synthetic other', 'attendance_type' => 2]);
    $valid = [
        'employee_id' => $employee,
        'compensation_type' => 1,
        'monthly_salary' => '4000.00',
        'class_rate' => null,
        'start_date' => '2027-01-01',
        'end_date' => '2027-01-31',
        'notes' => null,
        'termination_reason' => null,
        'created_by_user_id' => $actor,
        'updated_by_user_id' => null,
        'created_at' => '2026-11-30 12:00:00',
        'updated_at' => '2026-11-30 12:00:00',
    ];
    $insert = static fn (array $fields = []): int => $db->table('employment_contracts')->insertGetId(array_replace($valid, $fields));
    $first = $insert();
    $second = $insert(['compensation_type' => 2, 'monthly_salary' => null, 'class_rate' => '0.01', 'start_date' => '2027-02-01', 'end_date' => '2027-02-01']);
    $third = $insert(['compensation_type' => 3, 'monthly_salary' => '9999999999.99', 'class_rate' => '150.00', 'start_date' => '2027-03-01', 'end_date' => null, 'notes' => str_repeat('ع', 2000), 'updated_by_user_id' => $actor]);
    $insert(['employee_id' => $other]);
    $row = $db->table('employment_contracts')->where('id', $third)->first();
    requireContractPreflight($row->monthly_salary === '9999999999.99' && $row->class_rate === '150.00'
        && (int) $row->version === 1 && $row->end_date === null && mb_strlen($row->notes) === 2000, 'Exact monetary/default/text round-trip failed.');
    $passed[] = 'valid_three_types_one_day_open_end_distinct_employee_exact_decimal';
    $reject = static function (string $label, array $fields, int|array $code, string|array|null $constraint = null) use ($insert, &$passed): void {
        contractPreflightRejected($label, static fn () => $insert(array_replace(['start_date' => '2028-01-01', 'end_date' => '2028-01-31'], $fields)), $code, $constraint);
        $passed[] = $label;
    };
    // An invalid enum violates both reviewed CHECKs. MySQL can report either
    // first; still require 3819 and one of these exact named constraints.
    $reject('invalid_type', ['compensation_type' => 4], 3819, ['chk_contracts_type', 'chk_contracts_compensation']);
    $reject('fixed_missing_amount', ['monthly_salary' => null], 3819, 'chk_contracts_compensation');
    $reject('fixed_zero_amount', ['monthly_salary' => '0.00'], 3819, 'chk_contracts_compensation');
    $reject('fixed_negative_amount', ['monthly_salary' => '-1.00'], 3819, 'chk_contracts_compensation');
    $reject('fixed_unused_class_rate', ['class_rate' => '1.00'], 3819, 'chk_contracts_compensation');
    $reject('class_missing_rate', ['compensation_type' => 2, 'monthly_salary' => null], 3819, 'chk_contracts_compensation');
    $reject('class_unused_salary', ['compensation_type' => 2, 'class_rate' => '1.00'], 3819, 'chk_contracts_compensation');
    $reject('class_zero_rate', ['compensation_type' => 2, 'monthly_salary' => null, 'class_rate' => '0.00'], 3819, 'chk_contracts_compensation');
    $reject('combined_missing_rate', ['compensation_type' => 3], 3819, 'chk_contracts_compensation');
    $reject('combined_missing_salary', ['compensation_type' => 3, 'monthly_salary' => null, 'class_rate' => '1.00'], 3819, 'chk_contracts_compensation');
    $reject('combined_negative_rate', ['compensation_type' => 3, 'class_rate' => '-1.00'], 3819, 'chk_contracts_compensation');
    $reject('end_before_start', ['end_date' => '2027-12-31'], 3819, 'chk_contracts_dates');
    $reject('invalid_calendar_date', ['start_date' => '2028-02-30'], 1292);
    $reject('zero_date', ['start_date' => '0000-00-00'], 1292);
    $reject('missing_start', ['start_date' => null], 1048);
    $reject('amount_overflow', ['monthly_salary' => '10000000000.00'], 1264);
    $reject('zero_version', ['version' => 0], 3819, 'chk_contracts_version');
    $reject('long_notes', ['notes' => str_repeat('ع', 2001)], 3819, 'chk_contracts_notes_length');
    $reject('blank_reason', ['termination_reason' => '   '], 3819, 'chk_contracts_reason');
    $reject('long_reason', ['termination_reason' => str_repeat('ع', 2001)], 3819, 'chk_contracts_reason');
    $reject('missing_employee', ['employee_id' => 999999], 1452, 'fk_contracts_employee');
    $reject('missing_creator', ['created_by_user_id' => 999999], 1452, 'fk_contracts_created_by');
    $reject('missing_editor', ['updated_by_user_id' => 999999], 1452, 'fk_contracts_updated_by');
    $reject('duplicate_start', ['start_date' => '2027-01-01', 'end_date' => '2027-01-31'], 1062, 'uq_contracts_employee_start');
    contractPreflightRejected('restrict_employee_delete', static fn () => $db->table('employees')->where('id', $employee)->delete(), 1451, 'fk_contracts_employee');
    contractPreflightRejected('restrict_actor_delete', static fn () => $db->table('users')->where('id', $actor)->delete(), 1451);
    contractPreflightRejected('invalid_update', static fn () => $db->table('employment_contracts')->where('id', $first)->update(['monthly_salary' => null]), 3819, 'chk_contracts_compensation');
    requireContractPreflight($db->table('employment_contracts')->count() === 4 && $db->table('employment_contracts')->where('id', $second)->exists(), 'Invalid writes changed retained fixtures.');
    array_push($passed, 'restrict_employee_delete', 'restrict_actor_delete', 'invalid_update');
} finally {
    $db->rollBack();
}
requireContractPreflight($snapshot() == $before && $db->table('employment_contracts')->count() === 0, 'Candidate fixture changed baseline rows.');
emitContractPreflight('CONTRACT_PREFLIGHT_RESULT', [
    'passed' => $passed,
    'count' => count($passed),
    'baselineRowsAndSchemaPreserved' => true,
    'migrationRecordsUnchanged' => 15,
    'scope' => 'candidate DDL only; overlap, precision validation, authorization and F02 acceptance remain unverified',
]);

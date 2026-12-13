<?php

use App\Services\Select\SelectRegistry;
use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Support\ActivityPermissions;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Models\User;
use Modules\Identity\Services\IdentityAccess;
use Modules\Identity\Services\IdentityMutex;
use Modules\Identity\Support\IdentityPermissions;
use Modules\Identity\Support\PermissionCatalogue;
use Modules\People\Support\CustomerPermissions;
use Modules\People\Support\FamilyPermissions;
use Tests\Support\AuthenticationHttpServer;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $failure): void {
    // Never print raw exceptions, SQL or bindings, even in this synthetic probe.
    fwrite(STDERR, 'Employee preflight aborted: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

function requireEmployeePreflight(bool $condition, string $reason): void
{
    if (! $condition) {
        fwrite(STDERR, $reason.PHP_EOL);
        throw new RuntimeException($reason);
    }
}

function emitEmployeePreflight(string $label, array $data): void
{
    echo $label.' '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
}

function employeePreflightRejected(string $label, Closure $operation, int|array $code, ?string $constraint = null): void
{
    $expected = (array) $code;
    try {
        $operation();
    } catch (QueryException $failure) {
        $actual = (int) ($failure->errorInfo[1] ?? 0);
        $state = (string) ($failure->errorInfo[0] ?? '');
        $matchesConstraint = $constraint === null || str_contains((string) ($failure->errorInfo[2] ?? ''), $constraint);
        emitEmployeePreflight('EMPLOYEE_PREFLIGHT_REJECTION', [
            'case' => $label,
            'expectedCodes' => $expected,
            'actualCode' => $actual,
            'sqlState' => $state,
            'constraint' => $constraint,
            'constraintMatched' => $matchesConstraint,
        ]);
        requireEmployeePreflight(in_array($actual, $expected, true) && $matchesConstraint, 'Unexpected MySQL rejection for '.$label.'.');
        if (in_array($actual, [1062, 1451, 1452], true)) {
            requireEmployeePreflight($state === '23000', 'Unexpected constraint SQLSTATE.');
        }

        return;
    }

    emitEmployeePreflight('EMPLOYEE_PREFLIGHT_UNEXPECTED_ACCEPT', ['case' => $label]);
    requireEmployeePreflight(false, 'MySQL accepted invalid synthetic fixture: '.$label.'.');
}

$db = DB::connection();
requireEmployeePreflight(getenv('GITHUB_ACTIONS') === 'true'
    && getenv('EMPLOYEE_PREFLIGHT_ISOLATED_JOB') === '1'
    && getenv('DB_URL') === '' && ! $db->getConfig('unix_socket')
    && $app->environment('testing') && $db->getDriverName() === 'mysql'
    && $db->getConfig('host') === '127.0.0.1' && (string) $db->getConfig('port') === '3306'
    && $db->getDatabaseName() === 'kids_area_test' && $db->getConfig('username') === 'kids_area_ci'
    && config('permission.teams') === false, 'Unsafe Employee preflight environment.');

$server = $db->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset, @@character_set_connection AS connection_charset, @@collation_connection AS connection_collation');
requireEmployeePreflight($server->db === 'kids_area_test' && str_starts_with($server->principal, 'kids_area_ci@')
    && preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version) === 1
    && version_compare($version[0], '8.0.16', '>=')
    && $server->engine === 'InnoDB'
    && (str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') || str_contains($server->sql_mode, 'STRICT_ALL_TABLES'))
    && $server->utc_offset === '00:00:00' && config('app.timezone') === 'UTC'
    && $server->connection_charset === 'utf8mb4'
    && extension_loaded('gd') && extension_loaded('fileinfo'), 'Unsafe or incompatible Employee preflight server.');
requireEmployeePreflight((int) $db->selectOne('SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->total === 0,
    'Employee preflight requires a new empty isolated service database; it never resets one.');

$collations = $db->table('information_schema.COLLATIONS')->whereIn('COLLATION_NAME', ['ascii_bin', 'utf8mb4_unicode_ci'])
    ->orderBy('COLLATION_NAME')->get(['COLLATION_NAME as name', 'CHARACTER_SET_NAME as charset', 'PAD_ATTRIBUTE as pad']);
requireEmployeePreflight($collations->pluck('charset', 'name')->all() === ['ascii_bin' => 'ascii', 'utf8mb4_unicode_ci' => 'utf8mb4'], 'Candidate collations unavailable.');
$packages = [];
foreach (['laravel/framework', 'laravel/sanctum', 'nwidart/laravel-modules', 'spatie/laravel-permission', 'spatie/laravel-query-builder', 'laravel/pint', 'phpunit/phpunit'] as $package) {
    if ($package === 'laravel/pint') {
        $packages[$package] = require __DIR__.'/isolated-pint-version.php';

        continue;
    }

    $packages[$package] = InstalledVersions::getPrettyVersion($package);
}
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_ENV', [
    'php' => PHP_VERSION,
    'mysql' => $server->version,
    'engine' => $server->engine,
    'strictMode' => $server->sql_mode,
    'utcOffset' => $server->utc_offset,
    'connectionCollation' => $server->connection_collation,
    'collations' => $collations->all(),
    'packages' => $packages,
    'gd' => true,
    'fileinfo' => true,
]);

// Exact merged thirteen-migration baseline, independent of future Employee migrations.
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
];
requireEmployeePreflight(Artisan::call('migrate', ['--force' => true, '--path' => $baselinePaths]) === 0, 'Existing baseline migration failed.');
$expectedMigrations = array_map(static fn (string $path): string => basename($path, '.php'), $baselinePaths);
$migrations = $db->table('migrations')->orderBy('migration')->pluck('migration')->all();
requireEmployeePreflight($migrations === $expectedMigrations, 'Unexpected migration inventory.');
$baselineTables = ['activities', 'children', 'customers', 'guardians', 'identity_feature_provisions', 'identity_login_throttles', 'migrations', 'model_has_permissions', 'model_has_roles', 'permissions', 'role_has_permissions', 'roles', 'sessions', 'users'];
$engines = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->orderBy('TABLE_NAME')->pluck('ENGINE', 'TABLE_NAME')->all();
requireEmployeePreflight(array_keys($engines) === $baselineTables && array_unique(array_values($engines)) === ['InnoDB'], 'Unexpected baseline schema.');
$snapshot = static function () use ($db, $baselineTables): array {
    $state = [];
    foreach ($baselineTables as $table) {
        $state[$table] = [
            // InnoDB rolls back inserted rows, not allocated AUTO_INCREMENT IDs.
            // Compare actual DDL structure and row counts, not sequence counters.
            'ddl' => array_map(static fn (string $value): string => preg_replace('/ AUTO_INCREMENT=[0-9]+/', '', $value), (array) $db->selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96))),
            'count' => $db->table($table)->count(),
        ];
    }
    $state['migrationRows'] = $db->table('migrations')->orderBy('id')->get()->all();

    return $state;
};
$before = $snapshot();
requireEmployeePreflight($before['migrations']['count'] === 13, 'Expected thirteen historical migrations.');
foreach ($baselineTables as $table) {
    if ($table !== 'migrations') {
        requireEmployeePreflight($before[$table]['count'] === 0, 'Expected empty baseline business tables.');
    }
}
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_BASELINE', ['migrations' => $migrations, 'engines' => $engines, 'businessRows' => 0]);

$baselineDefinitions = IdentityPermissions::CATALOGUE + ActivityPermissions::CATALOGUE + CustomerPermissions::CATALOGUE + FamilyPermissions::CATALOGUE;
requireEmployeePreflight(PermissionCatalogue::definitions(includeClassExceptions: false) === $baselineDefinitions + EmployeesPermissions::CATALOGUE + EmployeesPermissions::CONTRACT_CATALOGUE + ActivityPermissions::GROUP_CATALOGUE + ActivityPermissions::CLASS_CATALOGUE, 'Unexpected actual permission catalogue.');
$registered = (new ReflectionProperty(SelectRegistry::class, 'providers'))->getValue(app(SelectRegistry::class));
$providerKeys = array_keys($registered);
sort($providerKeys, SORT_STRING);
requireEmployeePreflight(count($baselineDefinitions) === 27 && $providerKeys === [
    'activeActivities', 'activeGroups', 'activities', 'attendanceTypes', 'childFilterGuardians', 'compensationTypes', 'contractStatuses', 'customers', 'employeeStatuses', 'genders', 'groups', 'guardianRelationships',
    'guardians', 'jobStatuses', 'jobs', 'peopleStatuses', 'permissions', 'roles', 'trainers', 'userFilterRoles',
], 'Unexpected historical permission definitions or current Select providers.');
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_CATALOGUE', ['definitions' => count($baselineDefinitions), 'currentDefinitions' => count(PermissionCatalogue::keys(includeClassExceptions: false)), 'selectProviders' => $providerKeys]);

// Candidate DDL from the reviewed plan; isolated service only, never registered as migrations.
$db->statement(<<<'SQL'
    CREATE TABLE jobs (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      name VARCHAR(255) NOT NULL,
      is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
      created_at TIMESTAMP NULL,
      updated_at TIMESTAMP NULL,
      PRIMARY KEY (id),
      UNIQUE KEY uq_jobs_name (name),
      CONSTRAINT chk_jobs_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
      CONSTRAINT chk_jobs_status CHECK (is_active IN (0,1))
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

$db->statement(<<<'SQL'
    CREATE TABLE employees (
      id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      job_id BIGINT UNSIGNED NOT NULL,
      user_id BIGINT UNSIGNED NULL DEFAULT NULL,
      name VARCHAR(255) NOT NULL,
      phone VARCHAR(11) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
      address VARCHAR(500) NULL DEFAULT NULL,
      photo_path VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
      attendance_type TINYINT UNSIGNED NOT NULL,
      notes TEXT NULL,
      is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
      created_at TIMESTAMP NULL,
      updated_at TIMESTAMP NULL,
      PRIMARY KEY (id),
      KEY ix_employees_job_id (job_id),
      UNIQUE KEY uq_employees_user_id (user_id),
      UNIQUE KEY uq_employees_phone (phone),
      UNIQUE KEY uq_employees_photo_path (photo_path),
      CONSTRAINT fk_employees_job FOREIGN KEY (job_id)
        REFERENCES jobs (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
      CONSTRAINT fk_employees_user FOREIGN KEY (user_id)
        REFERENCES users (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
      CONSTRAINT chk_employees_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
      CONSTRAINT chk_employees_phone CHECK (
        phone IS NULL OR (CHAR_LENGTH(phone) = 11 AND phone NOT REGEXP '[^0-9]')
      ),
      CONSTRAINT chk_employees_attendance_type CHECK (attendance_type IN (1,2)),
      CONSTRAINT chk_employees_status CHECK (is_active IN (0,1)),
      CONSTRAINT chk_employees_notes CHECK (notes IS NULL OR CHAR_LENGTH(notes) <= 2000)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

$expectedIndexes = [
    'jobs' => ['PRIMARY' => [0, 'id'], 'uq_jobs_name' => [0, 'name']],
    'employees' => [
        'PRIMARY' => [0, 'id'],
        'ix_employees_job_id' => [1, 'job_id'],
        'uq_employees_phone' => [0, 'phone'],
        'uq_employees_photo_path' => [0, 'photo_path'],
        'uq_employees_user_id' => [0, 'user_id'],
    ],
];
$expectedChecks = [
    'jobs' => ['chk_jobs_name', 'chk_jobs_status'],
    'employees' => ['chk_employees_attendance_type', 'chk_employees_name', 'chk_employees_notes', 'chk_employees_phone', 'chk_employees_status'],
];
$expectedColumns = [
    'jobs' => [
        'id' => ['bigint unsigned', 'NO', null, null],
        'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
        'is_active' => ['tinyint unsigned', 'NO', null, '1'],
        'created_at' => ['timestamp', 'YES', null, null],
        'updated_at' => ['timestamp', 'YES', null, null],
    ],
    'employees' => [
        'id' => ['bigint unsigned', 'NO', null, null],
        'job_id' => ['bigint unsigned', 'NO', null, null],
        'user_id' => ['bigint unsigned', 'YES', null, null],
        'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
        'phone' => ['varchar(11)', 'YES', 'ascii_bin', null],
        'address' => ['varchar(500)', 'YES', 'utf8mb4_unicode_ci', null],
        'photo_path' => ['varchar(255)', 'YES', 'ascii_bin', null],
        'attendance_type' => ['tinyint unsigned', 'NO', null, null],
        'notes' => ['text', 'YES', 'utf8mb4_unicode_ci', null],
        'is_active' => ['tinyint unsigned', 'NO', null, '1'],
        'created_at' => ['timestamp', 'YES', null, null],
        'updated_at' => ['timestamp', 'YES', null, null],
    ],
];
$ddl = [];
foreach ($expectedColumns as $table => $expected) {
    $columns = $db->table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->orderBy('ORDINAL_POSITION')->get(['COLUMN_NAME as name', 'COLUMN_TYPE as type', 'IS_NULLABLE as nullable', 'COLLATION_NAME as collation_name', 'COLUMN_DEFAULT as default_value', 'EXTRA as extra']);
    $actual = [];
    foreach ($columns as $column) {
        $actual[$column->name] = [$column->type, $column->nullable, $column->collation_name, $column->default_value === null ? null : (string) $column->default_value];
    }
    requireEmployeePreflight($actual === $expected && $columns->first()->extra === 'auto_increment', 'Unexpected column metadata: '.$table);
    $indexes = $db->table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get(['INDEX_NAME as name', 'COLUMN_NAME as column_name', 'NON_UNIQUE as non_unique']);
    $actualIndexes = [];
    foreach ($indexes as $index) {
        requireEmployeePreflight(! isset($actualIndexes[$index->name]), 'Unexpected multi-column index.');
        $actualIndexes[$index->name] = [(int) $index->non_unique, $index->column_name];
    }
    // INFORMATION_SCHEMA ordering follows its own collation, not PHP key order.
    $expectedIndexSet = $expectedIndexes[$table];
    ksort($actualIndexes, SORT_STRING);
    ksort($expectedIndexSet, SORT_STRING);
    emitEmployeePreflight('EMPLOYEE_PREFLIGHT_INDEXES', ['table' => $table, 'actual' => $actualIndexes]);
    requireEmployeePreflight($actualIndexes === $expectedIndexSet, 'Unexpected indexes: '.$table);
    $checks = $db->table('information_schema.TABLE_CONSTRAINTS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->where('CONSTRAINT_TYPE', 'CHECK')->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME as name', 'ENFORCED as enforced']);
    requireEmployeePreflight($checks->pluck('name')->all() === $expectedChecks[$table]
        && $checks->every(static fn (object $check): bool => $check->enforced === 'YES'), 'Unexpected CHECK enforcement: '.$table);
    $metadata = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->first(['ENGINE as engine', 'TABLE_COLLATION as collation_name']);
    requireEmployeePreflight($metadata->engine === 'InnoDB' && $metadata->collation_name === 'utf8mb4_unicode_ci', 'Unexpected table engine/collation.');
    $ddl[$table] = ['columns' => $actual, 'indexes' => $actualIndexes, 'checks' => $checks->all()];
}
$foreign = $db->table('information_schema.REFERENTIAL_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'employees')
    ->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME as name', 'REFERENCED_TABLE_NAME as parent', 'UPDATE_RULE as update_rule', 'DELETE_RULE as delete_rule']);
requireEmployeePreflight($foreign->pluck('parent', 'name')->all() === ['fk_employees_job' => 'jobs', 'fk_employees_user' => 'users']
    && $foreign->every(static fn (object $key): bool => $key->update_rule === 'RESTRICT' && $key->delete_rule === 'RESTRICT'), 'Unexpected foreign key metadata.');
$foreignColumns = $db->table('information_schema.KEY_COLUMN_USAGE')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'employees')
    ->whereIn('CONSTRAINT_NAME', ['fk_employees_job', 'fk_employees_user'])->orderBy('CONSTRAINT_NAME')
    ->get(['CONSTRAINT_NAME as name', 'COLUMN_NAME as source', 'REFERENCED_COLUMN_NAME as target']);
requireEmployeePreflight($foreignColumns->pluck('source', 'name')->all() === ['fk_employees_job' => 'job_id', 'fk_employees_user' => 'user_id']
    && $foreignColumns->every(static fn (object $key): bool => $key->target === 'id'), 'Unexpected foreign key columns.');
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_DDL', ['tables' => $ddl, 'foreignKeys' => $foreign->all(), 'foreignKeyColumns' => $foreignColumns->all()]);

$job = static fn (string $name, array $fields = []): int => $db->table('jobs')->insertGetId(array_replace(['name' => $name], $fields));
$employee = static fn (int $jobId, string $name, array $fields = []): int => $db->table('employees')->insertGetId(array_replace(['job_id' => $jobId, 'name' => $name, 'attendance_type' => 1], $fields));
$observations = [];
$literal = [];
$passed = [];
$db->beginTransaction();
try {
    $a = $job('Synthetic active job');
    $b = $job('Synthetic inactive job', ['is_active' => 0]);
    $user = $db->table('users')->insertGetId(['name' => 'Synthetic account', 'username' => 'synthetic.preflight', 'password' => AuthenticationHttpServer::TEST_DUMMY]);
    $c = $employee($a, 'Synthetic same name');
    $d = $employee($b, 'Synthetic same name', ['attendance_type' => 2, 'is_active' => 0, 'notes' => str_repeat('ع', 2000)]);
    $e = $employee($a, 'Synthetic linked', ['user_id' => $user, 'phone' => '01234567890', 'photo_path' => str_repeat('a', 32).'.png']);
    requireEmployeePreflight((int) $db->table('jobs')->where('id', $a)->value('is_active') === 1
        && (int) $db->table('employees')->where('id', $c)->value('is_active') === 1
        && $db->table('employees')->whereNull('phone')->count() === 2
        && $db->table('employees')->whereNull('user_id')->count() === 2
        && $db->table('employees')->whereNull('photo_path')->count() === 2
        && $db->table('employees')->where('id', $e)->value('phone') === '01234567890'
        && (int) $db->table('employees')->where('id', $d)->value('attendance_type') === 2, 'Valid fixture values/defaults changed.');
    $passed = ['defaults', 'multiple_nullable_uniques', 'duplicate_employee_names_allowed', 'leading_zero_phone', 'valid_enum_and_notes_boundary'];
    $fixtureSnapshot = static fn (): array => [$db->table('jobs')->orderBy('id')->get()->all(), $db->table('employees')->orderBy('id')->get()->all(), $db->table('users')->orderBy('id')->get()->all()];
    $fixtureBefore = $fixtureSnapshot();
    $cases = [
        ['duplicate_job_active', fn () => $job('Synthetic active job'), 1062, 'uq_jobs_name'],
        ['duplicate_job_inactive', fn () => $job('Synthetic inactive job'), 1062, 'uq_jobs_name'],
        ['duplicate_job_update', fn () => $db->table('jobs')->where('id', $a)->update(['name' => 'Synthetic inactive job']), 1062, 'uq_jobs_name'],
        ['blank_job', fn () => $job('   '), 3819, 'chk_jobs_name'],
        ['invalid_job_status', fn () => $job('Synthetic other', ['is_active' => 2]), 3819, 'chk_jobs_status'],
        ['long_job_name', fn () => $job(str_repeat('x', 256)), 1406, null],
        ['duplicate_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '01234567890']), 1062, 'uq_employees_phone'],
        ['duplicate_phone_update', fn () => $db->table('employees')->where('id', $d)->update(['phone' => '01234567890']), 1062, 'uq_employees_phone'],
        ['duplicate_user', fn () => $employee($a, 'Synthetic other', ['user_id' => $user]), 1062, 'uq_employees_user_id'],
        ['duplicate_photo', fn () => $employee($a, 'Synthetic other', ['photo_path' => str_repeat('a', 32).'.png']), 1062, 'uq_employees_photo_path'],
        ['short_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '0123456789']), 3819, 'chk_employees_phone'],
        ['long_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '012345678901']), 1406, null],
        ['letter_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '0123456789a']), 3819, 'chk_employees_phone'],
        ['space_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '01234 67890']), 3819, 'chk_employees_phone'],
        ['newline_phone', fn () => $employee($a, 'Synthetic other', ['phone' => "0123456789\n"]), 3819, 'chk_employees_phone'],
        ['non_ascii_phone', fn () => $employee($a, 'Synthetic other', ['phone' => '٠١٢٣٤٥٦٧٨٩٠']), [1366, 3854, 3988], null],
        ['blank_employee', fn () => $employee($a, '   '), 3819, 'chk_employees_name'],
        ['long_employee_name', fn () => $employee($a, str_repeat('x', 256)), 1406, null],
        ['invalid_attendance', fn () => $employee($a, 'Synthetic other', ['attendance_type' => 3]), 3819, 'chk_employees_attendance_type'],
        ['invalid_status', fn () => $employee($a, 'Synthetic other', ['is_active' => 2]), 3819, 'chk_employees_status'],
        ['long_notes', fn () => $employee($a, 'Synthetic other', ['notes' => str_repeat('ع', 2001)]), 3819, 'chk_employees_notes'],
        ['long_address', fn () => $employee($a, 'Synthetic other', ['address' => str_repeat('x', 501)]), 1406, null],
        ['missing_job', fn () => $employee(9999999, 'Synthetic other'), 1452, 'fk_employees_job'],
        ['missing_user', fn () => $employee($a, 'Synthetic other', ['user_id' => 9999999]), 1452, 'fk_employees_user'],
        ['restrict_job_delete', fn () => $db->table('jobs')->where('id', $b)->delete(), 1451, 'fk_employees_job'],
        ['restrict_job_update', fn () => $db->table('jobs')->where('id', $a)->update(['id' => 9999999]), 1451, 'fk_employees_job'],
        ['restrict_user_delete', fn () => $db->table('users')->where('id', $user)->delete(), 1451, 'fk_employees_user'],
        ['restrict_user_update', fn () => $db->table('users')->where('id', $user)->update(['id' => 9999999]), 1451, 'fk_employees_user'],
    ];
    foreach ($cases as [$label, $operation, $error, $constraint]) {
        employeePreflightRejected($label, $operation, $error, $constraint);
        requireEmployeePreflight($fixtureSnapshot() == $fixtureBefore, 'Invalid write changed fixture rows: '.$label);
        $passed[] = $label;
    }

    // Probe real equality and unique enforcement, including Arabic and Unicode.
    $pairs = [
        ['case', 'Alpha', 'alpha'], ['accent', 'Cafe', 'Café'],
        ['trailing_space', 'Tail', 'Tail '], ['canonical', 'Café', "Cafe\u{0301}"],
        ['arabic_diacritic', 'عمل', 'عَمَل'], ['alef_hamza', 'امل', 'أمل'],
        ['alef_madda', 'امل', 'آمل'], ['ya_maqsura', 'علي', 'على'],
        ['ta_marbuta', 'مدرسة', 'مدرسه'], ['tatweel', 'عمل', 'عـمل'],
        ['distinct', 'شيفت', 'حصص'],
    ];
    foreach ($pairs as $index => [$label, $left, $right]) {
        $left = 'Synthetic '.$index.' '.$left;
        $right = 'Synthetic '.$index.' '.$right;
        $first = $job($left);
        $equal = $db->table('jobs')->where('id', $first)->where('name', $right)->exists();
        $like = $db->table('jobs')->where('id', $first)->whereRaw("name LIKE ? ESCAPE '!'", [$right])->exists();
        if ($equal) {
            employeePreflightRejected('collation_'.$label, fn () => $job($right), 1062, 'uq_jobs_name');
        } else {
            $job($right);
        }
        $observations[] = ['case' => $label, 'equal' => $equal, 'like' => $like, 'uniqueConflict' => $equal];
    }
    $search = static function (int $jobId, string $term) use ($db): array {
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $db->table('employees')->where('job_id', $jobId)->where('is_active', 1)
            ->where(static function ($group) use ($pattern, $term): void {
                $group->whereRaw("name LIKE ? ESCAPE '!'", [$pattern]);
                if (preg_match('/\A[\x00-\x7F]*\z/', $term) === 1) {
                    $group->orWhereRaw("phone LIKE ? ESCAPE '!'", [$pattern]);
                }
            })->orderBy('id')->pluck('id')->map(static fn ($id): int => (int) $id)->all();
    };
    foreach (['%', '_', '!', '\\', ',', 'عينة'] as $index => $needle) {
        $j = $job('Synthetic search '.$index);
        $hit = $employee($j, 'Synthetic before '.$needle.' after');
        $employee($j, 'Synthetic inactive '.$needle, ['is_active' => 0]);
        $employee($j, 'Synthetic unrelated');
        $employee($b, 'Synthetic other job '.$needle);
        requireEmployeePreflight($search($j, $needle) === [$hit], 'Grouped literal employee search failed.');
        $literal[] = ['case' => 'name', 'needle' => $needle, 'matchedLiteral' => true];
    }
    requireEmployeePreflight($search($a, '345678') === [$e], 'Employee phone search failed.');
    $literal[] = ['case' => 'phone', 'matchedLiteral' => true];
} finally {
    $db->rollBack();
}

requireEmployeePreflight($db->table('jobs')->count() === 0 && $db->table('employees')->count() === 0, 'Fixture rows survived rollback.');
requireEmployeePreflight($snapshot() == $before, 'Historical baseline changed during Employee probe.');
$actualTables = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->orderBy('TABLE_NAME')->pluck('TABLE_NAME')->all();
$expectedTables = [...$baselineTables, 'jobs', 'employees'];
sort($expectedTables, SORT_STRING);
requireEmployeePreflight($actualTables === $expectedTables, 'Unexpected additional preflight table.');

// Feasibility only: use the actual Identity locking access check and synthetic
// candidate marker/link rows. This is NOT the future provisioner or route gate.
$baselineEssential = IdentityPermissions::ESSENTIAL;
$newKeys = [];
foreach (['jobs', 'employees'] as $resource) {
    foreach (['index', 'show', 'store', 'update', 'delete'] as $action) {
        $newKeys[] = 'employees.'.$resource.'.'.$action;
    }
}
$extraEssential = ['employees.employees.index', 'employees.employees.show', 'employees.employees.store'];
$targetEssential = [...$baselineEssential, ...$extraEssential];
$priorMarkers = ['activities.catalogue.v1', 'people.children_guardians.v1', 'people.customers.v1'];
$marker = 'employees.core.v1';
$access = app(IdentityAccess::class);
$activation = [];
$db->beginTransaction();
try {
    $role = static fn (string $name): int => $db->table('roles')->insertGetId(['name' => $name, 'guard_name' => 'web', 'is_active' => true]);
    $manager = $role('manager');
    $reception = $role('reception');
    $custom = $role('synthetic-custom-admin');
    app(IdentityMutex::class)->lock();
    $ids = [];
    foreach ($baselineDefinitions as $name => $alias) {
        $ids[$name] = $db->table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web', 'alias_name' => $alias]);
    }
    foreach ($newKeys as $name) {
        $ids[$name] = $db->table('permissions')->insertGetId(['name' => $name, 'guard_name' => 'web', 'alias_name' => 'Synthetic candidate']);
    }
    $grant = static function (int $roleId, array $names) use ($db, $ids): void {
        foreach ($names as $name) {
            $db->table('role_has_permissions')->insert(['role_id' => $roleId, 'permission_id' => $ids[$name]]);
        }
    };
    $grant($manager, array_keys($baselineDefinitions));
    $grant($custom, $baselineEssential);
    $addMarker = static fn (string $key) => $db->table('identity_feature_provisions')->insert(['feature_key' => $key, 'completed_at' => now()]);
    foreach ($priorMarkers as $key) {
        $addMarker($key);
    }
    $exactMarker = static function (string $key) use ($db): bool {
        $row = $db->table('identity_feature_provisions')->where('feature_key', $key)->lockForUpdate()->first();

        return $row !== null && $row->feature_key === $key;
    };
    $priorReady = static fn (): bool => collect($priorMarkers)->every($exactMarker);
    $safeLinks = static function () use ($db): bool {
        if (! $db->table('users')->where('id', 1)->exists()
            || $db->table('employees')->where('user_id', 1)->exists()) {
            return false;
        }

        return ! $db->table('users as u')->where('u.id', '!=', 1)
            ->whereNotExists(static function ($query): void {
                $query->selectRaw('1')->from('employees as e')->whereColumn('e.user_id', 'u.id');
            })->exists();
    };
    requireEmployeePreflight($priorReady() && ! $exactMarker($marker) && ! $safeLinks(), 'Candidate missing-marker/founder evidence failed.');
    $activation[] = 'prior_markers_present_new_marker_absent_missing_founder_blocked';
    $db->table('identity_feature_provisions')->where('feature_key', $priorMarkers[0])->delete();
    requireEmployeePreflight(! $priorReady(), 'Missing prior marker not detected.');
    $addMarker($priorMarkers[0]);
    $addMarker($marker.' ');
    requireEmployeePreflight(! $exactMarker($marker), 'Corrupt padded marker accepted.');
    $db->table('identity_feature_provisions')->where('feature_key', $marker)->delete();
    $activation[] = 'missing_prior_and_nonexact_marker_detected';

    $grant($manager, $newKeys);
    requireEmployeePreflight($db->table('users')->count() === 0
        && $db->table('role_has_permissions')->where('role_id', $manager)->count() === 37
        && $db->table('role_has_permissions')->where('role_id', $reception)->count() === 0, 'Fresh candidate grant prerequisites failed.');
    $activation[] = 'fresh_manager_full_catalogue_reception_unchanged';

    // In a populated upgrade, granting only the Manager defaults does not
    // make a founder on a custom six-permission role a viable nine-set admin.
    $db->table('users')->insert(['id' => 1, 'name' => 'Synthetic founder', 'username' => 'synthetic.founder', 'password' => AuthenticationHttpServer::TEST_DUMMY]);
    $db->table('model_has_roles')->insert(['role_id' => $custom, 'model_type' => (new User)->getMorphClass(), 'model_id' => 1]);
    requireEmployeePreflight($safeLinks() && $access->currentHasAll($baselineEssential)
        && ! $access->currentHasAll($targetEssential), 'Custom-only six-to-nine viability check failed.');
    $activation[] = 'manager_only_new_grants_do_not_rescue_custom_six_path';
    $j = $job('Synthetic activation job');
    $linkedFounder = $employee($j, 'Synthetic prohibited founder link', ['user_id' => 1]);
    requireEmployeePreflight(! $safeLinks(), 'Founder link not detected.');
    $db->table('employees')->where('id', $linkedFounder)->delete();
    $ordinary = $db->table('users')->insertGetId(['name' => 'Synthetic ordinary', 'username' => 'synthetic.ordinary', 'password' => AuthenticationHttpServer::TEST_DUMMY]);
    requireEmployeePreflight(! $safeLinks(), 'Standalone nonfounder not detected.');
    $employee($j, 'Synthetic linked ordinary', ['user_id' => $ordinary]);
    requireEmployeePreflight($safeLinks(), 'Valid linked ordinary fixture not recognized.');
    $activation[] = 'founder_link_and_unlinked_nonfounder_block_cutover';

    // This is an explicit synthetic fixture correction, never automatic
    // application grant behavior. Demonstrate why the actual provisioner
    // must require nine viable capabilities before persisting its marker.
    $grant($custom, $extraEssential);
    requireEmployeePreflight($access->currentHasAll($targetEssential), 'Corrected synthetic nine-set is not viable.');
    $addMarker($marker);
    requireEmployeePreflight($exactMarker($marker) && $safeLinks() && $priorReady(), 'Exact activation marker fixture failed.');
    $db->table('role_has_permissions')->where('role_id', $custom)->where('permission_id', $ids[$extraEssential[0]])->delete();
    requireEmployeePreflight($exactMarker($marker) && $access->currentHasAll($baselineEssential)
        && ! $access->currentHasAll($targetEssential), 'Post-activation nine-set loss not detected.');
    $activation[] = 'exact_marker_nine_set_and_no_six_fallback_candidate';
} finally {
    $db->rollBack();
}
requireEmployeePreflight($snapshot() == $before && $db->table('jobs')->count() === 0
    && $db->table('employees')->count() === 0, 'Activation fixture changed baseline rows.');
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_ACTIVATION', ['checks' => $activation, 'scope' => 'candidate SQL and actual IdentityAccess locking reads only; actual route gates/provisioning/fresh bootstrap remain T09-T13/T27']);

emitEmployeePreflight('EMPLOYEE_PREFLIGHT_COLLATION', $observations);
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_LITERAL_SEARCH', $literal);
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_CONSTRAINTS', ['passed' => $passed, 'count' => count($passed)]);
emitEmployeePreflight('EMPLOYEE_PREFLIGHT_RESULT', [
    'fixtureRowsAfterRollback' => 0,
    'baselineSchemaAndRowsPreserved' => true,
    'autoIncrementCountersExcluded' => true,
    'migrationRecordsUnchanged' => 13,
    'collationPairs' => count($observations),
    'literalSearchCases' => count($literal),
    'scope' => 'isolated candidate DDL; no Employee migration, model, API or feature acceptance evidence',
]);

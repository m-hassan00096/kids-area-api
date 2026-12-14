<?php

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

set_exception_handler(static function (Throwable $failure): void {
    // Never print raw exceptions, SQL or bindings, even in this synthetic probe.
    fwrite(STDERR, 'Family preflight aborted: '.$failure::class.' at '.basename($failure->getFile()).':'.$failure->getLine().PHP_EOL);
    exit(1);
});

function requireFamilyPreflight(bool $condition, string $reason): void
{
    if (! $condition) {
        fwrite(STDERR, $reason.PHP_EOL);
        throw new RuntimeException($reason);
    }
}

function emitFamilyPreflight(string $label, array $data): void
{
    echo $label.' '.json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
}

function familyPreflightRejected(string $label, Closure $operation, int|array $code, ?string $constraint = null): void
{
    $expected = (array) $code;
    try {
        $operation();
    } catch (QueryException $failure) {
        $actual = (int) ($failure->errorInfo[1] ?? 0);
        $state = (string) ($failure->errorInfo[0] ?? '');
        $matchesConstraint = $constraint === null || str_contains((string) ($failure->errorInfo[2] ?? ''), $constraint);
        emitFamilyPreflight('FAMILY_PREFLIGHT_REJECTION', [
            'case' => $label,
            'expectedCodes' => $expected,
            'actualCode' => $actual,
            'sqlState' => $state,
            'constraint' => $constraint,
            'constraintMatched' => $matchesConstraint,
        ]);
        requireFamilyPreflight(in_array($actual, $expected, true) && $matchesConstraint, 'Unexpected MySQL rejection for '.$label.'.');
        if (in_array($actual, [1062, 1451, 1452], true)) {
            requireFamilyPreflight($state === '23000', 'Unexpected constraint SQLSTATE.');
        }

        return;
    }

    emitFamilyPreflight('FAMILY_PREFLIGHT_UNEXPECTED_ACCEPT', ['case' => $label]);
    requireFamilyPreflight(false, 'MySQL accepted invalid synthetic fixture: '.$label.'.');
}

$db = DB::connection();
requireFamilyPreflight(getenv('GITHUB_ACTIONS') === 'true'
    && getenv('FAMILY_PREFLIGHT_ISOLATED_JOB') === '1'
    && getenv('DB_URL') === '' && ! $db->getConfig('unix_socket')
    && $app->environment('testing') && $db->getDriverName() === 'mysql'
    && $db->getConfig('host') === '127.0.0.1' && (string) $db->getConfig('port') === '3306'
    && $db->getDatabaseName() === 'kids_area_test' && $db->getConfig('username') === 'kids_area_ci'
    && config('permission.teams') === false, 'Unsafe Family preflight environment.');

$server = $db->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset, @@character_set_connection AS connection_charset, @@collation_connection AS connection_collation');
requireFamilyPreflight($server->db === 'kids_area_test' && str_starts_with($server->principal, 'kids_area_ci@')
    && preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version) === 1
    && version_compare($version[0], '8.0.16', '>=')
    && $server->engine === 'InnoDB'
    && (str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') || str_contains($server->sql_mode, 'STRICT_ALL_TABLES'))
    && $server->utc_offset === '00:00:00' && config('app.timezone') === 'UTC'
    && $server->connection_charset === 'utf8mb4'
    && extension_loaded('gd') && extension_loaded('fileinfo'), 'Unsafe or incompatible Family preflight server.');
requireFamilyPreflight((int) $db->selectOne('SELECT COUNT(*) AS total FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()')->total === 0,
    'Family preflight requires a new empty isolated service database; it never resets one.');

$collations = $db->table('information_schema.COLLATIONS')->whereIn('COLLATION_NAME', ['ascii_bin', 'utf8mb4_unicode_ci'])
    ->orderBy('COLLATION_NAME')->get(['COLLATION_NAME as name', 'CHARACTER_SET_NAME as charset', 'PAD_ATTRIBUTE as pad']);
requireFamilyPreflight($collations->pluck('charset', 'name')->all() === ['ascii_bin' => 'ascii', 'utf8mb4_unicode_ci' => 'utf8mb4'], 'Candidate collations unavailable.');
$packages = [];
foreach (['laravel/framework', 'laravel/sanctum', 'nwidart/laravel-modules', 'spatie/laravel-permission', 'spatie/laravel-query-builder', 'laravel/pint', 'phpunit/phpunit'] as $package) {
    if ($package === 'laravel/pint') {
        $packages[$package] = require __DIR__.'/isolated-pint-version.php';

        continue;
    }

    $packages[$package] = InstalledVersions::getPrettyVersion($package);
}
emitFamilyPreflight('FAMILY_PREFLIGHT_ENV', [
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

// Exact merged eleven-migration baseline, independent of future Family migrations.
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
];
requireFamilyPreflight(Artisan::call('migrate', ['--force' => true, '--path' => $baselinePaths]) === 0, 'Existing baseline migration failed.');
$expectedMigrations = array_map(static fn (string $path): string => basename($path, '.php'), $baselinePaths);
$migrations = $db->table('migrations')->orderBy('migration')->pluck('migration')->all();
requireFamilyPreflight($migrations === $expectedMigrations, 'Unexpected migration inventory.');
$baselineTables = ['activities', 'customers', 'identity_feature_provisions', 'identity_login_throttles', 'migrations', 'model_has_permissions', 'model_has_roles', 'permissions', 'role_has_permissions', 'roles', 'sessions', 'users'];
$engines = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->orderBy('TABLE_NAME')->pluck('ENGINE', 'TABLE_NAME')->all();
requireFamilyPreflight(array_keys($engines) === $baselineTables && array_unique(array_values($engines)) === ['InnoDB'], 'Unexpected baseline schema.');
$snapshot = static function () use ($db, $baselineTables): array {
    $state = [];
    foreach ($baselineTables as $table) {
        $state[$table] = [
            'ddl' => (array) $db->selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96)),
            'count' => $db->table($table)->count(),
        ];
    }
    $state['migrationRows'] = $db->table('migrations')->orderBy('id')->get()->all();

    return $state;
};
$before = $snapshot();
requireFamilyPreflight($before['migrations']['count'] === 11, 'Expected eleven historical migrations.');
foreach ($baselineTables as $table) {
    if ($table !== 'migrations') {
        requireFamilyPreflight($before[$table]['count'] === 0, 'Expected empty baseline business tables.');
    }
}
emitFamilyPreflight('FAMILY_PREFLIGHT_BASELINE', ['migrations' => $migrations, 'engines' => $engines, 'businessRows' => 0]);

// Candidate DDL copied exactly from the reviewed plan. These are isolated
// service tables, not migration registrations. No reset/drop/truncate.
$db->statement(<<<'SQL'
    CREATE TABLE guardians (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        name VARCHAR(255) NOT NULL,
        phone VARCHAR(11) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        address VARCHAR(500) NULL DEFAULT NULL,
        is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL,
        updated_at TIMESTAMP NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_guardians_phone (phone),
        CONSTRAINT chk_guardians_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
        CONSTRAINT chk_guardians_phone CHECK (
            CHAR_LENGTH(phone) = 11 AND phone NOT REGEXP '[^0-9]'
        ),
        CONSTRAINT chk_guardians_status CHECK (is_active IN (0, 1))
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

$db->statement(<<<'SQL'
    CREATE TABLE children (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        guardian_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(255) NOT NULL,
        gender TINYINT UNSIGNED NOT NULL,
        birth_date DATE NULL DEFAULT NULL,
        relationship TINYINT UNSIGNED NULL DEFAULT NULL,
        photo_path VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL,
        notes TEXT NULL,
        is_active TINYINT UNSIGNED NOT NULL DEFAULT 1,
        created_at TIMESTAMP NULL,
        updated_at TIMESTAMP NULL,
        PRIMARY KEY (id),
        UNIQUE KEY uq_children_guardian_name (guardian_id, name),
        UNIQUE KEY uq_children_photo_path (photo_path),
        CONSTRAINT fk_children_guardian FOREIGN KEY (guardian_id)
            REFERENCES guardians (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
        CONSTRAINT chk_children_name CHECK (CHAR_LENGTH(TRIM(name)) > 0),
        CONSTRAINT chk_children_gender CHECK (gender IN (1, 2)),
        CONSTRAINT chk_children_relationship CHECK (
            relationship IS NULL OR relationship BETWEEN 1 AND 11
        ),
        CONSTRAINT chk_children_status CHECK (is_active IN (0, 1)),
        CONSTRAINT chk_children_notes CHECK (notes IS NULL OR CHAR_LENGTH(notes) <= 2000)
    ) ENGINE=InnoDB DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    SQL);

$expectedColumns = [
    'guardians' => [
        'id' => ['bigint unsigned', 'NO', null, null],
        'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
        'phone' => ['varchar(11)', 'NO', 'ascii_bin', null],
        'address' => ['varchar(500)', 'YES', 'utf8mb4_unicode_ci', null],
        'is_active' => ['tinyint unsigned', 'NO', null, '1'],
        'created_at' => ['timestamp', 'YES', null, null],
        'updated_at' => ['timestamp', 'YES', null, null],
    ],
    'children' => [
        'id' => ['bigint unsigned', 'NO', null, null],
        'guardian_id' => ['bigint unsigned', 'NO', null, null],
        'name' => ['varchar(255)', 'NO', 'utf8mb4_unicode_ci', null],
        'gender' => ['tinyint unsigned', 'NO', null, null],
        'birth_date' => ['date', 'YES', null, null],
        'relationship' => ['tinyint unsigned', 'YES', null, null],
        'photo_path' => ['varchar(255)', 'YES', 'ascii_bin', null],
        'notes' => ['text', 'YES', 'utf8mb4_unicode_ci', null],
        'is_active' => ['tinyint unsigned', 'NO', null, '1'],
        'created_at' => ['timestamp', 'YES', null, null],
        'updated_at' => ['timestamp', 'YES', null, null],
    ],
];
$expectedIndexes = [
    'guardians' => ['PRIMARY' => ['id'], 'uq_guardians_phone' => ['phone']],
    'children' => ['PRIMARY' => ['id'], 'uq_children_guardian_name' => ['guardian_id', 'name'], 'uq_children_photo_path' => ['photo_path']],
];
$expectedChecks = [
    'guardians' => ['chk_guardians_name', 'chk_guardians_phone', 'chk_guardians_status'],
    'children' => ['chk_children_gender', 'chk_children_name', 'chk_children_notes', 'chk_children_relationship', 'chk_children_status'],
];
$ddl = [];
foreach ($expectedColumns as $table => $expected) {
    $metadata = $db->table('information_schema.COLUMNS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->orderBy('ORDINAL_POSITION')->get(['COLUMN_NAME as name', 'COLUMN_TYPE as type', 'IS_NULLABLE as nullable', 'COLLATION_NAME as collation_name', 'COLUMN_DEFAULT as default_value', 'EXTRA as extra']);
    $actual = [];
    foreach ($metadata as $column) {
        $actual[$column->name] = [$column->type, $column->nullable, $column->collation_name, $column->default_value === null ? null : (string) $column->default_value];
    }
    requireFamilyPreflight($actual === $expected && $metadata->first()->extra === 'auto_increment', 'Unexpected column metadata: '.$table.'.');
    $indexes = $db->table('information_schema.STATISTICS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->orderBy('INDEX_NAME')->orderBy('SEQ_IN_INDEX')->get(['INDEX_NAME as name', 'COLUMN_NAME as column_name', 'NON_UNIQUE as non_unique']);
    $actualIndexes = [];
    foreach ($indexes as $index) {
        requireFamilyPreflight((int) $index->non_unique === 0, 'Unexpected nonunique index.');
        $actualIndexes[$index->name][] = $index->column_name;
    }
    requireFamilyPreflight($actualIndexes === $expectedIndexes[$table], 'Unexpected index inventory: '.$table.'.');
    $checks = $db->table('information_schema.TABLE_CONSTRAINTS')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->where('CONSTRAINT_TYPE', 'CHECK')->orderBy('CONSTRAINT_NAME')->get(['CONSTRAINT_NAME as name', 'ENFORCED as enforced']);
    requireFamilyPreflight($checks->pluck('name')->all() === $expectedChecks[$table] && $checks->every(static fn (object $check): bool => $check->enforced === 'YES'), 'Unexpected CHECK inventory/enforcement: '.$table.'.');
    $tableMetadata = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->where('TABLE_NAME', $table)
        ->first(['ENGINE as engine', 'TABLE_COLLATION as collation_name']);
    requireFamilyPreflight($tableMetadata->engine === 'InnoDB' && $tableMetadata->collation_name === 'utf8mb4_unicode_ci', 'Unexpected table engine/collation.');
    $ddl[$table] = ['create' => (array) $db->selectOne('SHOW CREATE TABLE '.chr(96).$table.chr(96)), 'columns' => $actual, 'indexes' => $actualIndexes, 'checks' => $checks->all()];
}
$fk = $db->table('information_schema.REFERENTIAL_CONSTRAINTS')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'children')
    ->get(['CONSTRAINT_NAME as name', 'REFERENCED_TABLE_NAME as parent', 'UPDATE_RULE as update_rule', 'DELETE_RULE as delete_rule']);
requireFamilyPreflight($fk->count() === 1 && $fk[0]->name === 'fk_children_guardian' && $fk[0]->parent === 'guardians'
    && $fk[0]->update_rule === 'RESTRICT' && $fk[0]->delete_rule === 'RESTRICT', 'Unexpected FK metadata.');
$fkColumns = $db->table('information_schema.KEY_COLUMN_USAGE')->whereRaw('CONSTRAINT_SCHEMA = DATABASE()')->where('TABLE_NAME', 'children')
    ->where('CONSTRAINT_NAME', 'fk_children_guardian')->get(['COLUMN_NAME as source', 'REFERENCED_COLUMN_NAME as target']);
requireFamilyPreflight($fkColumns->count() === 1 && $fkColumns[0]->source === 'guardian_id' && $fkColumns[0]->target === 'id', 'Unexpected FK columns.');
emitFamilyPreflight('FAMILY_PREFLIGHT_DDL', ['tables' => $ddl, 'foreignKey' => $fk[0], 'foreignKeyColumns' => $fkColumns[0]]);

$guardian = static fn (string $phone, array $fields = []): int => $db->table('guardians')->insertGetId(array_replace(['name' => 'Synthetic guardian', 'phone' => $phone], $fields));
$child = static fn (int $guardianId, string $name, array $fields = []): int => $db->table('children')->insertGetId(array_replace(['guardian_id' => $guardianId, 'name' => $name, 'gender' => 1], $fields));
$passed = [];
$observations = [];
$literal = [];

$db->beginTransaction();
try {
    $a = $guardian('00000000001');
    $b = $guardian('00000000002', ['is_active' => 0]);
    $c = $child($a, 'Synthetic same name');
    $d = $child($b, 'Synthetic same name', ['gender' => 2, 'is_active' => 0, 'relationship' => 11, 'birth_date' => '1000-01-01', 'notes' => str_repeat('ع', 2000)]);
    $e = $child($a, 'Synthetic image', ['photo_path' => str_repeat('a', 32).'.jpg', 'birth_date' => '2024-02-29', 'relationship' => 1]);
    requireFamilyPreflight($db->table('guardians')->where('id', $a)->value('phone') === '00000000001'
        && (int) $db->table('guardians')->where('id', $a)->value('is_active') === 1
        && (int) $db->table('children')->where('id', $c)->value('is_active') === 1
        && $db->table('children')->where('id', $c)->value('birth_date') === null
        && $db->table('children')->where('id', $c)->value('relationship') === null
        && $db->table('children')->where('id', $c)->value('notes') === null
        && $db->table('children')->whereNull('photo_path')->count() === 2
        && $db->table('children')->where('id', $d)->value('birth_date') === '1000-01-01'
        && $db->table('children')->where('id', $e)->value('birth_date') === '2024-02-29', 'Valid fixture values/defaults changed.');
    $passed = ['active_defaults', 'leading_zero', 'same_name_other_guardian', 'multiple_null_photo', 'valid_date_bounds_and_leap_day', 'valid_enum_and_notes_boundary'];

    $fixtureSnapshot = static fn (): array => [$db->table('guardians')->orderBy('id')->get()->all(), $db->table('children')->orderBy('id')->get()->all()];
    $fixtureBefore = $fixtureSnapshot();
    $cases = [
        ['duplicate_phone_active', fn () => $guardian('00000000001'), 1062, 'uq_guardians_phone'],
        ['duplicate_phone_inactive', fn () => $guardian('00000000002'), 1062, 'uq_guardians_phone'],
        ['duplicate_phone_update', fn () => $db->table('guardians')->where('id', $a)->update(['phone' => '00000000002']), 1062, 'uq_guardians_phone'],
        ['guardian_phone_null', fn () => $guardian('00000000003', ['phone' => null]), 1048, null],
        ['guardian_phone_short', fn () => $guardian('0000000000'), 3819, 'chk_guardians_phone'],
        ['guardian_phone_long', fn () => $guardian('000000000003'), 1406, null],
        ['guardian_phone_letter', fn () => $guardian('0000000000a'), 3819, 'chk_guardians_phone'],
        ['guardian_phone_space', fn () => $guardian('00000 00000'), 3819, 'chk_guardians_phone'],
        ['guardian_phone_newline', fn () => $guardian("0000000000\n"), 3819, 'chk_guardians_phone'],
        ['guardian_phone_non_ascii', fn () => $guardian('٠٠٠٠٠٠٠٠٠٠٣'), [1366, 3854, 3988], null],
        ['guardian_blank_name', fn () => $guardian('00000000003', ['name' => '   ']), 3819, 'chk_guardians_name'],
        ['guardian_invalid_status', fn () => $guardian('00000000003', ['is_active' => 2]), 3819, 'chk_guardians_status'],
        ['guardian_long_address', fn () => $guardian('00000000003', ['address' => str_repeat('x', 501)]), 1406, null],
        ['duplicate_child_active', fn () => $child($a, 'Synthetic same name'), 1062, 'uq_children_guardian_name'],
        ['duplicate_child_inactive', fn () => $child($b, 'Synthetic same name'), 1062, 'uq_children_guardian_name'],
        ['duplicate_child_rename', fn () => $db->table('children')->where('id', $e)->update(['name' => 'Synthetic same name']), 1062, 'uq_children_guardian_name'],
        ['duplicate_child_reassociate', fn () => $db->table('children')->where('id', $d)->update(['guardian_id' => $a]), 1062, 'uq_children_guardian_name'],
        ['duplicate_photo', fn () => $child($b, 'Synthetic duplicate photo', ['photo_path' => str_repeat('a', 32).'.jpg']), 1062, 'uq_children_photo_path'],
        ['child_guardian_missing', fn () => $child(99999999, 'Synthetic orphan'), 1452, 'fk_children_guardian'],
        ['guardian_delete_restricted', fn () => $db->table('guardians')->where('id', $a)->delete(), 1451, 'fk_children_guardian'],
        ['guardian_pk_update_restricted', fn () => $db->table('guardians')->where('id', $a)->update(['id' => 99999999]), 1451, 'fk_children_guardian'],
        ['child_blank_name', fn () => $child($a, '   '), 3819, 'chk_children_name'],
        ['child_long_name', fn () => $child($a, str_repeat('x', 256)), 1406, null],
        ['child_gender_zero', fn () => $child($a, 'Synthetic invalid gender', ['gender' => 0]), 3819, 'chk_children_gender'],
        ['child_gender_three', fn () => $child($a, 'Synthetic invalid gender', ['gender' => 3]), 3819, 'chk_children_gender'],
        ['child_relationship_zero', fn () => $child($a, 'Synthetic invalid relation', ['relationship' => 0]), 3819, 'chk_children_relationship'],
        ['child_relationship_twelve', fn () => $child($a, 'Synthetic invalid relation', ['relationship' => 12]), 3819, 'chk_children_relationship'],
        ['child_status_two', fn () => $child($a, 'Synthetic invalid status', ['is_active' => 2]), 3819, 'chk_children_status'],
        ['child_status_null', fn () => $child($a, 'Synthetic null status', ['is_active' => null]), 1048, null],
        ['child_notes_2001', fn () => $child($a, 'Synthetic invalid notes', ['notes' => str_repeat('ع', 2001)]), 3819, 'chk_children_notes'],
        ['child_invalid_date', fn () => $child($a, 'Synthetic invalid date', ['birth_date' => '2023-02-29']), 1292, null],
        ['child_zero_date', fn () => $child($a, 'Synthetic invalid date', ['birth_date' => '0000-00-00']), 1292, null],
        ['child_zero_month', fn () => $child($a, 'Synthetic invalid date', ['birth_date' => '2023-00-01']), 1292, null],
    ];
    foreach ($cases as [$label, $operation, $code, $constraint]) {
        familyPreflightRejected($label, $operation, $code, $constraint);
        $passed[] = $label;
    }
    requireFamilyPreflight($fixtureSnapshot() == $fixtureBefore, 'Rejected writes changed persisted fixture rows.');
    requireFamilyPreflight($db->table('guardians')->where('id', $a)->update(['name' => 'Synthetic renamed guardian', 'phone' => '00000000001']) === 1
        && $db->table('children')->where('id', $c)->update(['gender' => 2, 'name' => 'Synthetic same name']) === 1, 'Same-record unique value update failed.');
    $passed = [...$passed, 'rejected_write_preservation', 'same_phone_update', 'same_child_name_update'];

    // Candidate collation, not a claimed previously measured Arabic equality
    // policy. Record exact synthetic pair outcomes and prove equality/index
    // agreement. Explicit approved invariants (case, exact, ASCII trim) must hold.
    $pairs = [
        ['identical', 'Synthetic Ahmed', 'Synthetic Ahmed', true],
        ['english-case', 'Synthetic Ahmed', 'Synthetic AHMED', true],
        ['english-accent', 'Synthetic Cafe', 'Synthetic Café', null],
        ['trailing-space', 'Synthetic Ahmed', 'Synthetic Ahmed ', true],
        ['leading-space', 'Synthetic Ahmed', ' Synthetic Ahmed', null],
        ['arabic-hamza', 'أحمد', 'احمد', null],
        ['arabic-alef-madda', 'آدم', 'ادم', null],
        ['arabic-diacritics', 'محمد', 'مُحَمَّد', null],
        ['arabic-ya', 'علي', 'على', null],
        ['arabic-ta-marbuta', 'هبة', 'هبه', null],
        ['arabic-tatweel', 'محمد', 'محـمد', null],
        ['arabic-different', 'مريم', 'سارة', false],
        ['unicode-canonical', 'Synthetic Café', "Synthetic Cafe\u{0301}", null],
        ['inner-space', 'Synthetic A B', 'Synthetic AB', null],
    ];
    foreach ($pairs as $i => [$label, $left, $right, $expected]) {
        $g = $guardian(str_pad((string) ($i + 100), 11, '0', STR_PAD_LEFT));
        $first = $child($g, $left);
        $same = $db->selectOne('SELECT CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS equal_name, CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci LIKE CONVERT(? USING utf8mb4) COLLATE utf8mb4_unicode_ci AS like_name', [$left, $right, $left, $right]);
        $equal = (bool) $same->equal_name;
        $columnEqual = $db->table('children')->where('guardian_id', $g)->where('name', $right)->exists();
        $duplicate = false;
        try {
            $child($g, $right);
        } catch (QueryException $failure) {
            requireFamilyPreflight((int) ($failure->errorInfo[1] ?? 0) === 1062 && ($failure->errorInfo[0] ?? null) === '23000'
                && str_contains((string) ($failure->errorInfo[2] ?? ''), 'uq_children_guardian_name'), 'Unexpected collation fixture rejection.');
            $duplicate = true;
        }
        requireFamilyPreflight($equal === $duplicate && $columnEqual === $equal && ($expected === null || $expected === $equal), 'Candidate collation/index disagreement: '.$label.'.');
        requireFamilyPreflight($db->table('children')->where('id', $first)->value('name') === $left, 'Stored spelling changed.');
        $observations[] = ['case' => $label, 'left' => $left, 'right' => $right, 'equal' => $equal, 'like' => (bool) $same->like_name, 'uniqueConflict' => $duplicate, 'expectedEquality' => $expected];
    }

    $search = static function (int $guardianId, string $term) use ($db): array {
        $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';

        return $db->table('children')->where('children.guardian_id', $guardianId)->where('children.is_active', 1)
            ->where(static function ($group) use ($pattern, $term): void {
                $group->whereRaw("children.name LIKE ? ESCAPE '!'", [$pattern])
                    ->orWhereExists(static function ($subquery) use ($pattern, $term): void {
                        $subquery->selectRaw('1')->from('guardians')->whereColumn('guardians.id', 'children.guardian_id')
                            ->where(static function ($match) use ($pattern, $term): void {
                                $match->whereRaw("guardians.name LIKE ? ESCAPE '!'", [$pattern]);
                                if (preg_match('/\A[\x00-\x7F]*\z/', $term) === 1) {
                                    $match->orWhereRaw("guardians.phone LIKE ? ESCAPE '!'", [$pattern]);
                                }
                            });
                    });
            })->orderBy('children.id')->pluck('children.id')->map(static fn ($id): int => (int) $id)->all();
    };
    foreach (['%', '_', '!', '\\', ',', 'عينة'] as $i => $needle) {
        $g = $guardian(str_pad((string) ($i + 200), 11, '0', STR_PAD_LEFT));
        $hit = $child($g, 'Synthetic before '.$needle.' after');
        $child($g, 'Synthetic inactive '.$needle, ['is_active' => 0]);
        $child($g, 'Synthetic unrelated');
        requireFamilyPreflight($search($g, $needle) === [$hit], 'Grouped literal child search failed.');
        $literal[] = ['case' => 'child-name', 'needle' => $needle, 'matchedLiteral' => true, 'inactiveAndUnrelatedRejected' => true];
    }
    $g = $guardian('01234567890', ['name' => 'Synthetic Guardian Needle%']);
    $hit = $child($g, 'Synthetic unrelated child');
    $child($g, 'Synthetic inactive child', ['is_active' => 0]);
    foreach (['Guardian Needle%', '345678'] as $term) {
        requireFamilyPreflight($search($g, $term) === [$hit], 'Grouped Guardian name/phone search failed.');
        $literal[] = ['case' => $term === '345678' ? 'guardian-phone' : 'guardian-name', 'needle' => $term, 'matchedLiteral' => true, 'inactiveAndUnrelatedRejected' => true];
    }
} finally {
    $db->rollBack();
}

requireFamilyPreflight($db->table('guardians')->count() === 0 && $db->table('children')->count() === 0, 'Fixture rows survived rollback.');
requireFamilyPreflight($snapshot() == $before, 'Historical baseline changed during Family probe.');
$actualTables = $db->table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->orderBy('TABLE_NAME')->pluck('TABLE_NAME')->all();
$expectedTables = [...$baselineTables, 'guardians', 'children'];
sort($expectedTables, SORT_STRING);
requireFamilyPreflight($actualTables === $expectedTables, 'Unexpected additional preflight table.');
emitFamilyPreflight('FAMILY_PREFLIGHT_COLLATION', $observations);
emitFamilyPreflight('FAMILY_PREFLIGHT_LITERAL_SEARCH', $literal);
emitFamilyPreflight('FAMILY_PREFLIGHT_CONSTRAINTS', ['passed' => $passed, 'count' => count($passed)]);
emitFamilyPreflight('FAMILY_PREFLIGHT_RESULT', [
    'fixtureRowsAfterRollback' => 0,
    'baselineSchemaAndRowsPreserved' => true,
    'migrationRecordsUnchanged' => 11,
    'collationPairs' => count($observations),
    'literalSearchCases' => count($literal),
    'scope' => 'isolated candidate DDL and synthetic SQL; no Family migration, model, API or feature acceptance evidence',
]);

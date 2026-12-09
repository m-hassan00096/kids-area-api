<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\ClassExceptionFixtureMigrations;
use Tests\TestCase;

abstract class IdentityDatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $paths = $this->fixtureMigrationPaths();
        $this->assertDisposableFixtureResetScope($paths);

        config()->set('hashing.argon.memory', 8192);
        config()->set('hashing.argon.time', 2);

        // Explicit stage paths preserve earlier forward-migration fixtures.
        $this->assertSame(0, Artisan::call('migrate:fresh', ['--force' => true, '--path' => $paths]), Artisan::output());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    protected function assertDisposableFixtureResetScope(array $paths): void
    {
        $connection = DB::connection();

        // The approved reset is limited to the ephemeral GitHub-hosted service
        // and exact known legacy/F04 fixture tables, never another database.
        $this->assertNotEmpty($paths);
        $this->assertSame([], array_diff($paths, ClassExceptionFixtureMigrations::full()));
        $this->assertSame(count($paths), count(array_unique($paths)));
        $this->assertSame('github-hosted', getenv('RUNNER_ENVIRONMENT'));
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertSame('', getenv('DB_URL'));
        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame('kids_area_test', $connection->getDatabaseName());
        $this->assertSame('kids_area_ci', $connection->getConfig('username'));
        $this->assertSame('127.0.0.1', $connection->getConfig('host'));
        $this->assertSame('3306', (string) $connection->getConfig('port'));
        $this->assertEmpty($connection->getConfig('unix_socket'));
        $this->assertSame('', (string) $connection->getConfig('prefix'));
        $this->assertEmpty($connection->getConfig('url'));
        $this->assertSame(0, $connection->transactionLevel());
        $server = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine, @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset, @@SESSION.foreign_key_checks AS fk_checks');
        $this->assertSame('kids_area_test', $server->db);
        $this->assertStringStartsWith('kids_area_ci@', $server->principal);
        $this->assertStringStartsWith('8.', $server->version);
        $this->assertSame('InnoDB', $server->engine);

        $this->assertSame(1, preg_match('/\A8\.[0-9]+\.[0-9]+/', $server->version, $version));
        $this->assertTrue(version_compare($version[0], '8.0.16', '>='));
        $this->assertTrue(str_contains($server->sql_mode, 'STRICT_TRANS_TABLES') || str_contains($server->sql_mode, 'STRICT_ALL_TABLES'));
        $this->assertStringContainsString('NO_ZERO_DATE', $server->sql_mode);
        $this->assertStringContainsString('NO_ZERO_IN_DATE', $server->sql_mode);
        $this->assertSame('00:00:00', $server->utc_offset);
        $this->assertSame(1, (int) $server->fk_checks);

        $allowed = [...ClassExceptionFixtureMigrations::LEGACY_TABLES, ...ClassExceptionFixtureMigrations::EXCEPTION_TABLES];
        $tables = $connection->select('SELECT TABLE_NAME AS name, TABLE_TYPE AS kind, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME');
        foreach ($tables as $table) {
            $this->assertContains($table->name, $allowed, 'Unexpected table prevents fixture reset.');
            $this->assertSame('BASE TABLE', $table->kind);
            $this->assertSame('InnoDB', $table->engine);
        }
    }

    // Use only in explicit nine-essential test fixtures. Ordinary legacy
    // Users-delete tests deliberately exercise the historical pre-cutover state.
    protected function linkEmployeeForViability(User $user): int
    {
        $this->assertGreaterThan(1, (int) $user->id);
        $job = DB::table('jobs')->insertGetId(['name' => 'Synthetic admin job '.$user->id]);

        return DB::table('employees')->insertGetId([
            'job_id' => $job,
            'user_id' => $user->id,
            'name' => $user->name,
            'attendance_type' => 1,
        ]);
    }

    protected function fixtureMigrationPaths(): array
    {
        // Temporary explicit pre-F04 checkpoint for existing suites. The
        // full-profile cutover and regression proof are separate tasks.
        return ClassExceptionFixtureMigrations::LEGACY;
    }
}

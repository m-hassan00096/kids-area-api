<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Models\User;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

abstract class IdentityDatabaseTestCase extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $connection = DB::connection();

        // Never reset any database that is not the dedicated, local test database.
        $this->assertTrue(app()->environment('testing'));
        $this->assertSame('true', getenv('GITHUB_ACTIONS'));
        $this->assertSame('', getenv('DB_URL'));
        $this->assertSame('mysql', $connection->getDriverName());
        $this->assertSame('kids_area_test', $connection->getDatabaseName());
        $this->assertSame('kids_area_ci', $connection->getConfig('username'));
        $this->assertSame('127.0.0.1', $connection->getConfig('host'));
        $this->assertSame('3306', (string) $connection->getConfig('port'));
        $this->assertEmpty($connection->getConfig('unix_socket'));
        $server = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine');
        $this->assertSame('kids_area_test', $server->db);
        $this->assertStringStartsWith('kids_area_ci@', $server->principal);
        $this->assertStringStartsWith('8.', $server->version);
        $this->assertSame('InnoDB', $server->engine);

        config()->set('hashing.argon.memory', 8192);
        config()->set('hashing.argon.time', 2);

        // Reuse the approved fixture initialization. Historical forward tests can
        // start from their exact baseline without rolling back a newer migration.
        $arguments = ['--force' => true];
        $paths = $this->fixtureMigrationPaths();
        if ($paths !== []) {
            $arguments['--path'] = $paths;
        }
        $this->assertSame(0, Artisan::call('migrate:fresh', $arguments), Artisan::output());
        app(PermissionRegistrar::class)->forgetCachedPermissions();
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
        return [];
    }
}

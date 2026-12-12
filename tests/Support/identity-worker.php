<?php

use App\Exceptions\BusinessException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Identity\Actions\ProvisionActivityCatalogueAction;
use Modules\Identity\Actions\ProvisionActivityClassesCatalogueAction;
use Modules\Identity\Actions\ProvisionActivityClassExceptionsCatalogueAction;
use Modules\Identity\Actions\ProvisionCustomerCatalogueAction;
use Modules\Identity\Actions\ProvisionEmployeesCatalogueAction;
use Modules\Identity\Actions\ProvisionEmploymentContractsCatalogueAction;
use Modules\Identity\Actions\ProvisionFamilyCatalogueAction;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Models\Role;
use Modules\Identity\Models\User;
use Modules\Identity\Services\IdentityAccessMutation;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\IdentityPrompts;

require __DIR__.'/../../vendor/autoload.php';

function identityWorkerEvent(string $type, array $data = []): void
{
    fwrite(STDOUT, json_encode(['event' => $type] + $data, JSON_THROW_ON_ERROR).PHP_EOL);
    fflush(STDOUT);
}

// Only test processes may invoke this fixture. Never reset or connect to a real database.
if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'kids_area_test' || getenv('DB_USERNAME') !== 'kids_area_ci'
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_URL') !== '') {
    identityWorkerEvent('result', ['code' => 'unsafe-environment']);
    exit(90);
}

try {
    $app = require __DIR__.'/../../bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $connection = DB::connection();

    if (! $app->environment('testing') || $connection->getDriverName() !== 'mysql'
        || $connection->getDatabaseName() !== 'kids_area_test'
        || $connection->getConfig('username') !== 'kids_area_ci'
        || ! in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost'], true)) {
        throw new RuntimeException('Unsafe worker connection');
    }

    $server = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine, CONNECTION_ID() AS connection_id');
    if ($server->db !== 'kids_area_test' || ! str_starts_with($server->version, '8.') || $server->engine !== 'InnoDB') {
        throw new RuntimeException('Unsafe worker database');
    }

    $connection->statement('SET SESSION innodb_lock_wait_timeout = 15');
    config()->set('hashing.argon.memory', 8192);
    config()->set('hashing.argon.time', 2);

    $input = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
    $mode = $input['mode'];
    if (in_array($mode, ['provision', 'provision-cache-probe', 'customer-provision', 'family-provision', 'employees-provision', 'contracts-provision', 'classes-provision', 'class-exceptions-provision'], true) && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1' || (string) $connection->getConfig('port') !== '3306' || ! empty($connection->getConfig('unix_socket')) || ! str_starts_with($server->principal, 'kids_area_ci@'))) {
        throw new RuntimeException('Unsafe provisioning worker.');
    }
    if ($mode === 'class-exceptions-provision') {
        $guard = $connection->selectOne('SELECT @@SESSION.sql_mode AS sql_mode, TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS utc_offset, @@SESSION.foreign_key_checks AS fk_checks');
        if (getenv('RUNNER_ENVIRONMENT') !== 'github-hosted'
            || ! empty($connection->getConfig('url')) || (string) $connection->getConfig('prefix') !== ''
            || $connection->transactionLevel() !== 0
            || ! (str_contains($guard->sql_mode, 'STRICT_TRANS_TABLES') || str_contains($guard->sql_mode, 'STRICT_ALL_TABLES'))
            || ! str_contains($guard->sql_mode, 'NO_ZERO_DATE') || ! str_contains($guard->sql_mode, 'NO_ZERO_IN_DATE')
            || $guard->utc_offset !== '00:00:00' || (int) $guard->fk_checks !== 1) {
            throw new RuntimeException('Unsafe F04 provisioning worker.');
        }
    }
    $barrier = $input['barrier'];
    if (dirname($barrier) !== sys_get_temp_dir() || ! str_starts_with(basename($barrier), 'identity-race-')) {
        throw new RuntimeException('Invalid test barrier');
    }

    if (isset($input['cache_directory'])) {
        $cachePath = $input['cache_directory'];
        if (getenv('GITHUB_ACTIONS') !== 'true' || dirname($cachePath) !== sys_get_temp_dir()
            || ! str_starts_with(basename($cachePath), 'identity-provision-cache-')
            || ! is_dir($cachePath) || is_link($cachePath)) {
            throw new RuntimeException('Unsafe shared cache fixture.');
        }
        config()->set('cache.stores.file.path', $cachePath);
        config()->set('cache.stores.file.lock_path', $cachePath);
        config()->set('permission.cache.store', 'file');
        $app->forgetInstance(PermissionRegistrar::class);
    }

    identityWorkerEvent('ready', ['connection_id' => (int) $server->connection_id]);

    $pause = function () use ($input, $barrier): void {
        if (! $input['hold']) {
            return;
        }

        identityWorkerEvent('held');
        $deadline = microtime(true) + 12;
        while (microtime(true) < $deadline) {
            clearstatcache(true, $barrier);
            if (is_file($barrier)) {
                return;
            }

            usleep(20000);
        }

        throw new RuntimeException('Test barrier timeout');
    };

    // Warm each independent process's package cache before the serialized write.
    if (in_array($mode, ['seed', 'bootstrap', 'access', 'provision', 'customer-provision', 'family-provision', 'employees-provision', 'contracts-provision', 'classes-provision', 'class-exceptions-provision'], true)) {
        app(PermissionRegistrar::class)->getPermissions();
    }

    $attempted = false;
    $held = false;
    $connection->beforeExecuting(function (string $query) use ($mode, $input, $pause, $connection, &$attempted, &$held): void {
        $sql = strtolower(str_replace(chr(96), '', $query));
        $managerLock = str_contains($sql, 'from roles') && str_contains($sql, 'for update');
        $attempt = match ($mode) {
            'seed' => str_starts_with($sql, 'insert into roles'),
            'bootstrap', 'access', 'provision', 'customer-provision', 'family-provision', 'employees-provision', 'contracts-provision', 'classes-provision', 'class-exceptions-provision' => $managerLock,
            'unique' => str_starts_with($sql, 'insert into users'),
            'provision-cache-probe' => false,
        };

        if ($attempt && ! $attempted) {
            $attempted = true;
            identityWorkerEvent('attempt');
        }

        $holdPoint = match ($mode) {
            'seed' => str_starts_with($sql, 'insert into permissions'),
            'bootstrap' => str_starts_with($sql, 'insert into users'),
            'provision', 'customer-provision', 'family-provision', 'employees-provision', 'contracts-provision', 'classes-provision', 'class-exceptions-provision' => str_starts_with($sql, 'insert into identity_feature_provisions'),
            default => false,
        };

        if ($input['hold'] && $holdPoint && ! $held) {
            $held = true;
            $pause();
            if (in_array($mode, ['provision', 'family-provision', 'employees-provision', 'contracts-provision', 'classes-provision', 'class-exceptions-provision'], true) && ($input['fault_marker'] ?? false)) {
                $stmt = $connection->getPdo()->prepare('INSERT INTO identity_feature_provisions(feature_key, completed_at) VALUES (?, ?)');
                $stmt->execute([match ($mode) {
                    'family-provision' => 'people.children_guardians.v1',
                    'employees-provision' => 'employees.core.v1',
                    'contracts-provision' => 'employees.contracts.v1',
                    'classes-provision' => 'activities.classes.v1',
                    'class-exceptions-provision' => 'activities.class-exceptions.v1',
                    default => 'activities.catalogue.v1',
                }, '2026-11-26 00:00:00']);
            }
        }
    });

    switch ($mode) {
        case 'seed':
            app(SeedIdentityCatalogueAction::class)->execute();
            break;
        case 'provision-cache-probe':
            $cache = Cache::store('file');
            $key = config('permission.cache.key');
            $cachedBefore = $cache->has($key);
            $permission = app(PermissionRegistrar::class)->getPermissions(['name' => $input['permission'] ?? 'activities.store', 'guard_name' => 'web'])->sole();
            identityWorkerEvent('result', [
                'code' => 'ok', 'cachedBefore' => $cachedBefore, 'cachedAfter' => $cache->has($key),
                'granted' => $permission->roles->contains(fn ($role) => (int) $role->id === $input['target']),
            ]);
            exit(0);
        case 'provision':
            $applied = app(ProvisionActivityCatalogueAction::class)->execute();
            identityWorkerEvent('result', ['code' => 'ok', 'applied' => $applied]);
            exit(0);
        case 'customer-provision':
            $applied = app(ProvisionCustomerCatalogueAction::class)->execute();
            identityWorkerEvent('result', ['code' => 'ok', 'applied' => $applied]);
            exit(0);
        case 'employees-provision':
            $applied = app(ProvisionEmployeesCatalogueAction::class)->execute();
            identityWorkerEvent('result', ['code' => 'ok', 'applied' => $applied]);
            exit(0);
        case 'contracts-provision':
            $applied = app(ProvisionEmploymentContractsCatalogueAction::class)->execute();
            identityWorkerEvent('result', ['code' => 'ok', 'applied' => $applied]);
            exit(0);
        case 'class-exceptions-provision':
            $applied = app(ProvisionActivityClassExceptionsCatalogueAction::class)->execute();
            identityWorkerEvent('result', ['code' => 'ok', 'applied' => $applied]);
            exit(0);
        case 'classes-provision':
            $applied = app(ProvisionActivityClassesCatalogueAction::class)->execute();
            identityWorkerEvent('result', ['code' => 'ok', 'applied' => $applied]);
            exit(0);
        case 'family-provision':
            $applied = app(ProvisionFamilyCatalogueAction::class)->execute();
            identityWorkerEvent('result', ['code' => 'ok', 'applied' => $applied]);
            exit(0);
        case 'bootstrap':
            $command = new IdentityPrompts;
            $command->setLaravel(app());
            $password = 'synthetic-race-password';
            $command->answers = ['Founder', $input['username'], '', '', $password, $password];
            $tester = new CommandTester($command);
            $exit = $tester->execute([], ['interactive' => true]);
            $output = $tester->getDisplay();
            if (str_contains($output, $password) || str_contains($output, '$argon2id$')) {
                throw new RuntimeException('Secret output');
            }

            identityWorkerEvent('result', [
                'code' => $exit === 0 ? 'ok' : (str_contains($output, __('identity.users_exist')) ? 'existing-user' : 'unexpected-refusal'),
            ]);
            exit($exit);
        case 'unique':
            DB::transaction(function () use ($input, $pause): void {
                User::factory()->create($input['attributes']);
                $pause();
            });
            break;
        case 'access':
            app(IdentityAccessMutation::class)->execute(
                $input['actor'],
                $input['permission'],
                function () use ($input, $pause): void {
                    $pause();
                    if (in_array($input['change'], ['revoke', 'revoke-activity', 'revoke-employee-job'], true)) {
                        $role = Role::findOrFail($input['target']);
                        $permission = Permission::where('name', match ($input['change']) {
                            'revoke-activity' => 'activities.store',
                            'revoke-employee-job' => 'employees.jobs.delete',
                            default => 'identity.users.view',
                        })->sole();
                        $role->revokePermissionTo($permission);
                    } else {
                        User::findOrFail($input['target'])->update(['is_active' => false]);
                    }
                },
            );
            break;
    }

    identityWorkerEvent('result', ['code' => 'ok']);
    exit(0);
} catch (BusinessException $exception) {
    identityWorkerEvent('result', ['code' => $exception->errorCode, 'status' => $exception->httpStatus]);
    exit(10);
} catch (QueryException $exception) {
    $index = null;
    foreach (['users_username_unique', 'users_email_unique', 'users_phone_unique'] as $name) {
        if ((int) ($exception->errorInfo[1] ?? 0) === 1062 && str_contains((string) ($exception->errorInfo[2] ?? ''), $name)) {
            $index = $name;
        }
    }

    identityWorkerEvent('result', ['code' => $index === null ? 'unexpected-query' : 'duplicate', 'index' => $index]
        + (in_array($mode ?? null, ['provision', 'family-provision', 'employees-provision', 'contracts-provision', 'classes-provision', 'class-exceptions-provision'], true) ? ['native_code' => (int) ($exception->errorInfo[1] ?? 0)] : []));
    exit(10);
} catch (Throwable $exception) {
    identityWorkerEvent('result', ['code' => 'unexpected', 'class' => $exception::class]);
    exit(91);
}

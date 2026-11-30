<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Modules\Identity\Http\Controllers\UsersController;
use Modules\Identity\Http\Middleware\NormalizeUsersInput;
use Modules\Identity\Http\Middleware\RequireStaffSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;
use Modules\Identity\Http\Middleware\RequireUsersCapability;
use RuntimeException;

final class LegacyUsersFixture
{
    // Historical HTTP contract only. Never loaded by production route files.
    // All target Employees tests use ordinary unmodified registered routes.
    public static function register(): void
    {
        $connection = DB::connection();
        if (! app()->environment('testing') || getenv('GITHUB_ACTIONS') !== 'true'
            || $connection->getDatabaseName() !== 'kids_area_test' || $connection->getConfig('username') !== 'kids_area_ci'
            || $connection->getConfig('host') !== '127.0.0.1' || (string) $connection->getConfig('port') !== '3306'
            || $connection->getConfig('unix_socket') || getenv('DB_URL') !== '') {
            throw new RuntimeException('Historical Users fixture requires disposable CI.');
        }
        Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
            foreach ([
                ['GET', 'users', 'index', 'identity.users.view'],
                ['POST', 'users', 'store', 'identity.users.create'],
                ['GET', 'users/{user}', 'show', 'identity.users.view'],
                ['PUT', 'users/{user}', 'update', 'identity.users.update'],
                ['DELETE', 'users/{user}', 'destroy', 'identity.users.delete'],
                ['GET', 'users/{user}/avatar', 'avatar', 'identity.users.view'],
            ] as [$method, $path, $action, $capability]) {
                $route = $method === 'GET'
                    ? Route::get('/api/v1/'.$path, [UsersController::class, $action])
                    : Route::match([$method], '/api/v1/'.$path, [UsersController::class, $action]);
                $route->where('user', '[1-9][0-9]*')
                    ->middleware([RequireUsersCapability::class.':'.$capability, NormalizeUsersInput::class]);
            }
        });
    }
}

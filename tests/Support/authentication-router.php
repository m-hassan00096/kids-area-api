<?php

use App\Services\Images\NormalizedImage;
use App\Support\ApiResponse;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Hashing\HashManager;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Modules\Activities\Actions\CreateActivityGroupAction;
use Modules\Activities\Actions\DeleteActivityGroupAction;
use Modules\Activities\Actions\UpdateActivityGroupAction;
use Modules\Activities\Http\Middleware\RequireActivitiesCapability;
use Modules\Activities\Http\Requests\CreateActivityGroupRequest;
use Modules\Activities\Http\Requests\UpdateActivityGroupRequest;
use Modules\Activities\Models\Activity;
use Modules\Employees\Http\Middleware\NormalizeEmployeesInput;
use Modules\Employees\Http\Middleware\RequireEmployeesCapability;
use Modules\Employees\Http\Middleware\RequireEmploymentContractsActivated;
use Modules\Employees\Models\Employee;
use Modules\Employees\Models\EmploymentContract;
use Modules\Identity\Actions\DeleteUserAction;
use Modules\Identity\Http\Controllers\UsersController;
use Modules\Identity\Http\Middleware\FinalizeLoginSession;
use Modules\Identity\Http\Middleware\RequireStaffSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;
use Modules\Identity\Services\Avatar\AvatarStorage;
use Modules\Identity\Services\Avatar\NormalizedAvatar;
use Modules\Identity\Services\LoginThrottle;
use Modules\People\Http\Middleware\NormalizeChildrenInput;
use Modules\People\Http\Middleware\RequireFamilyCapability;
use Modules\People\Models\Child;
use Modules\People\Models\Customer;
use Modules\People\Models\Guardian;
use Modules\People\Services\Photos\ChildPhotoStorage;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\AuthenticationCommitFault;
use Tests\Support\EmployeeActionsProbe;
use Tests\Support\EmployeeBoundaryProbe;
use Tests\Support\EmployeeMutationProbe;
use Tests\Support\EmployeePhotoFixture;
use Tests\Support\EmploymentContractActionsProbe;
use Tests\Support\FamilyActionsProbe;
use Tests\Support\FamilyBoundaryProbe;
use Tests\Support\GroupsMutationProbe;
use Tests\Support\LegacyUsersFixture;
use Tests\Support\RolesCacheBarrier;
use Tests\Support\UsersBoundaryProbe;
use Tests\Support\UsersMeasuredCommit;
use Tests\Support\UsersObservedStatement;

require __DIR__.'/../../vendor/autoload.php';

// This router exists only in tests and must never serve a real environment.
if (PHP_SAPI !== 'cli-server' || getenv('APP_ENV') !== 'testing'
    || getenv('DB_DATABASE') !== 'kids_area_test' || getenv('DB_USERNAME') !== 'kids_area_ci'
    || ! in_array(getenv('DB_HOST'), ['127.0.0.1', 'localhost'], true)
    || getenv('DB_CONNECTION') !== 'mysql' || getenv('DB_URL') !== '') {
    http_response_code(503);
    exit;
}

// Trace only numeric request ordinals and fixed phase names in the guarded
// synthetic HTTP router. Never log URLs, bodies, headers or credentials.
$testTrace = $_SERVER['HTTP_X_IDENTITY_TEST_TRACE'] ?? '';
$tracePhase = static function (string $phase) use ($testTrace): void {
    if (is_string($testTrace) && preg_match('/\\A[1-9][0-9]{0,8}\\z/', $testTrace) === 1) {
        error_log('KIDS_TEST_HTTP_STAGE '.$testTrace.' '.$phase);
    }
};
register_shutdown_function(static function () use ($tracePhase): void {
    // Distinguish a PHP fatal shutdown from an early exit without logging
    // exception messages, request data, paths or credentials.
    $lastError = error_get_last();
    if ($lastError !== null && in_array($lastError['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR], true)) {
        $tracePhase('fatal_'.$lastError['type']);
    }
    $tracePhase('shutdown');
});
$tracePhase('entered');

// The child itself must confirm the comparison profile, not its parent CLI.
$runtimeMode = getenv('IDENTITY_TEST_HTTP_OPCACHE_MODE') === 'disabled' ? 'disabled' : 'default';
$opcacheLoaded = extension_loaded('Zend OPcache');
$opcacheEnabled = $opcacheLoaded && (bool) ini_get('opcache.enable');
$opcacheCli = $opcacheLoaded && (bool) ini_get('opcache.enable_cli');
$jitBytes = $opcacheLoaded ? ini_parse_quantity((string) ini_get('opcache.jit_buffer_size')) : 0;
$jitMode = $opcacheLoaded ? (string) ini_get('opcache.jit') : 'absent';
if (preg_match('/\A(?:disable|off|on|tracing|function|absent|[0-9]{1,4})\z/', $jitMode) !== 1) {
    $jitMode = 'other';
}
// The CLI-server SAPI is not the ordinary CLI SAPI. Inspect the live
// accelerator status as well as configuration, without script/file listings.
$opcacheStatus = $opcacheLoaded && function_exists('opcache_get_status') ? opcache_get_status(false) : false;
$cacheActive = is_array($opcacheStatus) && ($opcacheStatus['opcache_enabled'] ?? false);
$jitEnabled = is_array($opcacheStatus) && ($opcacheStatus['jit']['enabled'] ?? false);
$jitOn = is_array($opcacheStatus) && ($opcacheStatus['jit']['on'] ?? false);
if ($testTrace === '1') {
    error_log(sprintf(
        'KIDS_TEST_PHP_RUNTIME mode=%s opcache_loaded=%d enable=%d enable_cli=%d jit_buffer_bytes=%d jit_mode=%s cache_active=%d jit_enabled=%d jit_on=%d',
        $runtimeMode,
        (int) $opcacheLoaded,
        (int) $opcacheEnabled,
        (int) $opcacheCli,
        max(0, $jitBytes),
        $jitMode,
        (int) $cacheActive,
        (int) $jitEnabled,
        (int) $jitOn,
    ));
}
if ($runtimeMode === 'disabled' && ($opcacheEnabled || $opcacheCli || $jitBytes !== 0
    || $cacheActive || $jitEnabled || $jitOn || ! in_array($jitMode, ['disable', 'absent'], true))) {
    http_response_code(503);
    exit;
}

$request = Request::capture();
$tracePhase('request_captured');
$app = require __DIR__.'/../../bootstrap/app.php';
$tracePhase('application_loaded');
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$tracePhase('bootstrapping');
$kernel->bootstrap();
$tracePhase('bootstrapped');
config()->set('identity-browser.throttle_cleanup_lottery', [0, 100]);
// Random GC may take unrelated session locks before a targeted SQL barrier.
// Make the synthetic harness deterministic; probe-events explicitly forces GC.
config()->set('session.lottery', [0, 100]);
$tracePhase('checking_db');
$connection = DB::connection();
if (! $app->environment('testing') || $connection->getDatabaseName() !== 'kids_area_test'
    || $connection->getDriverName() !== 'mysql' || $connection->getConfig('username') !== 'kids_area_ci'
    || ! in_array($connection->getConfig('host'), ['127.0.0.1', 'localhost'], true)) {
    http_response_code(503);
    exit;
}
$tracePhase('db_config_verified');
$server = $connection->selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS principal, VERSION() AS version, @@default_storage_engine AS engine, CONNECTION_ID() AS connection_id');
if ($server->db !== 'kids_area_test' || ! str_starts_with($server->principal, 'kids_area_ci@') || ! str_starts_with($server->version, '8.') || $server->engine !== 'InnoDB' || $app->runningInConsole()) {
    http_response_code(503);
    exit;
}

$tracePhase('db_verified');
$time = $request->headers->get('X-Identity-Test-Time');
if (is_string($time) && ctype_digit($time)) {
    Carbon::setTestNow(Carbon::createFromTimestampMs((int) $time, 'UTC'));
}

$barrierDir = getenv('IDENTITY_TEST_BARRIER_DIR');
if (is_string($barrierDir) && dirname($barrierDir) === sys_get_temp_dir()
    && str_starts_with(basename($barrierDir), 'kids-auth-') && is_dir($barrierDir) && ! is_link($barrierDir)) {
    config()->set('filesystems.disks.identity-avatars.root', $barrierDir.DIRECTORY_SEPARATOR.'avatars');
    config()->set('filesystems.disks.people-child-photos.root', $barrierDir.DIRECTORY_SEPARATOR.'child-photos');
} else {
    http_response_code(503);
    exit;
}
$tracePhase('fixture_verified');
$barrier = $request->headers->get('X-Identity-Test-Barrier');
$mode = $request->headers->get('X-Identity-Test-Mode');
if ($request->headers->get('X-Identity-Test-Legacy-Users') === '1' && $request->is('api/v1/users', 'api/v1/users/*')) {
    LegacyUsersFixture::register();
}
// Target Employees tests use the actual registered controllers/routes.
if (is_string($mode) && str_starts_with($mode, 'employees-real-')) {
    EmployeePhotoFixture::configure($barrierDir.'/employee-storage');
    if ($mode === 'employees-real-account-rollback') {
        Employee::saved(static fn () => throw new RuntimeException('Synthetic linked account reference fault.'));
    }
}
// Additional F02 native fault modes are isolated and use the real registered routes.
if (is_string($mode) && str_starts_with($mode, 'employees-real-contract-')
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket'))) {
    http_response_code(503);
    exit;
}
// Activity-specific fault and barrier modes use the same guarded CI fixture.
if (is_string($mode) && str_starts_with($mode, 'activity-')
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1')) {
    http_response_code(503);
    exit;
}
// Groups fault and barrier modes use only actual registered routes in the
// fully guarded disposable MySQL fixture, never a production connection.
if (is_string($mode) && (str_starts_with($mode, 'groups-fault-') || str_starts_with($mode, 'groups-hold-'))
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')
        || ! $request->is('api/v1/activity-groups', 'api/v1/activity-groups/*'))) {
    http_response_code(503);
    exit;
}
// F03 native class-write barrier: the existing isolated CI guard is
// mandatory, and this mode can only observe the two real POST routes.
if ((in_array($mode, ['classes-hold-link-insert', 'classes-cross-midnight'], true)
        || (is_string($mode) && str_starts_with($mode, 'classes-fault-')))
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')
        || ! $request->isMethod('POST') || ! $request->is('api/v1/activity-classes', 'api/v1/activity-groups/*/synchronize'))) {
    http_response_code(503);
    exit;
}
// The read benchmark uses the real registered GETs with an explicit
// child PHP memory guard. No changes to production runtime or other tests.
if ($mode === 'classes-performance-read'
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')
        || ! $request->isMethod('GET') || ! $request->is('api/v1/activity-classes', 'api/v1/activity-classes/*')
        || ini_set('memory_limit', '128M') === false || ini_get('memory_limit') !== '128M')) {
    http_response_code(503);
    exit;
}
// Write timings are opt-in on guarded Classes POSTs and two existing
// competing Employee/Contract routes. No additional application routes.
$classesWritePerformance = $request->headers->get('X-Identity-Test-Classes-Write-Performance') === '1';
if ($classesWritePerformance) {
    $classRoute = $request->isMethod('POST') && $request->is('api/v1/activity-classes', 'api/v1/activity-groups/*/synchronize')
        && in_array($mode, ['observe', 'classes-hold-link-insert', 'classes-fault-late-link', 'activity-observe-mysql'], true);
    $ownerRoute = $mode === 'observe' && $barrier === 'second'
        && (($request->isMethod('PUT') && preg_match('/\Aapi\/v1\/employees\/[1-9][0-9]*\z/', $request->path()) === 1)
            || ($request->isMethod('POST') && preg_match('/\Aapi\/v1\/employees\/[1-9][0-9]*\/contracts\/[1-9][0-9]*\/terminate\z/', $request->path()) === 1));
    if (getenv('GITHUB_ACTIONS') !== 'true' || getenv('DB_URL') !== ''
        || $connection->getConfig('host') !== '127.0.0.1' || (string) $connection->getConfig('port') !== '3306'
        || $connection->getConfig('unix_socket') || (! $classRoute && ! $ownerRoute)
        || ini_set('memory_limit', '128M') === false || ini_get('memory_limit') !== '128M') {
        http_response_code(503);
        exit;
    }
    $request->attributes->set('_test_classes_write_performance', true);
    $connection->beforeExecuting(static function (string $query) use ($request): void {
        $sql = strtolower(str_replace(chr(96), '', $query));
        if (preg_match('/\A(?:update|delete from) activity_(?:classes|class_trainers)\b/', $sql) === 1) {
            $request->attributes->set('_test_classes_noninsert_writes', 1 + (int) $request->attributes->get('_test_classes_noninsert_writes', 0));
        }
    });
}
// Read snapshot barriers may only hold a registered Classes GET in the
// existing disposable native MySQL CI harness.
if (is_string($mode) && str_starts_with($mode, 'classes-read-')
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')
        || ! $request->isMethod('GET') || ! $request->is('api/v1/activity-classes'))) {
    http_response_code(503);
    exit;
}
// This owner-side barrier is after the Manager SELECT has executed.
// It is restricted to the actual competing owner endpoints, in CI only.
if ($mode === 'classes-owner-after-manager'
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')
        || ! (($request->isMethod('DELETE') && $request->is('api/v1/activities/*', 'api/v1/activity-groups/*'))
            || ($request->isMethod('PUT') && $request->is('api/v1/employees/*'))))) {
    http_response_code(503);
    exit;
}
// Customer fault and barrier modes are confined to the existing disposable CI fixture.
if (is_string($mode) && str_starts_with($mode, 'customer-')
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket'))) {
    http_response_code(503);
    exit;
}
// Family production-route fault/barrier modes never replace the controller.
if (is_string($mode) && str_starts_with($mode, 'family-real-')
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket'))) {
    http_response_code(503);
    exit;
}
// Role fault and barrier modes are confined to the authorized CI database.
if (is_string($mode) && (str_contains($mode, 'roles-action-') || str_contains($mode, 'role-write')
    || str_contains($mode, 'role-insert') || str_contains($mode, 'role-delete') || str_contains($mode, 'role-grant')
    || str_contains($mode, 'role-generation') || str_contains($mode, 'role-session') || str_contains($mode, 'roles-deadlock')
    || str_starts_with($mode, 'roles-cache-') || $mode === 'roles-performance')
    && (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1')) {
    http_response_code(503);
    exit;
}
// Shared local file cache exists only inside the guarded synthetic fixture.
if (is_string($mode) && str_starts_with($mode, 'roles-cache-')) {
    $cachePath = $barrierDir.DIRECTORY_SEPARATOR.'permission-cache';
    if (is_link($cachePath)) {
        http_response_code(503);
        exit;
    }
    config()->set('cache.stores.file.path', $cachePath);
    config()->set('cache.stores.file.lock_path', $cachePath);
    config()->set('permission.cache.store', 'file');
    $app->forgetInstance(PermissionRegistrar::class);
}
if (is_string($mode) && str_starts_with($mode, 'users-probe-') && $request->is('api/v1/users', 'api/v1/users/*')) {
    // Swap only the controller in the guarded test router for isolated boundary probes. The real route and middleware stack runs unchanged.
    $app->bind(UsersController::class, fn () => new UsersBoundaryProbe);
}

// The fixture FK is a reviewed test-only dependency, never a production table.
if (in_array($mode, ['users-action-protected-fk', 'hold-users-delete-fk'], true)) {
    $app->when(DeleteUserAction::class)->needs('$protectedUserForeignKeys')->give(['fixture_user_protected_fk']);
}

// Real Actions are not substituted. Only inject this synthetic postcommit
// cleanup fault in the guarded test router.
if ($mode === 'users-action-cleanup') {
    $app->bind(AvatarStorage::class, static fn () => new class extends AvatarStorage
    {
        public function delete(string $key): void
        {
            throw new RuntimeException('Synthetic avatar cleanup failure: '.$key);
        }
    });
}

// The Family transport and coordinator are exercised without registering any
// production domain routes before the Actions/API tasks.
if (is_string($mode) && (str_starts_with($mode, 'family-action-') || in_array($mode, ['family-input', 'family-write', 'family-rollback', 'family-deadlock-code', 'family-ack', 'family-revoke', 'family-session'], true))) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    config()->set('filesystems.disks.people-child-photos.root', $barrierDir.DIRECTORY_SEPARATOR.'child-photos');
    if (in_array($mode, ['family-action-photo-write-failure', 'family-action-photo-close-failure'], true)) {
        require __DIR__.'/child-photo-io-faults.php';
    }
    $familyProbe = str_starts_with($mode, 'family-action-') ? FamilyActionsProbe::class : FamilyBoundaryProbe::class;
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function () use ($familyProbe): void {
        foreach ([
            ['POST', 'children', 'store', 'people.children.store'],
            ['PUT', 'children/{child}', 'update', 'people.children.update'],
            ['PUT', 'children/{child}/status', 'status', 'people.children.change_status'],
            ['PUT', 'children/{child}/guardian', 'guardian', 'people.children.change_guardian'],
            ['PUT', 'guardians/{guardian}', 'updateGuardian', 'people.guardians.update'],
            ['PUT', 'guardians/{guardian}/status', 'guardianStatus', 'people.guardians.change_status'],
            ['GET', 'children', 'read', 'people.children.index'],
            ['GET', 'children/{child}', 'read', 'people.children.show'],
            ['GET', 'children/{child}/photo', 'read', 'people.children.show'],
            ['DELETE', 'children/{child}', $familyProbe === FamilyActionsProbe::class ? 'destroy' : 'read', 'people.children.delete'],
        ] as [$method, $path, $action, $capability]) {
            Route::match([$method], '/api/v1/'.$path, [$familyProbe, $action])
                ->where(['child' => '[1-9][0-9]*', 'guardian' => '[1-9][0-9]*'])
                ->middleware([RequireFamilyCapability::class.':'.$capability, NormalizeChildrenInput::class]);
        }
    });
}

// Native Employees input probes are test-only until the reviewed route phase.
if ($mode === 'employees-input') {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
        foreach ([
            ['GET', 'jobs', 'jobs', 'employees.jobs.index'],
            ['POST', 'jobs', 'storeJob', 'employees.jobs.store'],
            ['GET', 'jobs/{job}', 'read', 'employees.jobs.show'],
            ['PUT', 'jobs/{job}', 'updateJob', 'employees.jobs.update'],
            ['DELETE', 'jobs/{job}', 'read', 'employees.jobs.delete'],
            ['GET', 'employees', 'employees', 'employees.employees.index'],
            ['POST', 'employees', 'storeEmployee', 'employees.employees.store'],
            ['GET', 'employees/{employee}', 'read', 'employees.employees.show'],
            ['PUT', 'employees/{employee}', 'updateEmployee', 'employees.employees.update'],
            ['DELETE', 'employees/{employee}', 'read', 'employees.employees.delete'],
            ['POST', 'employees/{employee}/account', 'createAccount', 'employees.employees.show,identity.users.create'],
            ['PUT', 'employees/{employee}/account', 'updateAccount', 'employees.employees.show,identity.users.update'],
        ] as [$method, $path, $action, $capabilities]) {
            Route::match([$method], '/api/v1/'.$path, [EmployeeBoundaryProbe::class, $action])
                ->where(['job' => '[1-9][0-9]*', 'employee' => '[1-9][0-9]*'])
                ->middleware([RequireEmployeesCapability::class.':'.$capabilities, NormalizeEmployeesInput::class]);
        }
    });
}

// Guarded native boundary probes: no production Employees routes or actions.
if (is_string($mode) && in_array($mode, [
    'employees-boundary-write', 'employees-boundary-rollback', 'employees-boundary-ack',
    'employees-boundary-duplicate', 'employees-boundary-deadlock-code', 'employees-boundary-revoke',
    'employees-boundary-revoke-account', 'employees-boundary-session',
], true)) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
        foreach ([
            ['POST', 'jobs', 'storeJob', 'employees.jobs.store'],
            ['PUT', 'employees/{employee}', 'updateEmployee', 'employees.employees.update'],
            ['POST', 'employees/{employee}/account', 'createAccount', 'employees.employees.show,identity.users.create'],
            ['PUT', 'employees/{employee}/account', 'updateAccount', 'employees.employees.show,identity.users.update'],
        ] as [$method, $path, $action, $capabilities]) {
            Route::match([$method], '/api/v1/'.$path, [EmployeeMutationProbe::class, $action])
                ->where('employee', '[1-9][0-9]*')
                ->middleware([RequireEmployeesCapability::class.':'.$capabilities, NormalizeEmployeesInput::class]);
        }
    });
}

// Actual Employees Actions exercised through guarded test-only routes until T29.
if (is_string($mode) && in_array($mode, [
    'employees-action-normal', 'employees-action-stage-failure', 'employees-action-rollback',
    'employees-action-user-rollback', 'employees-action-ack', 'employees-action-cleanup-failure',
    'employees-action-duplicate-job', 'employees-action-duplicate-phone', 'employees-action-inactive-job',
], true)) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    EmployeePhotoFixture::configure($barrierDir.'/employee-storage');
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
        foreach ([
            ['POST', 'jobs', 'storeJob', 'employees.jobs.store'],
            ['PUT', 'jobs/{job}', 'updateJob', 'employees.jobs.update'],
            ['DELETE', 'jobs/{job}', 'deleteJob', 'employees.jobs.delete'],
            ['POST', 'employees', 'storeEmployee', 'employees.employees.store'],
            ['PUT', 'employees/{employee}', 'updateEmployee', 'employees.employees.update'],
            ['DELETE', 'employees/{employee}', 'deleteEmployee', 'employees.employees.delete'],
        ] as [$method, $path, $action, $capabilities]) {
            Route::match([$method], '/api/v1/'.$path, [EmployeeActionsProbe::class, $action])
                ->where(['job' => '[1-9][0-9]*', 'employee' => '[1-9][0-9]*'])
                ->middleware([RequireEmployeesCapability::class.':'.$capabilities, NormalizeEmployeesInput::class]);
        }
    });
}

if (in_array($mode, ['contracts-create-rollback', 'employees-real-contract-insert-rollback'], true)) {
    EmploymentContract::creating(static function (EmploymentContract $candidate): never {
        $confirmation = request()->input('closePreviousContract');
        $previous = is_array($confirmation)
            ? DB::table('employment_contracts')->where('employee_id', $candidate->employee_id)
                ->where('id', $confirmation['id'])->first(['end_date', 'version', 'termination_reason'])
            : null;
        // Prove the intended fault really ran after the predecessor DML
        // in the same native transaction, not at an earlier failing step.
        $closed = DB::transactionLevel() === 1 && $previous !== null
            && $previous->end_date !== null
            && (int) $previous->version === $confirmation['version'] + 1
            && $previous->termination_reason === $confirmation['reason'];
        request()->attributes->set('_test_contract_predecessor_closed', $closed);
        throw new RuntimeException('Synthetic contract insert fault: synthetic-redaction-sentinel');
    });
}

// F02 input and domain probes exist only in this guarded CI router.
if (in_array($mode, ['contracts-actions', 'contracts-create-rollback'], true)) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    EmployeePhotoFixture::configure($barrierDir.'/employee-storage');
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
        foreach ([
            ['GET', 'employees/{employee}/contracts', 'index', 'index'],
            ['GET', 'employees/{employee}/contracts/{contract}', 'show', 'show'],
            ['POST', 'employees/{employee}/contracts', 'store', 'store'],
            ['PUT', 'employees/{employee}/contracts/{contract}', 'update', 'update'],
            ['DELETE', 'employees/{employee}/contracts/{contract}', 'destroy', 'delete'],
            ['POST', 'employees/{employee}/contracts/{contract}/terminate', 'terminate', 'terminate'],
        ] as [$method, $path, $action, $permission]) {
            Route::match([$method], '/api/v1/'.$path, [EmploymentContractActionsProbe::class, $action])
                ->where(['employee' => '[1-9][0-9]*', 'contract' => '[1-9][0-9]*'])
                ->middleware([
                    RequireEmployeesCapability::class.':employees.employees.show,employees.contracts.'.$permission,
                    RequireEmploymentContractsActivated::class,
                    NormalizeEmployeesInput::class,
                ]);
        }
    });
}

// Guarded real Action fixture, not a public Groups API route.
if (in_array($mode, ['groups-create-action', 'groups-create-action-fault'], true)) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class, RequireActivitiesCapability::class.':activities.groups.store'])
        ->post('/api/v1/__fixture-groups-create', static function (CreateActivityGroupRequest $request, CreateActivityGroupAction $action) use ($mode) {
            if ($mode === 'groups-create-action-fault') {
                DB::connection()->beforeExecuting(static function (string $sql): void {
                    if (str_starts_with(strtolower(str_replace(chr(96), '', $sql)), 'insert into activity_class_trainers ')) {
                        throw new RuntimeException('Synthetic group assignment write failure.');
                    }
                });
            }
            $action->execute(request(), $request->fields());

            return ApiResponse::success(message: ApiResponse::text('activities.group_created'), status: 201);
        });
}

// Guarded real Delete Action fixture, not a public Groups API route.
if (in_array($mode, ['groups-delete-action', 'groups-delete-action-fault'], true)) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class, RequireActivitiesCapability::class.':activities.groups.delete'])
        ->delete('/api/v1/__fixture-groups-delete/{group}', static function (string $group, DeleteActivityGroupAction $action) use ($mode) {
            if ($mode === 'groups-delete-action-fault') {
                DB::connection()->beforeExecuting(static function (string $sql): void {
                    if (str_starts_with(strtolower(str_replace(chr(96), '', $sql)), 'delete from activity_group_schedules ')) {
                        throw new RuntimeException('Synthetic group schedule deletion failure.');
                    }
                });
            }
            $id = filter_var($group, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($id === false, 404);
            $action->execute(request(), $id);

            return ApiResponse::success(message: ApiResponse::text('activities.group_deleted'));
        })->where('group', '[1-9][0-9]*');
}

// Guarded real Update Action fixture, not a public Groups API route.
if (in_array($mode, ['groups-update-action', 'groups-update-action-fault'], true)) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class, RequireActivitiesCapability::class.':activities.groups.update'])
        ->put('/api/v1/__fixture-groups-update/{group}', static function (string $group, UpdateActivityGroupRequest $request, UpdateActivityGroupAction $action) use ($mode) {
            if ($mode === 'groups-update-action-fault') {
                DB::connection()->beforeExecuting(static function (string $sql): void {
                    if (str_starts_with(strtolower(str_replace(chr(96), '', $sql)), 'insert into activity_class_trainers ')) {
                        throw new RuntimeException('Synthetic group update assignment write failure.');
                    }
                });
            }
            $id = filter_var($group, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            abort_if($id === false, 404);
            $action->execute(request(), $id, $request->fields());

            return ApiResponse::success(message: ApiResponse::text('activities.group_updated'));
        })->where('group', '[1-9][0-9]*');
}

// Groups coordinator probe; no production route or fake dependency.
if (in_array($mode, ['groups-boundary-write', 'groups-boundary-rollback', 'groups-boundary-revoke', 'groups-boundary-session', 'groups-boundary-ack', 'groups-boundary-deadlock-code'], true)) {
    if (getenv('GITHUB_ACTIONS') !== 'true' || $connection->getConfig('host') !== '127.0.0.1'
        || (string) $connection->getConfig('port') !== '3306' || $connection->getConfig('unix_socket')) {
        http_response_code(503);
        exit;
    }
    Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])
        ->post('/api/v1/__fixture-groups-mutation/{operation}', [GroupsMutationProbe::class, 'handle'])
        ->whereIn('operation', ['store', 'update', 'delete', 'class-store', 'class-sync']);
}

// Isolated test-only route: prove ordinary API query events remain visible
// while real native session reads, writes and garbage collection are private.
Route::middleware('api')->get('/api/v1/__auth-review-probe', static function () use ($mode) {
    if ($mode === 'http-503') {
        abort(503, 'synthetic-redaction-sentinel');
    }
    if ($mode === 'http-403') {
        abort(403, 'synthetic-redaction-sentinel');
    }
    DB::selectOne('SELECT 1 AS synthetic_probe');

    return response()->json(['success' => true]);
});
Route::middleware(['api', RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])
    ->get('/api/v1/__auth-review-protected-probe', static function () {
        DB::selectOne('SELECT 1 AS synthetic_probe');

        return response()->json(['success' => true]);
    });
if ($mode === 'probe-events') {
    config()->set('session.lottery', [1, 1]);
}
$prefix = null;
if ($barrier !== null) {
    if (! is_string($barrierDir) || dirname($barrierDir) !== sys_get_temp_dir()
        || ! str_starts_with(basename($barrierDir), 'kids-auth-') || ! is_dir($barrierDir)
        || preg_match('/\A[a-zA-Z0-9_-]{1,50}\z/', $barrier) !== 1) {
        http_response_code(503);
        exit;
    }
    $prefix = $barrierDir.DIRECTORY_SEPARATOR.$barrier;
    file_put_contents($prefix.'.ready', json_encode(['connection_id' => (int) $server->connection_id], JSON_THROW_ON_ERROR));
}

$pause = static function () use ($prefix): void {
    if ($prefix === null) {
        throw new RuntimeException('Synthetic barrier not configured.');
    }
    file_put_contents($prefix.'.held', 'held');
    $deadline = microtime(true) + 12;
    while (microtime(true) < $deadline) {
        clearstatcache(true, $prefix.'.release');
        if (is_file($prefix.'.release')) {
            return;
        }
        usleep(20000);
    }
    throw new RuntimeException('Synthetic barrier timed out.');
};

// Pause after the real authorized PK read, before private file access.
if ($mode === 'family-real-hold-photo-read') {
    app()->instance(ChildPhotoStorage::class, new class($pause) extends ChildPhotoStorage
    {
        private bool $armed = true;

        public function __construct(private Closure $pause) {}

        public function read(string $key): NormalizedImage
        {
            if ($this->armed) {
                $this->armed = false;
                ($this->pause)();
            }

            return parent::read($key);
        }
    });
}

// A separate worker observes native Spatie's shared cache, not an imitation.
// No sensitive payload, SQL or session information is returned.
Route::middleware('api')->get('/api/v1/__fixture-roles-cache/{role}', static function (int $role) use ($mode) {
    abort_unless($mode === 'roles-cache-probe' && getenv('GITHUB_ACTIONS') === 'true', 404);
    $cache = Cache::store('file');
    $key = config('permission.cache.key');
    $cachedBefore = $cache->has($key);
    $permission = app(PermissionRegistrar::class)->getPermissions([
        'name' => 'identity.roles.show', 'guard_name' => 'web',
    ])->sole();

    return response()->json([
        'cachedBefore' => $cachedBefore, 'cachedAfter' => $cache->has($key),
        'granted' => $permission->roles->contains(fn ($item) => (int) $item->id === $role),
        'worker' => getmypid(),
    ]);
});

// A fixture-only FK writer models a future owning module, without adding
// a real production route or table. This route runs only in this guarded router.
Route::middleware('api')->post('/api/v1/__fixture-user-link/{user}', static function (int $user) use ($mode, $pause) {
    try {
        DB::transaction(function () use ($user, $mode, $pause): void {
            if ($mode === 'hold-fk-deadlock') {
                // Test-only inversion: external fixture holds a parent S
                // lock and many undo entries, then waits for the manager.
                // Users holds manager and waits for this parent row. InnoDB
                // chooses the smaller read-only Users transaction as victim.
                DB::table('fixture_user_links')->insert(array_fill(0, 100, ['user_id' => $user]));
                $pause();
                DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first();

                return;
            }
            DB::table('fixture_user_links')->insert(['user_id' => $user]);
            if ($mode === 'hold-fk-insert') {
                $pause();
            }
        }, 1);
    } catch (QueryException $failure) {
        if ((int) ($failure->errorInfo[1] ?? 0) === 1452) {
            return response()->json(['fixture' => 'parent_missing'], 409);
        }
        throw $failure;
    }

    return response()->json(['fixture' => 'linked'], 201);
});
// Only the synthetic CI fixture can invert the manager/User lock order.
// The extra undo entries make the small Role transaction the deadlock victim.
// Reuse the existing throttle table; no fixture DDL or new reset is needed.
Route::middleware('api')->post('/api/v1/__fixture-roles-deadlock/{user}', static function (int $user) use ($mode, $pause) {
    abort_unless($mode === 'hold-roles-deadlock' && getenv('GITHUB_ACTIONS') === 'true', 404);
    DB::transaction(function () use ($user, $pause): void {
        $rows = [];
        for ($i = 0; $i < 100; $i++) {
            $rows[] = ['scope' => 250, 'key_digest' => hash('sha256', 'synthetic-role-deadlock-'.$i),
                'failure_times' => '[]', 'blocked_until_ms' => null, 'expires_at_ms' => now()->getTimestampMs() + 60000];
        }
        DB::table('identity_login_throttles')->insert($rows);
        abort_if(DB::table('users')->where('id', $user)->lockForUpdate()->first(['id']) === null, 404);
        $pause();
        DB::table('roles')->where('name', 'manager')->where('guard_name', 'web')->lockForUpdate()->first(['id']);
    }, 1);

    return response()->json(['fixture' => 'committed'], 201);
});
if (in_array($mode, ['hold-avatar-before-read', 'hold-avatar-after-read', 'fault-avatar-stage'], true)) {
    $app->bind(AvatarStorage::class, static fn () => new class($mode, $pause) extends AvatarStorage
    {
        private bool $held = false;

        public function __construct(private string $mode, private Closure $pause) {}

        public function stage(#[SensitiveParameter] NormalizedAvatar $image): string
        {
            if ($this->mode === 'fault-avatar-stage') {
                throw new RuntimeException('Synthetic storage unavailable.');
            }

            return parent::stage($image);
        }

        public function read(string $key): NormalizedAvatar
        {
            if (! $this->held && $this->mode === 'hold-avatar-before-read') {
                $this->held = true;
                ($this->pause)();
            }
            $image = parent::read($key);
            if (! $this->held && $this->mode === 'hold-avatar-after-read') {
                $this->held = true;
                ($this->pause)();
            }

            return $image;
        }
    });
}
if ($mode === 'fault-users-hash') {
    // No mock framework in the cli-server bootstrap. Fail only the
    // actual hashing call; the other native HashManager methods are intact.
    Hash::swap(new class($app) extends HashManager
    {
        public function make(#[SensitiveParameter] $value, array $options = []): string
        {
            throw new RuntimeException('Synthetic hash failure.');
        }
    });
}
if (in_array($mode, ['fault-avatar-write', 'fault-avatar-close'], true)) {
    require __DIR__.'/avatar-io-faults.php';
}
$diagnostic = null;
Log::listen(static function (MessageLogged $event) use (&$diagnostic): void {
    if (is_string($event->context['exception_class'] ?? null)) {
        $diagnostic = $event->context['exception_class'];
    }
});
$inspect = $request->headers->get('X-Identity-Test-Inspect') === '1';
$logs = [];
$queries = [];
$secrets = ['synthetic-redaction-sentinel'];
if ($request->isMethod('POST') && $request->is('api/v1/activity-classes', 'api/v1/activity-groups/*/synchronize')) {
    // Synthetic fault fixture sentinels, not real HR data; assert absence
    // from captured logs, exposed query bindings and response bodies.
    $secrets[] = '98765.43';
    $secrets[] = 'Synthetic private terms redaction sentinel';
}
$familySecrets = [];
if ($inspect) {
    $fields = ['password', 'currentPassword', 'passwordConfirmation'];
    if ($request->is('api/v1/users', 'api/v1/users/*')) {
        $fields = [...$fields, 'email', 'phone'];
        $secrets = [...$secrets, UsersBoundaryProbe::KEY, UsersBoundaryProbe::PATH, UsersBoundaryProbe::RAW];
    }
    if ($request->is('api/v1/customers', 'api/v1/customers/*')) {
        $fields = [...$fields, 'name', 'mobile'];
    }
    if ($request->is('api/v1/children', 'api/v1/children/*', 'api/v1/guardians', 'api/v1/guardians/*', 'api/v1/selects')) {
        // Authorized resources legitimately contain approved personal values.
        // Always forbid these in logs/bindings and in error bodies; separately
        // keep storage keys forbidden even in authorized success projections.
        foreach (['name', 'phone', 'address', 'notes', 'birthDate', 'guardian.name', 'guardian.phone', 'guardian.address', 'filter.search'] as $field) {
            $value = $request->input($field);
            if (is_string($value) && strlen($value) >= 8) {
                $familySecrets[] = $value;
            }
        }
        foreach (DB::table('children')->get(['name', 'birth_date', 'notes', 'photo_path']) as $row) {
            foreach ((array) $row as $key => $value) {
                if (is_string($value) && strlen($value) >= 8) {
                    if ($key === 'photo_path') {
                        $secrets[] = $value;
                    } else {
                        $familySecrets[] = $value;
                    }
                }
            }
        }
        foreach (DB::table('guardians')->get(['name', 'phone', 'address']) as $row) {
            foreach ((array) $row as $value) {
                if (is_string($value) && strlen($value) >= 8) {
                    $familySecrets[] = $value;
                }
            }
        }
    }
    if ($request->is('api/v1/employees', 'api/v1/employees/*', 'api/v1/jobs', 'api/v1/jobs/*')) {
        foreach (['name', 'phone', 'address', 'notes', 'username', 'email', 'filter.search', 'monthlySalary', 'classRate', 'reason', 'closePreviousContract.reason'] as $field) {
            $value = $request->input($field);
            if (is_string($value) && strlen($value) >= 8) {
                $familySecrets[] = $value;
            }
        }
    }
    foreach ($fields as $field) {
        $value = $request->input($field);
        if (is_string($value) && strlen($value) >= 8) {
            $secrets[] = $value;
        }
    }
    foreach ($request->cookies->all() as $value) {
        if (is_string($value) && strlen($value) >= 8) {
            $secrets[] = $value;
        }
    }
    foreach (DB::table('users')->pluck('password') as $hash) {
        $secrets[] = $hash;
    }
    foreach (DB::table('users')->whereNotNull('avatar_key')->pluck('avatar_key') as $key) {
        $secrets[] = $key;
    }
    foreach (DB::table('sessions')->get(['id', 'payload']) as $session) {
        $secrets[] = $session->id;
        $secrets[] = $session->payload;
    }
    Log::listen(static function (MessageLogged $event) use (&$logs): void {
        $logs[] = [$event->message, $event->context];
    });
    DB::listen(static function (QueryExecuted $event) use (&$queries): void {
        $queries[] = [$event->sql, $event->bindings];
    });
    $connection->enableQueryLog();
}

// Real Eloquent DML occurs before these test-only injected failures.
if ($mode === 'activity-fault-after-insert') {
    Activity::created(static fn () => throw new RuntimeException('Synthetic activity failure: synthetic-redaction-sentinel'));
}
if ($mode === 'activity-fault-after-update') {
    Activity::updated(static fn () => throw new RuntimeException('Synthetic activity failure: synthetic-redaction-sentinel'));
}
if ($mode === 'activity-fault-after-delete') {
    Activity::deleted(static fn () => throw new RuntimeException('Synthetic activity failure: synthetic-redaction-sentinel'));
}

// Guarded test-only model hooks fire after actual Customer DML.
if ($mode === 'customer-fault-after-insert') {
    Customer::created(static fn () => throw new RuntimeException('Synthetic Customer failure: synthetic-redaction-sentinel'));
}
if ($mode === 'customer-fault-after-update') {
    Customer::updated(static fn () => throw new RuntimeException('Synthetic Customer failure: synthetic-redaction-sentinel'));
}
if ($mode === 'customer-fault-other-constraint') {
    Customer::created(static function (Customer $customer): void {
        // A real named CHECK failure, not a synthetic duplicate or generic mapper.
        DB::table('customers')->where('id', $customer->id)->update(['is_active' => 2]);
    });
}

// Only the guarded native fixture registers these fault callbacks.
if ($mode === 'family-real-fault-guardian') {
    Guardian::created(static fn () => throw new RuntimeException('Synthetic Family failure: synthetic-redaction-sentinel'));
}
if ($mode === 'family-real-fault-child') {
    Child::created(static fn () => throw new RuntimeException('Synthetic Family failure: synthetic-redaction-sentinel'));
}
if ($mode === 'family-real-fault-check') {
    Child::created(static function (Child $child): void {
        DB::table('children')->where('id', $child->id)->update(['gender' => 3]);
    });
}
if ($mode === 'family-real-fault-cleanup') {
    app()->instance(ChildPhotoStorage::class, new class extends ChildPhotoStorage
    {
        public function delete(string $key): void
        {
            throw new RuntimeException('Synthetic Family cleanup failure.');
        }
    });
}

$count = 0;
$credentialReads = 0;
$usersTargetReads = 0;
$usersSensitiveReads = 0;
$usersCountReads = 0;
$usersPageReads = 0;
$usersRoleReads = 0;
$usersPageLimit = '';
$usersSnapshot = 0;
$rolesReads = 0;
$rolesTargetReads = 0;
$activityReads = 0;
$groupReads = 0;
$classNameReads = 0;
$groupWrites = 0;
$classWrites = 0;
$classTrainerWrites = 0;
$groupReadyChecks = 0;
$readinessShapeReads = 0;
$authorityShapeReads = 0;
$activityTargetReads = 0;
$activityWrites = 0;
$activityPageLimit = '';
$roleGenerationWrites = 0;
$roleSessionDeletes = 0;
$selectReads = 0;
$selectHasLimit = false;
$customerReads = 0;
$customerWrites = 0;
$familyReads = 0;
$familyWrites = 0;
$employeeReads = 0;
$employeeWrites = 0;
$employeeAccountReads = 0;
$contractReads = 0;
$contractWrites = 0;
$timing = ['first_throttle_sql' => null, 'after_throttle_sql' => null, 'manager_start' => null];
$armed = true;
$restoreStatements = 0;
$staffTouches = 0;
$connection->beforeExecuting(static function (string $query, array $bindings) use ($mode, $pause, &$armed, &$count, &$credentialReads, &$usersTargetReads, &$usersSensitiveReads, &$usersCountReads, &$usersPageReads, &$usersRoleReads, &$usersPageLimit, &$usersSnapshot, &$rolesReads, &$rolesTargetReads, &$activityReads, &$groupReads, &$classNameReads, &$groupWrites, &$classWrites, &$classTrainerWrites, &$groupReadyChecks, &$readinessShapeReads, &$authorityShapeReads, &$activityTargetReads, &$activityWrites, &$activityPageLimit, &$roleGenerationWrites, &$roleSessionDeletes, &$selectReads, &$selectHasLimit, &$customerReads, &$customerWrites, &$familyReads, &$familyWrites, &$employeeReads, &$employeeWrites, &$employeeAccountReads, &$contractReads, &$contractWrites, &$secrets, &$timing, &$restoreStatements, &$staffTouches, $request, $connection): void {
    $count++;
    $sql = strtolower(str_replace(chr(96), '', $query));
    if (str_starts_with($sql, 'select') && str_contains($sql, 'from users') && str_contains($sql, 'avatar_key') && str_contains($sql, 'where users.id =')) {
        $usersTargetReads++;
    }
    if (str_contains($sql, 'synthetic_users_sensitive_probe')) {
        $usersSensitiveReads++;
    }
    if (str_starts_with($sql, 'select count(*) as aggregate from users')) {
        $usersCountReads++;
    }
    if (str_starts_with($sql, 'select') && str_contains($sql, 'from users') && str_contains($sql, 'order by users.id desc')) {
        $usersPageReads++;
        if (preg_match('/\blimit ([0-9]+)/', $sql, $match) === 1) {
            $usersPageLimit = $match[1];
        }
    }
    if (str_starts_with($sql, 'select') && str_contains($sql, 'from model_has_roles as mr') && str_contains($sql, 'mr.model_id in')) {
        $usersRoleReads++;
    }
    if ($sql === 'set transaction isolation level repeatable read, read only') {
        $usersSnapshot++;
    }
    if ($request->is('api/v1/selects') && preg_match('/\Aselect id, name from (?:roles|jobs)\b/', $sql) === 1) {
        $selectReads++;
        $selectHasLimit = $selectHasLimit || preg_match('/\blimit\b/', $sql) === 1;
    }
    if ($request->is('api/v1/roles', 'api/v1/roles/*') && str_starts_with($sql, 'select')) {
        if (preg_match('/\Aselect id from roles where\b/', $sql) === 1) {
            $rolesTargetReads++;
            $rolesReads++;
        } elseif (preg_match('/\Aselect (?:count\(\*\) as aggregate|roles\.id, roles\.name, roles\.is_active) from roles\b/', $sql) === 1
            || str_starts_with($sql, 'select mr.role_id, count(*) as aggregate from model_has_roles as mr')
            || str_starts_with($sql, 'select rp.role_id, count(*) as aggregate from role_has_permissions as rp')
            || str_starts_with($sql, 'select p.name, p.alias_name from role_has_permissions as rp')) {
            $rolesReads++;
        }
    }
    if ($request->is('api/v1/selects') && str_starts_with($sql, 'select p.name, p.alias_name from permissions as p')) {
        $selectReads++;
        $selectHasLimit = $selectHasLimit || preg_match('/\blimit\b/', $sql) === 1;
    }
    // Shape-only counters; never capture Customer SQL bindings or values.
    // beforeExecuting remains active even inside SensitiveQueryScope.
    // Count statements by shape, including a grouped EXISTS as one SELECT.
    if (str_starts_with($sql, 'select') && preg_match('/\bfrom (children|guardians)\b/', $sql) === 1) {
        $familyReads++;
        if ($request->is('api/v1/selects')) {
            $selectReads++;
            $selectHasLimit = $selectHasLimit || preg_match('/\blimit\b/', $sql) === 1;
        }
    }
    if (preg_match('/\A(?:insert into|update|delete from) (children|guardians)\b/', $sql) === 1) {
        $familyWrites++;
    }
    if (str_starts_with($sql, 'select') && preg_match('/\bfrom (employees|jobs)\b/', $sql) === 1) {
        $employeeReads++;
    }
    if (preg_match('/\A(?:insert into|update|delete from) (employees|jobs)\b/', $sql) === 1) {
        $employeeWrites++;
    }
    if (str_starts_with($sql, 'select id, username, email, is_active from users')
        || str_starts_with($sql, 'select r.id, r.name, r.guard_name from model_has_roles as mr')) {
        $employeeAccountReads++;
    }
    if (str_starts_with($sql, 'select') && preg_match('/\bfrom employment_contracts\b/', $sql) === 1) {
        $contractReads++;
        if ($request->is('api/v1/selects')) {
            $selectReads++;
            $selectHasLimit = $selectHasLimit || preg_match('/\blimit\b/', $sql) === 1;
        }
    }
    if (preg_match('/\A(?:insert into|update|delete from) employment_contracts\b/', $sql) === 1) {
        $contractWrites++;
    }
    $customerSelect = str_starts_with($sql, 'select') && preg_match('/\bfrom customers\b/', $sql) === 1;
    if ($customerSelect) {
        $customerReads++;
        if ($request->is('api/v1/selects')) {
            $selectReads++;
            $selectHasLimit = $selectHasLimit || preg_match('/\blimit\b/', $sql) === 1;
        }
    }
    $customerInsert = str_starts_with($sql, 'insert into customers ');
    $customerUpdate = str_starts_with($sql, 'update customers set ');
    if ($customerInsert || $customerUpdate || str_starts_with($sql, 'delete from customers ')) {
        $customerWrites++;
    }
    // Shape-only F03 expected-page hydration counter; other domain SELECTs
    // already enter the shared Groups counters. Keep auth/readiness separate.
    if ($request->is('api/v1/activity-classes', 'api/v1/activity-classes/*')
        && str_starts_with($sql, 'select id, name from employees where id in (')) {
        $classNameReads++;
    }
    // Shape-only Groups counters; no names, bindings or private data.
    if (str_starts_with($sql, 'select') && preg_match('/\bfrom activity_(?:groups|group_trainers|group_schedules|classes|class_trainers)\b/', $sql) === 1) {
        $groupReads++;
        if ($request->is('api/v1/selects') && str_starts_with($sql, 'select g.id, g.name, a.name as activity_name from activity_groups as g')) {
            $selectReads++;
            $selectHasLimit = $selectHasLimit || preg_match('/\blimit\b/', $sql) === 1;
        }
    }
    if (preg_match('/\A(?:insert into|update|delete from) activity_(?:groups|group_trainers|group_schedules|classes|class_trainers)\b/', $sql) === 1) {
        $groupWrites++;
        if (preg_match('/\A(?:insert into|update|delete from) activity_classes\b/', $sql) === 1) {
            $classWrites++;
        }
        if (preg_match('/\A(?:insert into|update|delete from) activity_class_trainers\b/', $sql) === 1) {
            $classTrainerWrites++;
        }
    }
    // Classify only SQL shapes, not values. Readiness includes the
    // dependency chain, while authority covers Identity table SELECTs.
    if (str_starts_with($sql, 'select')) {
        if (preg_match('/\bfrom (?:migrations|identity_feature_provisions|information_schema\.[a-z_]+)\b/', $sql) === 1) {
            $readinessShapeReads++;
        } elseif (preg_match('/\bfrom (?:users|roles|permissions|sessions|model_has_roles|model_has_permissions|role_has_permissions)\b/', $sql) === 1) {
            $authorityShapeReads++;
        }
    }
    if (str_starts_with($sql, 'select migration from migrations where migration in (?, ?, ?, ?, ?)')) {
        $groupReadyChecks++;
    }
    $activitySelect = str_starts_with($sql, 'select') && str_contains($sql, ' from activities');
    $activityAdmission = $activitySelect && preg_match('/\Aselect id from activities where\b/', $sql) === 1;
    $activityCount = $activitySelect && str_starts_with($sql, 'select count(*) as aggregate');
    $activityProjection = $activitySelect && str_starts_with($sql, 'select id, name, supports_hourly, supports_subscription, hourly_rate, monthly_price, is_active from activities');
    if ($activitySelect) {
        $activityReads++;
        if ($activityAdmission) {
            $activityTargetReads++;
        }
        if ($activityProjection && preg_match('/\blimit ([0-9]+)/', $sql, $match) === 1) {
            $activityPageLimit = $match[1];
        }
        if ($request->is('api/v1/selects') && str_starts_with($sql, 'select id, name from activities')) {
            $selectReads++;
            $selectHasLimit = $selectHasLimit || preg_match('/\blimit\b/', $sql) === 1;
        }
    }
    $activityInsert = str_starts_with($sql, 'insert into activities ');
    $activityUpdate = str_starts_with($sql, 'update activities set ');
    $activityDelete = str_starts_with($sql, 'delete from activities ');
    if ($activityInsert || $activityUpdate || $activityDelete) {
        $activityWrites++;
    }
    if ($mode === 'roles-performance') {
        if (str_starts_with($sql, 'update users set') && str_contains($sql, 'auth_version')) {
            $roleGenerationWrites++;
        }
        if (str_starts_with($sql, 'delete from sessions') && str_contains($sql, 'auth_user_id')) {
            $roleSessionDeletes++;
        }
    }
    $ns = hrtime(true);
    if (str_starts_with($sql, 'set session innodb_lock_wait_timeout =')) {
        $restoreStatements++;
        if ($restoreStatements === 1 && $mode === 'users-action-duplicate-create') {
            // Inject a real uniqueness collision AFTER validation and staging,
            // before BEGIN. Only synthetic fixtures in the guarded database.
            $statement = $connection->getPdo()->prepare('UPDATE users SET username = ? WHERE username = ?');
            $statement->execute(['Fixture.New', 'Fixture.Collision']);
        }
        if ($restoreStatements === 2 && in_array($mode, ['users-action-cache', 'roles-action-cache'], true)) {
            app()->forgetInstance(PermissionRegistrar::class);
            app()->bind(PermissionRegistrar::class, static fn () => throw new RuntimeException('Synthetic postcommit cache failure.'));
        }
        if ($restoreStatements === 2 && in_array($mode, ['fault-restore-after-commit', 'fault-restore-with-timeout', 'users-probe-mutation-restore', 'users-probe-mutation-rollback-restore', 'users-action-timeout-restore', 'roles-action-timeout-restore', 'activity-timeout-restore', 'customer-timeout-restore', 'family-real-timeout-restore', 'employees-real-timeout-restore'], true)) {
            throw new RuntimeException('Synthetic timeout restoration failure.');
        }
    }
    if ($timing['first_throttle_sql'] !== null && $timing['after_throttle_sql'] === null) {
        $timing['after_throttle_sql'] = $ns;
    }
    if ($timing['first_throttle_sql'] === null && str_starts_with($sql, 'insert into identity_login_throttles')) {
        $timing['first_throttle_sql'] = $ns;
    }
    if ($timing['manager_start'] === null && str_contains($sql, 'from roles') && str_contains($sql, 'for update')) {
        $timing['manager_start'] = $ns;
    }
    $credentialRead = str_starts_with($sql, 'select') && str_contains($sql, 'from users') && str_contains($sql, 'username');
    if ($credentialRead) {
        $credentialReads++;
    }
    if (str_starts_with($sql, 'update sessions set auth_last_activity')) {
        $staffTouches++;
    }
    // Read lock evidence is shape-only and must include statements after
    // barrier release. Ordinary session transport is not a domain lock.
    if ($request->isMethod('GET') && $request->is('api/v1/activity-classes', 'api/v1/activity-classes/*')
        && preg_match('/\b(?:from|join)\s+(?:roles|activity_(?:groups|group_schedules|group_trainers|classes|class_trainers)|employees|activities)\b/', $sql) === 1
        && preg_match('/\b(?:for update|for share|lock in share mode)\b/', $sql) === 1) {
        $request->attributes->set('_test_classes_read_locks', 1 + (int) $request->attributes->get('_test_classes_read_locks', 0));
    }
    if (! $armed) {
        return;
    }
    if (is_string($mode) && str_starts_with($mode, 'classes-read-')
        && DB::transactionLevel() === 1 && $usersSnapshot === 1) {
        $pageQuery = str_starts_with($sql, 'select activity_classes.id, activity_classes.group_id, g.name as group_name,');
        $hold = match ($mode) {
            // In each case the prior nonlocking domain SELECT(s) already
            // executed in the caller-owned REPEATABLE READ snapshot.
            'classes-read-after-actual' => $groupReads === 2 && str_starts_with($sql, 'select g.id, g.activity_id, g.name as group_name,'),
            'classes-read-before-identity' => $groupReads === 4 && str_starts_with($sql, 'select id, group_id, slot_key, occurrence_week from activity_classes '),
            'classes-read-before-page' => $groupReads === 2 && $pageQuery,
            'classes-read-before-hydration' => $groupReads >= 6 && $pageQuery,
            default => false,
        };
        if ($hold) {
            $armed = false;
            $request->attributes->set('_test_classes_read_barrier', $mode);
            $pause();

            return;
        }
    }
    // Synthetic native clock shift after preliminary discovery, just
    // before the real sorted Employee lock query. No wall-clock sleep.
    if ($mode === 'classes-cross-midnight' && DB::transactionLevel() === 1
        && str_starts_with($sql, 'select id from employees where id in (')
        && str_contains($sql, 'order by id asc for update')) {
        $armed = false;
        Carbon::setTestNow(now()->addSeconds(2));
        $request->attributes->set('_test_classes_clock_shift', true);

        return;
    }
    $managerLock = str_contains($sql, 'from roles') && str_contains($sql, 'for update');
    if ($mode === 'classes-owner-after-manager' && DB::transactionLevel() === 1) {
        // beforeExecuting sees the lock SELECT before it runs. Only pause
        // on the next statement, in the same still-open transaction.
        // This also works inside Employees' SensitiveQueryScope, which
        // suppresses QueryExecuted events but not beforeExecuting hooks.
        if ($request->attributes->get('_test_classes_manager_select_seen') === true) {
            $armed = false;
            $pause();

            return;
        }
        if ($managerLock && str_contains($sql, 'name = ?') && str_contains($sql, 'guard_name = ?')) {
            $request->attributes->set('_test_classes_manager_select_seen', true);
        }

        return;
    }
    $marker = str_starts_with($sql, 'update sessions set auth_user_id');
    $passwordWrite = str_starts_with($sql, 'update users set') && str_contains($sql, 'password');
    $revoke = str_starts_with($sql, 'delete from sessions') && str_contains($sql, 'auth_user_id');
    $activity = str_starts_with($sql, 'update sessions set auth_last_activity');
    $nativeSave = str_starts_with($sql, 'update sessions set') && str_contains($sql, 'payload');
    $nativeInsert = str_starts_with($sql, 'insert into sessions');

    $userWrite = str_starts_with($sql, 'update users set');
    $userInsert = str_starts_with($sql, 'insert into users');
    $userDelete = str_starts_with($sql, 'delete from users');
    $roleInsert = str_starts_with($sql, 'insert into model_has_roles');
    $roleCreate = str_starts_with($sql, 'insert into roles ');
    $roleWrite = str_starts_with($sql, 'update roles set ');
    $roleDelete = str_starts_with($sql, 'delete from roles ');
    $roleGrant = str_starts_with($sql, 'insert into role_has_permissions ');
    $roleGeneration = $userWrite && str_contains($sql, 'auth_version');
    if (is_string($mode) && str_starts_with($mode, 'classes-fault-') && DB::transactionLevel() === 1) {
        $classInsert = str_starts_with($sql, 'insert into activity_classes ');
        $linkInsert = str_starts_with($sql, 'insert into activity_class_trainers ');
        $fault = match ($mode) {
            'classes-fault-class-insert', 'classes-fault-occurrence-unique' => $classInsert,
            'classes-fault-after-class' => $classWrites === 1 && str_starts_with($sql, 'select') && str_contains($sql, 'from activity_classes '),
            'classes-fault-link-insert', 'classes-fault-link-unique', 'classes-fault-native-fk' => $linkInsert,
            'classes-fault-late-link' => $linkInsert && $classTrainerWrites === 2,
            default => false,
        };
        if ($fault) {
            $armed = false;
            $request->attributes->set('_test_classes_fault_site', $mode);
            // Count only the current synthetic owner's uncommitted rows on
            // this real connection; do not expose IDs, bindings or HR values.
            $group = (int) ($request->input('groupId') ?? $request->attributes->get('activity_groups_target_id'));
            if ($group < 1) {
                throw new RuntimeException('Missing guarded test owner.');
            }
            $pdo = $connection->getPdo();
            $statement = $pdo->prepare('SELECT COUNT(*) FROM activity_classes WHERE group_id = ?');
            $statement->execute([$group]);
            $request->attributes->set('_test_classes_fault_rows', (int) $statement->fetchColumn());
            $statement = $pdo->prepare('SELECT COUNT(*) FROM activity_class_trainers AS t JOIN activity_classes AS c ON c.id = t.class_id WHERE c.group_id = ?');
            $statement->execute([$group]);
            $request->attributes->set('_test_classes_fault_links', (int) $statement->fetchColumn());
            if (in_array($mode, ['classes-fault-occurrence-unique', 'classes-fault-link-unique'], true)) {
                // Insert the identical native batch in the SAME transaction
                // after the production absence check. Let the actual next
                // production INSERT hit its named MySQL unique constraint.
                $pdo->prepare($query)->execute($connection->prepareBindings($bindings));

                return;
            }
            if ($mode === 'classes-fault-native-fk') {
                // No foreign-key disable or schema mutation: the current
                // database rejects an impossible native class reference.
                $trainer = $pdo->prepare('SELECT employee_id FROM activity_group_trainers WHERE group_id = ? ORDER BY id LIMIT 1');
                $trainer->execute([$group]);
                $employee = (int) $trainer->fetchColumn();
                if ($employee < 1) {
                    throw new RuntimeException('Missing guarded test trainer.');
                }
                DB::table('activity_class_trainers')->insert(['class_id' => 0, 'employee_id' => $employee]);
            }
            throw new RuntimeException('Synthetic Classes failure: synthetic-redaction-sentinel');
        }
    }
    if (is_string($mode) && str_starts_with($mode, 'groups-fault-')) {
        $groupFault = match ($mode) {
            'groups-fault-trainer-insert' => str_starts_with($sql, 'insert into activity_group_trainers '),
            'groups-fault-schedule-insert' => str_starts_with($sql, 'insert into activity_group_schedules '),
            'groups-fault-class-insert' => str_starts_with($sql, 'insert into activity_classes '),
            'groups-fault-assignment-insert', 'groups-fault-native-fk' => str_starts_with($sql, 'insert into activity_class_trainers '),
            'groups-fault-schedule-delete' => str_starts_with($sql, 'delete from activity_group_schedules '),
            'groups-fault-native-unique' => str_starts_with($sql, 'insert into activity_groups '),
            default => false,
        };
        if ($groupFault) {
            $armed = false;
            $request->attributes->set('_test_group_fault_site', $mode);
            if ($mode === 'groups-fault-native-unique') {
                // Same transaction, after duplicate check, before real
                // Group insert. No bypass of the production unique index.
                $statement = $connection->getPdo()->prepare('INSERT INTO activity_groups (activity_id, name, start_date) VALUES (?, ?, ?)');
                $statement->execute([$request->input('activityId'), $request->input('name'), $request->input('startDate')]);

                return;
            }
            if ($mode === 'groups-fault-native-fk') {
                DB::table('activity_class_trainers')->insert(['class_id' => 0, 'employee_id' => $request->input('trainerIds.0')]);
            }
            throw new RuntimeException('Synthetic Groups failure: synthetic-redaction-sentinel');
        }
    }
    if ($roleCreate && $mode === 'roles-action-duplicate') {
        // Same real transaction: force the named MySQL unique constraint
        // AFTER the service's collation precheck, before its native insert.
        $armed = false;
        $statement = $connection->getPdo()->prepare('INSERT INTO roles (name, guard_name, is_active) VALUES (?, ?, ?)');
        $statement->execute(['Fixture Constraint Collision', 'web', 1]);

        return;
    }
    if ($mode === 'customer-fault-before-insert' && $customerInsert) {
        $armed = false;
        throw new RuntimeException('Synthetic Customer failure: synthetic-redaction-sentinel');
    }
    if ($mode === 'customer-native-save-fault' && $request->attributes->get('customers_outcome') === 'committed'
        && ($nativeSave || $nativeInsert)) {
        $armed = false;
        throw new RuntimeException('Synthetic Customer session save failure: synthetic-redaction-sentinel');
    }
    if ($mode === 'activity-native-save-fault' && $request->attributes->get('activities_outcome') === 'committed'
        && ($nativeSave || $nativeInsert)) {
        $armed = false;
        throw new RuntimeException('Synthetic native save failure: synthetic-redaction-sentinel');
    }
    if (in_array($mode, ['users-action-final-save', 'roles-action-final-save'], true) && $request->attributes->get('staff_self_revoked') && ($nativeSave || $nativeInsert)) {
        $armed = false;
        throw new RuntimeException('Synthetic postcommit native save failure.');
    }
    if ($mode === 'family-real-fault-session' && $request->attributes->get('family_outcome') === 'committed'
        && ($nativeSave || $nativeInsert)) {
        $armed = false;
        throw new RuntimeException('Synthetic Family session failure: synthetic-redaction-sentinel');
    }
    if ($mode === 'family-real-fault-reference' && str_starts_with($sql, 'select exists(')
        && str_contains($sql, 'from children') && str_contains($sql, 'photo_path')
        && $request->attributes->get('family_outcome') === 'committed') {
        $armed = false;
        throw new RuntimeException('Synthetic Family reference lookup failure.');
    }
    $hit = match ($mode) {
        'employees-real-contract-hold-role-revoke' => str_starts_with($sql, 'delete from role_has_permissions '),
        'employees-real-contract-hold-insert' => str_starts_with($sql, 'insert into employment_contracts '),
        'employees-real-contract-hold-update' => str_starts_with($sql, 'update employment_contracts set '),
        'employees-real-contract-hold-delete' => str_starts_with($sql, 'delete from employment_contracts '),
        'employees-real-hold-job-insert' => str_starts_with($sql, 'insert into jobs '),
        'employees-real-hold-job-update' => str_starts_with($sql, 'update jobs set '),
        'employees-real-hold-job-delete' => str_starts_with($sql, 'delete from jobs '),
        'employees-real-hold-insert' => str_starts_with($sql, 'insert into employees '),
        'employees-real-hold-update' => str_starts_with($sql, 'update employees set '),
        'employees-real-performance-hold-update' => str_starts_with($sql, 'update employees set ') || str_starts_with($sql, 'update employment_contracts set '),
        'employees-real-hold-delete' => str_starts_with($sql, 'delete from employees '),
        'employees-real-hold-account-insert' => $userInsert,
        'employees-real-hold-account-update' => $userWrite,
        'employees-real-fault-revoke' => $revoke,
        'employees-real-fault-link' => str_starts_with($sql, 'update employees set ') && str_contains($sql, 'user_id'),
        'family-real-hold-insert' => str_starts_with($sql, 'insert into children '),
        'family-real-hold-update', 'family-real-performance-hold-update' => str_starts_with($sql, 'update children set '),
        'family-real-hold-guardian' => str_starts_with($sql, 'update guardians set '),
        'family-real-hold-delete' => str_starts_with($sql, 'delete from children '),
        'family-real-hold-detail-guardian' => str_starts_with($sql, 'select id, name, phone, address, is_active from guardians') && $request->is('api/v1/children/*'),
        'family-real-hold-page' => str_starts_with($sql, 'select id, guardian_id, name, gender, birth_date, is_active from children') && $request->is('api/v1/children'),

        'hold-credentials', 'fault-report' => $credentialRead,
        'hold-manager', 'hold-manager-expire' => $managerLock,
        'hold-users-insert' => $userInsert,
        'activity-hold-page' => $activityProjection && $request->is('api/v1/activities'),
        'activity-hold-detail' => $activityProjection && $request->is('api/v1/activities/*'),
        'activity-hold-insert' => $activityInsert,
        'activity-hold-update' => $activityUpdate,
        'activity-performance-hold-update' => $activityUpdate || ($request->is('api/v1/activity-groups/*') && str_starts_with($sql, 'update activity_classes set ')),
        'activity-hold-delete' => $activityDelete,
        'activity-hold-manager' => $managerLock,
        'classes-hold-link-insert' => str_starts_with($sql, 'insert into activity_class_trainers ') && DB::transactionLevel() === 1,
        'groups-hold-class-insert' => str_starts_with($sql, 'insert into activity_classes '),
        'groups-hold-class-update' => str_starts_with($sql, 'update activity_classes set '),
        'groups-hold-class-delete' => str_starts_with($sql, 'delete from activity_classes '),
        'customer-hold-insert' => $customerInsert,
        'customer-hold-update', 'customer-performance-hold-update' => $customerUpdate,
        'hold-role-insert' => $roleCreate,
        'hold-role-write', 'fault-role-write' => $roleWrite,
        'hold-role-delete', 'fault-role-delete' => $roleDelete,
        'fault-role-grant' => $roleGrant,
        'fault-role-generation' => $roleGeneration,
        'fault-role-session' => $revoke,
        'hold-users-update' => $userWrite,
        'hold-users-delete-fk' => $userDelete,
        'fault-users-pivot' => $roleInsert,
        'fault-users-reference' => $userWrite && str_contains($sql, 'avatar_key'),
        'hold-marker', 'fault-marker' => $marker,
        'hold-password', 'fault-password' => $passwordWrite,
        'fault-revoke' => $revoke,
        'fault-logout' => str_starts_with($sql, 'delete from sessions') && str_contains($sql, 'where id ='),
        'hold-late-insert' => $activity,
        'hold-native-save' => $nativeSave,
        'fault-native-insert' => $nativeInsert,
        'fault-final-native-save' => $nativeSave && DB::transactionLevel() === 0 && $request->attributes->has(FinalizeLoginSession::CANDIDATE),
        default => false,
    };
    if (! $hit) {
        return;
    }
    $armed = false;
    if (str_starts_with($mode, 'fault-') || str_starts_with($mode, 'employees-real-fault-')) {
        throw new RuntimeException('Synthetic failure: '.implode(' ', $secrets));
    }
    if ($mode === 'hold-late-insert') {
        // Exercise native late INSERT, not merely UPDATE of a deleted row.
        app('session')->driver()->setExists(false);
    }
    $pause();
    if ($mode === 'hold-manager-expire') {
        Carbon::setTestNow(now()->addSecond());
    }
});

if ($mode === 'cleanup') {
    $originalWait = (int) $connection->selectOne('SELECT @@SESSION.innodb_lock_wait_timeout AS value')->value;
    $connection->statement('SET SESSION innodb_lock_wait_timeout = 5');
    try {
        app(LoginThrottle::class)->cleanup();
    } finally {
        $connection->statement('SET SESSION innodb_lock_wait_timeout = '.$originalWait);
    }
}

// Simulate a lost acknowledgement only after a real MySQL COMMIT, without
// changing production code, using a guarded disposable test connection.
if (in_array($mode, ['observe-deadlock', 'users-performance', 'roles-performance', 'activity-performance', 'activity-performance-hold-update', 'roles-action-deadlock', 'roles-action-duplicate', 'roles-action-timeout-restore', 'activity-observe-mysql', 'activity-timeout-restore', 'groups-fault-native-unique', 'groups-fault-native-fk', 'classes-fault-occurrence-unique', 'classes-fault-link-unique', 'classes-fault-native-fk', 'customer-observe-mysql', 'customer-timeout-restore', 'customer-fault-other-constraint', 'customer-performance', 'customer-performance-hold-update', 'family-real-observe', 'family-real-timeout-restore', 'family-real-fault-check', 'family-real-performance', 'family-real-performance-hold-update', 'employees-real-observe', 'employees-real-timeout-restore', 'employees-real-performance', 'employees-real-performance-hold-update'], true)) {
    $connection->getPdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [UsersObservedStatement::class, []]);
}
if ($mode === 'users-performance' && $request->isMethod('POST') && $request->is('api/v1/users')) {
    $connection->setPdo(new UsersMeasuredCommit($connection->getPdo()));
}
if ($mode === 'roles-performance' && $request->isMethod('PUT') && $request->is('api/v1/roles/*')) {
    $connection->setPdo(new UsersMeasuredCommit($connection->getPdo()));
}
if (in_array($mode, ['roles-cache-hold-commit', 'roles-cache-hold-rollback'], true) && $request->isMethod('PUT') && $request->is('api/v1/roles/*')) {
    $connection->setPdo(new RolesCacheBarrier($connection->getPdo(), $pause, $mode === 'roles-cache-hold-commit'));
}
if (in_array($mode, ['activity-performance', 'activity-performance-hold-update'], true)
    && ($request->is('api/v1/activities', 'api/v1/activities/*', 'api/v1/activity-groups', 'api/v1/activity-groups/*') || $request->is('api/v1/roles/*'))
    && in_array($request->getMethod(), ['POST', 'PUT', 'DELETE'], true)) {
    $connection->setPdo(new UsersMeasuredCommit($connection->getPdo()));
}
if (in_array($mode, ['customer-performance', 'customer-performance-hold-update'], true)
    && ($request->is('api/v1/customers', 'api/v1/customers/*') || $request->is('api/v1/roles/*'))
    && in_array($request->getMethod(), ['POST', 'PUT'], true)) {
    $connection->setPdo(new UsersMeasuredCommit($connection->getPdo()));
}
$familyPerformance = in_array($mode, ['family-real-performance', 'family-real-performance-hold-update'], true);
$employeePerformance = in_array($mode, ['employees-real-performance', 'employees-real-performance-hold-update'], true);
$handlerCounters = static function (PDO $pdo): array {
    $values = $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_key', 'Handler_read_next', 'Handler_read_prev', 'Handler_read_rnd', 'Handler_read_rnd_next', 'Handler_read_first', 'Handler_read_last')")->fetchAll(PDO::FETCH_KEY_PAIR);

    return array_map(static fn ($value): int => (int) $value, $values);
};
$classesPerformance = $mode === 'classes-performance-read' || $classesWritePerformance;
$performancePdo = ($familyPerformance || $employeePerformance || $classesPerformance) ? $connection->getPdo() : null;
$handlerBefore = $performancePdo === null ? [] : $handlerCounters($performancePdo);
if ($classesWritePerformance) {
    $connection->getPdo()->setAttribute(PDO::ATTR_STATEMENT_CLASS, [UsersObservedStatement::class, []]);
    $connection->setPdo(new UsersMeasuredCommit($connection->getPdo()));
}
if ($familyPerformance && $request->is('api/v1/children', 'api/v1/children/*', 'api/v1/guardians/*')
    && in_array($request->getMethod(), ['POST', 'PUT', 'DELETE'], true)) {
    $connection->setPdo(new UsersMeasuredCommit($connection->getPdo()));
}
if ($employeePerformance && $request->is('api/v1/jobs', 'api/v1/jobs/*', 'api/v1/employees', 'api/v1/employees/*')
    && in_array($request->getMethod(), ['POST', 'PUT', 'DELETE'], true)) {
    $connection->setPdo(new UsersMeasuredCommit($connection->getPdo()));
}
$commitFault = null;
if (in_array($mode, ['fault-commit-ack', 'users-probe-mutation-ack', 'users-action-commit-ack', 'roles-action-commit-ack', 'activity-commit-ack', 'customer-commit-ack', 'family-real-commit-ack', 'employees-real-commit-ack'], true)) {
    $commitFault = new AuthenticationCommitFault($connection->getPdo(), $connection);
    $connection->setPdo($commitFault);
}

if ($classesPerformance || in_array($mode, ['users-performance', 'roles-performance', 'activity-performance', 'activity-performance-hold-update', 'customer-performance', 'customer-performance-hold-update', 'family-real-performance', 'family-real-performance-hold-update', 'employees-real-performance', 'employees-real-performance-hold-update'], true)) {
    memory_reset_peak_usage();
}
$tracePhase('handling');
$response = $kernel->handle($request);
$tracePhase('handled');
if ($classesPerformance || in_array($mode, ['users-performance', 'roles-performance', 'activity-performance', 'activity-performance-hold-update', 'customer-performance', 'customer-performance-hold-update', 'family-real-performance', 'family-real-performance-hold-update', 'employees-real-performance', 'employees-real-performance-hold-update'], true)) {
    $response->headers->set('X-Test-Php-Peak-Bytes', (string) memory_get_peak_usage(true));
    $usage = getrusage();
    if (is_array($usage) && isset($usage['ru_maxrss'])) {
        $response->headers->set('X-Test-Process-Peak-Rss', (string) $usage['ru_maxrss']);
    }
    foreach (['lock_wait_ms' => 'Lock-Wait-Ms', 'lock_span_ms' => 'Lock-Span-Ms', 'commit_ms' => 'Commit-Ms'] as $attribute => $header) {
        $value = $request->attributes->get('_test_users_'.$attribute);
        if (is_float($value)) {
            $prefix = $classesWritePerformance ? 'X-Test-Activity-' : match ($mode) {
                'roles-performance' => 'X-Test-Roles-',
                'activity-performance', 'activity-performance-hold-update' => 'X-Test-Activity-',
                'customer-performance', 'customer-performance-hold-update' => 'X-Test-Customer-',
                'family-real-performance', 'family-real-performance-hold-update' => 'X-Test-Family-',
                'employees-real-performance', 'employees-real-performance-hold-update' => 'X-Test-Employees-',
                default => 'X-Test-Users-',
            };
            $response->headers->set($prefix.$header, (string) round($value, 3));
        }
    }
}
if ($performancePdo !== null) {
    // Direct, metadata-only session counters; do not log queries or bindings.
    // These are handler operations for the whole HTTP request, not exact
    // per-statement rows examined. The observations are outside HTTP SQL count.
    $handlerAfter = $handlerCounters($performancePdo);
    $delta = [];
    foreach ($handlerBefore as $key => $value) {
        $delta[$key] = max(0, $handlerAfter[$key] - $value);
    }
    $performancePrefix = $classesPerformance ? 'X-Test-Classes-' : ($employeePerformance ? 'X-Test-Employees-' : 'X-Test-Family-');
    if ($classesPerformance) {
        $response->headers->set('X-Test-Classes-Memory-Limit', (string) ini_get('memory_limit'));
    }
    $response->headers->set($performancePrefix.'Handler-Reads', (string) array_sum($delta));
    if ($classesWritePerformance) {
        $response->headers->set('X-Test-Classes-Noninsert-Writes', (string) $request->attributes->get('_test_classes_noninsert_writes', 0));
        $failedWait = $request->attributes->get('_test_classes_failed_manager_wait_ms');
        if (is_float($failedWait)) {
            $response->headers->set('X-Test-Classes-Failed-Manager-Wait-Ms', (string) round($failedWait, 3));
            $response->headers->set('X-Test-Classes-Failed-Manager-Attempts', (string) $request->attributes->get('_test_classes_failed_manager_attempts'));
        }
        $rollbackMs = $request->attributes->get('_test_classes_rollback_ms');
        if (is_float($rollbackMs)) {
            $response->headers->set('X-Test-Classes-Rollback-Ms', (string) round($rollbackMs, 3));
        }
    }
    $transactionMs = $request->attributes->get('_test_users_transaction_ms');
    if (is_float($transactionMs)) {
        $response->headers->set($performancePrefix.'Transaction-Ms', (string) round($transactionMs, 3));
    }
}
if ($commitFault !== null) {
    $response->headers->set('X-Test-Actual-Commit-Count', (string) $commitFault->commits);
}
$response->headers->set('X-Test-Query-Count', (string) $count);
if ($request->attributes->has('_test_roles_mysql_code')) {
    $response->headers->set('X-Test-Roles-MySQL-Code', (string) $request->attributes->get('_test_roles_mysql_code'));
    $response->headers->set('X-Test-Roles-MySQL-Count', (string) $request->attributes->get('_test_roles_mysql_count'));
}
$response->headers->set('X-Test-Users-Deadlock-Count', (string) $request->attributes->get('_test_users_deadlock_count', 0));
if ($request->attributes->has('_test_users_deadlock_code')) {
    $response->headers->set('X-Test-Users-Deadlock-Code', (string) $request->attributes->get('_test_users_deadlock_code'));
}
$response->headers->set('X-Test-Users-Touches', (string) $staffTouches);
$response->headers->set('X-Test-Users-Self-Revoked', $request->attributes->get('staff_self_revoked') ? '1' : '0');
$outcome = $request->attributes->get('identity_users_outcome');
if (is_string($outcome)) {
    $response->headers->set('X-Test-Users-Outcome', $outcome);
}
$rolesOutcome = $request->attributes->get('identity_roles_outcome');
if (is_string($rolesOutcome)) {
    $response->headers->set('X-Test-Roles-Outcome', $rolesOutcome);
}
if ($diagnostic !== null) {
    $response->headers->set('X-Test-Exception-Class', $diagnostic);
}
if (in_array($mode, ['contracts-actions', 'contracts-create-rollback', 'employees-real-contract-insert-rollback'], true)) {
    $site = $request->attributes->get('_test_contract_failure_site');
    if (is_string($site)) {
        $response->headers->set('X-Test-Contract-Failure-Site', $site);
    }
    $response->headers->set('X-Test-Contract-Predecessor-Closed', $request->attributes->get('_test_contract_predecessor_closed') === true ? '1' : '0');
}
$response->headers->set('X-Test-Credential-Reads', (string) $credentialReads);
$response->headers->set('X-Test-Users-Target-Reads', (string) $usersTargetReads);
$response->headers->set('X-Test-Users-Sensitive-Reads', (string) $usersSensitiveReads);
$response->headers->set('X-Test-Users-Count-Reads', (string) $usersCountReads);
$response->headers->set('X-Test-Users-Page-Reads', (string) $usersPageReads);
$response->headers->set('X-Test-Users-Role-Reads', (string) $usersRoleReads);
$response->headers->set('X-Test-Users-Page-Limit', $usersPageLimit);
$response->headers->set('X-Test-Users-Snapshot', (string) $usersSnapshot);
$response->headers->set('X-Test-Roles-Reads', (string) $rolesReads);
$response->headers->set('X-Test-Roles-Target-Reads', (string) $rolesTargetReads);
$response->headers->set('X-Test-Activity-Reads', (string) $activityReads);
$response->headers->set('X-Test-Group-Reads', (string) $groupReads);
$response->headers->set('X-Test-Class-Domain-Reads', (string) ($groupReads + $classNameReads));
if ($request->isMethod('GET') && $request->is('api/v1/activity-classes', 'api/v1/activity-classes/*')) {
    $response->headers->set('X-Test-Classes-Read-Locks', (string) $request->attributes->get('_test_classes_read_locks', 0));
}
if ($request->attributes->has('_test_classes_read_barrier')) {
    $response->headers->set('X-Test-Classes-Read-Barrier', $request->attributes->get('_test_classes_read_barrier'));
}
$response->headers->set('X-Test-Group-Writes', (string) $groupWrites);
$response->headers->set('X-Test-Class-Writes', (string) $classWrites);
if ($request->attributes->get('_test_classes_clock_shift') === true) {
    $response->headers->set('X-Test-Classes-Clock-Shift', '1');
}
$response->headers->set('X-Test-Class-Trainer-Writes', (string) $classTrainerWrites);
if ($request->attributes->has('_test_classes_fault_site')) {
    $response->headers->set('X-Test-Classes-Fault-Site', $request->attributes->get('_test_classes_fault_site'));
    $response->headers->set('X-Test-Classes-Fault-Rows', (string) $request->attributes->get('_test_classes_fault_rows'));
    $response->headers->set('X-Test-Classes-Fault-Links', (string) $request->attributes->get('_test_classes_fault_links'));
}
if ($request->attributes->has('_test_classes_constraint')) {
    $response->headers->set('X-Test-Classes-Constraint', $request->attributes->get('_test_classes_constraint'));
}
if ($request->attributes->has('_test_group_fault_site')) {
    $response->headers->set('X-Test-Group-Fault-Site', $request->attributes->get('_test_group_fault_site'));
}
$response->headers->set('X-Test-Group-Ready-Checks', (string) $groupReadyChecks);
$response->headers->set('X-Test-Readiness-Shape-Reads', (string) $readinessShapeReads);
$response->headers->set('X-Test-Authority-Shape-Reads', (string) $authorityShapeReads);
$response->headers->set('X-Test-Activity-Target-Reads', (string) $activityTargetReads);
$response->headers->set('X-Test-Activity-Writes', (string) $activityWrites);
if ($request->attributes->has('_test_activity_mysql_code')) {
    $response->headers->set('X-Test-Activity-MySQL-Code', (string) $request->attributes->get('_test_activity_mysql_code'));
    $response->headers->set('X-Test-Activity-MySQL-Count', (string) $request->attributes->get('_test_activity_mysql_count'));
}
$response->headers->set('X-Test-Activity-Timeout-Statements', (string) $restoreStatements);
$response->headers->set('X-Test-Activity-Page-Limit', $activityPageLimit);
$activityOutcome = $request->attributes->get('activities_outcome');
if (is_string($activityOutcome)) {
    $response->headers->set('X-Test-Activity-Outcome', $activityOutcome);
}
if ($request->attributes->has('_test_classes_readiness')) {
    $response->headers->set('X-Test-Classes-Readiness', (string) $request->attributes->get('_test_classes_readiness'));
}
foreach (['calls', 'readiness', 'order', 'commits', 'wait'] as $metric) {
    if ($request->attributes->has('_test_groups_'.$metric)) {
        $response->headers->set('X-Test-Groups-'.ucfirst($metric), (string) $request->attributes->get('_test_groups_'.$metric));
    }
}
$response->headers->set('X-Test-Roles-Generation-Writes', (string) $roleGenerationWrites);
$response->headers->set('X-Test-Roles-Session-Deletes', (string) $roleSessionDeletes);
$response->headers->set('X-Test-Select-Reads', (string) $selectReads);
$response->headers->set('X-Test-Select-Has-Limit', $selectHasLimit ? '1' : '0');
$response->headers->set('X-Test-Customer-Reads', (string) $customerReads);
$response->headers->set('X-Test-Customer-Writes', (string) $customerWrites);
$response->headers->set('X-Test-Family-Reads', (string) $familyReads);
$response->headers->set('X-Test-Family-Writes', (string) $familyWrites);
foreach (['code', 'count'] as $metric) {
    if ($request->attributes->has('_test_family_mysql_'.$metric)) {
        $response->headers->set('X-Test-Family-MySQL-'.ucfirst($metric), (string) $request->attributes->get('_test_family_mysql_'.$metric));
    }
}
$response->headers->set('X-Test-Family-Timeout-Statements', (string) $restoreStatements);
$familyOutcome = $request->attributes->get('family_outcome');
if (is_string($familyOutcome)) {
    $response->headers->set('X-Test-Family-Outcome', $familyOutcome);
}
foreach (['calls', 'wait', 'commits'] as $metric) {
    if ($request->attributes->has('_test_family_'.$metric)) {
        $response->headers->set('X-Test-Family-'.ucfirst($metric), (string) $request->attributes->get('_test_family_'.$metric));
    }
}
$response->headers->set('X-Test-Employees-Timeout-Statements', (string) $restoreStatements);
$response->headers->set('X-Test-Employees-Reads', (string) $employeeReads);
$response->headers->set('X-Test-Employees-Writes', (string) $employeeWrites);
$response->headers->set('X-Test-Contracts-Reads', (string) $contractReads);
$response->headers->set('X-Test-Contracts-Writes', (string) $contractWrites);
$response->headers->set('X-Test-Employees-Account-Reads', (string) $employeeAccountReads);
foreach (['code', 'count'] as $metric) {
    if ($request->attributes->has('_test_employees_mysql_'.$metric)) {
        $response->headers->set('X-Test-Employees-MySQL-'.ucfirst($metric), (string) $request->attributes->get('_test_employees_mysql_'.$metric));
    }
}
$employeesOutcome = $request->attributes->get('employees_outcome');
if (is_string($employeesOutcome)) {
    $response->headers->set('X-Test-Employees-Outcome', $employeesOutcome);
}
foreach (['calls', 'wait', 'commits', 'order', 'file_outcome'] as $metric) {
    if ($request->attributes->has('_test_employees_'.$metric)) {
        $response->headers->set('X-Test-Employees-'.str_replace('_', '-', $metric), (string) $request->attributes->get('_test_employees_'.$metric));
    }
}
$customerOutcome = $request->attributes->get('customers_outcome');
if (is_string($customerOutcome)) {
    $response->headers->set('X-Test-Customer-Outcome', $customerOutcome);
}
if ($request->attributes->has('_test_customer_mysql_code')) {
    $response->headers->set('X-Test-Customer-MySQL-Code', (string) $request->attributes->get('_test_customer_mysql_code'));
    $response->headers->set('X-Test-Customer-MySQL-Count', (string) $request->attributes->get('_test_customer_mysql_count'));
}
$response->headers->set('X-Test-Customer-Timeout-Statements', (string) $restoreStatements);
foreach (['state', 'file_outcome', 'calls', 'wait'] as $field) {
    $value = $request->attributes->get('_test_mutation_'.$field);
    if (is_string($value)) {
        $response->headers->set('X-Test-Mutation-'.str_replace('_', '-', $field), $value);
    }
}
if ($request->attributes->get('_test_avatar_validated')) {
    $response->headers->set('X-Test-Avatar-Validated', '1');
}
if ($request->attributes->has('_test_users_fingerprint')) {
    $response->headers->set('X-Test-Users-Fingerprint', $request->attributes->get('_test_users_fingerprint'));
}
if ($timing['after_throttle_sql'] !== null) {
    $response->headers->set('X-Test-First-Throttle-Sql-Ms', (string) round(($timing['after_throttle_sql'] - $timing['first_throttle_sql']) / 1000000, 2));
}
if ($timing['manager_start'] !== null) {
    // Upper bound includes lock acquisition and native response completion.
    $response->headers->set('X-Test-Manager-Span-Ms', (string) round((hrtime(true) - $timing['manager_start']) / 1000000, 2));
}
if ($inspect) {
    $restored = $connection->logging() && $connection->getEventDispatcher() !== null;
    $queryLog = $connection->getQueryLog();
    $eventVisible = collect($queries)->contains(fn ($query) => str_contains($query[0], 'synthetic_probe'));
    $logVisible = collect($queryLog)->contains(fn ($query) => str_contains($query['query'], 'synthetic_probe'));
    $nativeVisible = collect($queries)->contains(fn ($query) => str_contains(strtolower($query[0]), 'sessions'))
        || collect($queryLog)->contains(fn ($query) => str_contains(strtolower($query['query']), 'sessions'));
    $response->headers->set('X-Test-Business-Query-Visible', $eventVisible && $logVisible ? '1' : '0');
    $usersVisible = collect($queries)->contains(fn ($query) => str_contains($query[0], 'synthetic_users_sensitive_probe'))
        || collect($queryLog)->contains(fn ($query) => str_contains($query['query'], 'synthetic_users_sensitive_probe'));
    $response->headers->set('X-Test-Users-Sensitive-Query-Visible', $usersVisible ? '1' : '0');
    $familyVisible = collect($queries)->contains(fn ($query) => preg_match('/\b(?:from|into|update)\s+\x60?(children|guardians)\b/i', $query[0]) === 1)
        || collect($queryLog)->contains(fn ($query) => preg_match('/\b(?:from|into|update)\s+\x60?(children|guardians)\b/i', $query['query']) === 1);
    $response->headers->set('X-Test-Family-Sensitive-Query-Visible', $familyVisible ? '1' : '0');
    $employeeVisible = collect($queries)->contains(fn ($query) => preg_match('/\b(?:from|into|update)\s+\x60?(employees|jobs|employment_contracts)\b/i', $query[0]) === 1)
        || collect($queryLog)->contains(fn ($query) => preg_match('/\b(?:from|into|update)\s+\x60?(employees|jobs|employment_contracts)\b/i', $query['query']) === 1);
    $response->headers->set('X-Test-Employees-Sensitive-Query-Visible', $employeeVisible ? '1' : '0');
    $classVisible = collect($queries)->contains(fn ($query) => preg_match('/\b(?:from|into|update)\s+\x60?activity_(?:groups|group_schedules|group_trainers|classes|class_trainers)\b/i', $query[0]) === 1)
        || collect($queryLog)->contains(fn ($query) => preg_match('/\b(?:from|into|update)\s+\x60?activity_(?:groups|group_schedules|group_trainers|classes|class_trainers)\b/i', $query['query']) === 1);
    $response->headers->set('X-Test-Classes-Sensitive-Query-Visible', $classVisible ? '1' : '0');
    $response->headers->set('X-Test-Employees-Restore-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Employees lock timeout restoration failed.') ? '1' : '0');
    $response->headers->set('X-Test-Family-Restore-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Family lock timeout restoration failed.') ? '1' : '0');
    $response->headers->set('X-Test-Family-Cleanup-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Child photo lifecycle retained file.') ? '1' : '0');
    $response->headers->set('X-Test-Family-Outcome-Reported', collect($logs)->contains(fn ($log) => $log[0] === 'API operation failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')
        && is_string($familyOutcome) && ($log[1]['mutation_outcome'] ?? null) === $familyOutcome) ? '1' : '0');
    $response->headers->set('X-Test-Native-Session-Query-Visible', $nativeVisible ? '1' : '0');
    $correlated = collect($logs)->contains(fn ($log) => $log[0] === 'API operation failed.' && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID'));
    $response->headers->set('X-Test-Correlated-Report', $correlated ? '1' : '0');
    $response->headers->set('X-Test-Users-Outcome-Reported', collect($logs)->contains(fn ($log) => $log[0] === 'API operation failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')
        && is_string($outcome) && ($log[1]['mutation_outcome'] ?? null) === $outcome) ? '1' : '0');
    $response->headers->set('X-Test-Roles-Outcome-Reported', collect($logs)->contains(fn ($log) => $log[0] === 'API operation failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')
        && is_string($rolesOutcome) && ($log[1]['mutation_outcome'] ?? null) === $rolesOutcome) ? '1' : '0');
    $response->headers->set('X-Test-Activity-Outcome-Reported', collect($logs)->contains(fn ($log) => $log[0] === 'API operation failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')
        && is_string($activityOutcome) && ($log[1]['mutation_outcome'] ?? null) === $activityOutcome) ? '1' : '0');
    $response->headers->set('X-Test-Customer-Outcome-Reported', collect($logs)->contains(fn ($log) => $log[0] === 'API operation failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')
        && is_string($customerOutcome) && ($log[1]['mutation_outcome'] ?? null) === $customerOutcome) ? '1' : '0');
    $response->headers->set('X-Test-Customer-Restore-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Customer lock timeout restoration failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')) ? '1' : '0');
    $customerVisible = collect($queries)->contains(fn ($query) => preg_match('/\bcustomers\b/i', $query[0]) === 1)
        || collect($queryLog)->contains(fn ($query) => preg_match('/\bcustomers\b/i', $query['query']) === 1);
    $response->headers->set('X-Test-Customer-Query-Visible', $customerVisible ? '1' : '0');
    $response->headers->set('X-Test-Activity-Restore-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Activity lock timeout restoration failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')) ? '1' : '0');
    $response->headers->set('X-Test-Roles-Restore-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Roles lock timeout restoration failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')) ? '1' : '0');
    $response->headers->set('X-Test-Roles-Cache-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Roles permission cache invalidation failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')) ? '1' : '0');
    $response->headers->set('X-Test-Users-Restore-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Users lock timeout restoration failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')) ? '1' : '0');
    $response->headers->set('X-Test-Users-Cache-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Users permission cache invalidation failed.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')) ? '1' : '0');
    $response->headers->set('X-Test-Avatar-Cleanup-Warning', collect($logs)->contains(fn ($log) => $log[0] === 'Avatar lifecycle retained file.'
        && ($log[1]['request_id'] ?? null) === $response->headers->get('X-Request-ID')
        && ($log[1]['outcome'] ?? null) === 'cleanup_failed') ? '1' : '0');
    $response->headers->set('X-Test-Error-Report-Count', (string) collect($logs)->filter(fn ($log) => $log[0] === 'API operation failed.')->count());
    $response->headers->set('X-Test-Restore-Failure', collect($logs)->contains(fn ($log) => $log[0] === 'Login lock timeout restoration failed.') ? '1' : '0');
    $connection->disableQueryLog();
    foreach (DB::table('users')->pluck('password') as $hash) {
        $secrets[] = $hash;
    }
    foreach (DB::table('users')->whereNotNull('avatar_key')->pluck('avatar_key') as $key) {
        $secrets[] = $key;
    }
    foreach (DB::table('sessions')->get(['id', 'payload']) as $session) {
        $secrets[] = $session->id;
        $secrets[] = $session->payload;
    }
    foreach ($response->headers->getCookies() as $cookie) {
        $secrets[] = $cookie->getValue();
    }
    $log = json_encode($logs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $queryLog = json_encode([$queries, $queryLog], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $body = $response->getContent();
    $safe = true;
    foreach (array_unique($secrets) as $secret) {
        if (is_string($secret) && strlen($secret) >= 8
            && (str_contains($log, $secret) || str_contains($queryLog, $secret) || str_contains($body, $secret))) {
            $safe = false;
        }
    }
    foreach (array_unique($familySecrets) as $secret) {
        if (str_contains($log, $secret) || str_contains($queryLog, $secret)
            || ($response->getStatusCode() >= 400 && str_contains($body, $secret))) {
            $safe = false;
        }
    }
    $response->headers->set('X-Test-Redacted', $safe && $restored ? '1' : '0');
    $response->headers->set('X-Test-Safe-Report', str_contains($log, 'API operation failed.') ? '1' : '0');
}
$tracePhase('sending');
$response->send();
$tracePhase('sent');
$kernel->terminate($request, $response);
$tracePhase('terminated');

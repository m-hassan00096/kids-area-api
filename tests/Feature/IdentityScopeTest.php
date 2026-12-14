<?php

namespace Tests\Feature;

use App\Services\Select\SelectRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Actions\SeedIdentityCatalogueAction;
use Modules\Identity\Models\Permission;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Support\PermissionCatalogue;
use ReflectionProperty;

class IdentityScopeTest extends IdentityDatabaseTestCase
{
    public function test_deferred_features_remain_absent(): void
    {
        app(SeedIdentityCatalogueAction::class)->execute();

        $this->assertEqualsCanonicalizing(PermissionCatalogue::keys(includeClassExceptions: false), Permission::pluck('name')->all());
        $this->assertSame(52, Permission::count());
        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertCount(9, EmployeesActivation::targetEssential());
        $this->assertCount(61, Route::getRoutes());
        $registered = (new ReflectionProperty(SelectRegistry::class, 'providers'))->getValue(app(SelectRegistry::class));
        $this->assertCount(20, $registered);
        $this->assertEqualsCanonicalizing([
            'roles', 'userFilterRoles', 'permissions', 'activities', 'activeActivities',
            'customers', 'guardians', 'childFilterGuardians', 'genders', 'guardianRelationships', 'peopleStatuses',
            'jobs', 'attendanceTypes', 'employeeStatuses', 'jobStatuses', 'compensationTypes', 'contractStatuses',
            'groups', 'activeGroups', 'trainers',
        ], array_keys($registered));
        $this->assertEqualsCanonicalizing([
            'migrations', 'users', 'roles', 'permissions', 'model_has_roles',
            'model_has_permissions', 'role_has_permissions', 'sessions', 'identity_login_throttles',
            'activities', 'identity_feature_provisions', 'customers', 'guardians', 'children', 'jobs', 'employees', 'employment_contracts',
            'activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers',
        ], DB::table('information_schema.TABLES')->whereRaw('TABLE_SCHEMA = DATABASE()')->pluck('TABLE_NAME')->all());
        $this->assertEqualsCanonicalizing([
            'PRIMARY', 'users_username_unique', 'users_email_unique', 'users_phone_unique', 'users_avatar_key_unique',
        ], collect(DB::select('SHOW INDEX FROM users'))->pluck('Key_name')->unique()->values()->all());
        $this->assertTrue(class_exists(Sanctum::class));
        $this->assertTrue(Schema::hasTable('activities'));
        $this->assertTrue(Schema::hasTable('customers'));
        $this->assertFalse(Schema::hasColumn('customers', 'deleted_at'));
        $this->assertTrue(Schema::hasTable('identity_feature_provisions'));
        $this->assertFalse(Schema::hasTable('audit_logs'));
        $this->assertFalse(Schema::hasTable('identity_access_guard'));
        $this->assertTrue(Schema::hasTable('sessions'));
        $this->assertTrue(Schema::hasTable('identity_login_throttles'));
        $this->assertTrue(Schema::hasColumn('users', 'auth_version'));
        $this->assertFalse(Schema::hasTable('personal_access_tokens'));
        $this->assertFalse(Schema::hasTable('password_reset_tokens'));
        $this->assertTrue(Schema::hasTable('jobs'));
        $this->assertTrue(Schema::hasTable('employees'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('employees')->count());
        $this->assertTrue(Schema::hasTable('employment_contracts'));
        $this->assertSame(0, DB::table('employment_contracts')->count());
        $this->assertFalse(Schema::hasColumn('employment_contracts', 'deleted_at'));
        $this->assertFalse(Schema::hasColumn('employment_contracts', 'status'));
        $this->assertFalse(Schema::hasColumn('employees', 'hire_date'));
        $this->assertFalse(Schema::hasColumn('jobs', 'is_trainer'));
        foreach (['activity_groups', 'activity_group_trainers', 'activity_group_schedules', 'activity_classes', 'activity_class_trainers'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
        $this->assertFalse(Schema::hasColumn('users', 'deleted_at'));
        $this->assertFalse(Schema::hasColumn('users', 'role_id'));
        $this->assertFileDoesNotExist(app_path('Models/User.php'));

        $approvedRoutes = [
            'up' => ['GET', 'HEAD'],
            'api/v1/__foundation-route-probe' => ['GET', 'HEAD'],
            'sanctum/csrf-cookie' => ['GET', 'HEAD'],
            'api/v1/auth/login' => ['POST'],
            'api/v1/auth/logout' => ['POST'],
            'api/v1/auth/me' => ['GET', 'HEAD'],
            'api/v1/profile/password' => ['PUT'],
            'api/v1/users/{user}' => ['GET', 'HEAD', 'PUT'],
            'api/v1/users/{user}/avatar' => ['GET', 'HEAD'],
            'api/v1/jobs' => ['GET', 'HEAD', 'POST'],
            'api/v1/jobs/{job}' => ['GET', 'HEAD', 'PUT', 'DELETE'],
            'api/v1/employees' => ['GET', 'HEAD', 'POST'],
            'api/v1/employees/{employee}' => ['GET', 'HEAD', 'PUT', 'DELETE'],
            'api/v1/employees/{employee}/account' => ['POST', 'PUT'],
            'api/v1/employees/{employee}/contracts' => ['GET', 'HEAD', 'POST'],
            'api/v1/employees/{employee}/contracts/{contract}' => ['GET', 'HEAD', 'PUT', 'DELETE'],
            'api/v1/employees/{employee}/contracts/{contract}/terminate' => ['POST'],
            'api/v1/selects' => ['GET', 'HEAD'],
            'api/v1/roles' => ['GET', 'HEAD', 'POST'],
            'api/v1/roles/{role}' => ['GET', 'HEAD', 'PUT', 'DELETE'],
            'api/v1/activities' => ['GET', 'HEAD', 'POST'],
            'api/v1/activities/{activity}' => ['GET', 'HEAD', 'PUT', 'DELETE'],
            'api/v1/activity-groups' => ['GET', 'HEAD', 'POST'],
            'api/v1/activity-groups/{group}' => ['GET', 'HEAD', 'PUT', 'DELETE'],
            'api/v1/activity-classes' => ['GET', 'HEAD', 'POST'],
            'api/v1/activity-groups/{group}/synchronize' => ['POST'],
            'api/v1/activity-classes/{class}' => ['GET', 'HEAD'],
            'api/v1/customers' => ['POST'],
            'api/v1/customers/{customer}' => ['GET', 'HEAD', 'PUT'],
            'api/v1/children' => ['GET', 'HEAD', 'POST'],
            'api/v1/children/{child}' => ['GET', 'HEAD', 'PUT', 'DELETE'],
            'api/v1/children/{child}/status' => ['PUT'],
            'api/v1/children/{child}/guardian' => ['PUT'],
            'api/v1/children/{child}/photo' => ['GET', 'HEAD'],
            'api/v1/guardians/{guardian}' => ['PUT'],
            'api/v1/guardians/{guardian}/status' => ['PUT'],
        ];
        foreach (Route::getRoutes() as $route) {
            if (isset($approvedRoutes[$route->uri()])) {
                $this->assertSame([], array_diff($route->methods(), $approvedRoutes[$route->uri()]));
                $approvedRoutes[$route->uri()] = array_values(array_diff($approvedRoutes[$route->uri()], $route->methods()));
                if ($approvedRoutes[$route->uri()] === []) {
                    unset($approvedRoutes[$route->uri()]);
                }

                continue;
            }
            $this->fail('Unexpected route in approved Identity, Activities, People and Employees checkpoint inventory: '.$route->uri());
        }
        // Only the approved implemented Identity, Activities, People and Employees routes may be registered.
        $this->assertSame([], $approvedRoutes);
    }
}

<?php

namespace Modules\Employees\Providers;

use App\Services\Select\SelectRegistry;
use Illuminate\Support\ServiceProvider;
use Modules\Employees\Services\Select\AttendanceTypeOptionsProvider;
use Modules\Employees\Services\Select\EmployeeStatusOptionsProvider;
use Modules\Employees\Services\Select\JobOptionsProvider;
use Modules\Employees\Services\Select\JobStatusOptionsProvider;
use Modules\Identity\Services\EmployeesActivation;

final class EmployeesServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $registry = $this->app->make(SelectRegistry::class);
        $gate = static function (): void {
            app(EmployeesActivation::class)->requireReadyForRead();
        };
        $registry->register('jobs', new JobOptionsProvider, $gate);
        $registry->register('attendanceTypes', new AttendanceTypeOptionsProvider, $gate);
        $registry->register('employeeStatuses', new EmployeeStatusOptionsProvider, $gate);
        $registry->register('jobStatuses', new JobStatusOptionsProvider, $gate);
    }
}

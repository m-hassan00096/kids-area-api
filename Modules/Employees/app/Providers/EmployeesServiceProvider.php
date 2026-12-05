<?php

namespace Modules\Employees\Providers;

use App\Services\Select\SelectRegistry;
use Illuminate\Support\ServiceProvider;
use Modules\Employees\Services\Select\AttendanceTypeOptionsProvider;
use Modules\Employees\Services\Select\CompensationTypeOptionsProvider;
use Modules\Employees\Services\Select\ContractStatusOptionsProvider;
use Modules\Employees\Services\Select\EmployeeStatusOptionsProvider;
use Modules\Employees\Services\Select\JobOptionsProvider;
use Modules\Employees\Services\Select\JobStatusOptionsProvider;
use Modules\Employees\Services\Select\TrainerOptionsProvider;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use Modules\Identity\Services\EmployeesActivation;
use Modules\Identity\Services\EmploymentContractsActivation;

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
        $contractsGate = static function (): void {
            app(EmploymentContractsActivation::class)->requireReadyForRead();
        };
        $registry->register('compensationTypes', new CompensationTypeOptionsProvider, $contractsGate);
        $registry->register('contractStatuses', new ContractStatusOptionsProvider, $contractsGate);
        $registry->register('trainers', new TrainerOptionsProvider, $this->app->make(ActivitiesGroupsActivation::class)->selectGate());
    }
}

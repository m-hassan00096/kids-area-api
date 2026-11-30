<?php

use Illuminate\Support\Facades\Route;
use Modules\Employees\Http\Controllers\EmployeeAccountController;
use Modules\Employees\Http\Controllers\EmployeesController;
use Modules\Employees\Http\Controllers\EmploymentContractsController;
use Modules\Employees\Http\Controllers\JobsController;
use Modules\Employees\Http\Middleware\NormalizeEmployeesInput;
use Modules\Employees\Http\Middleware\RequireEmployeesActivated;
use Modules\Employees\Http\Middleware\RequireEmployeesCapability;
use Modules\Employees\Http\Middleware\RequireEmploymentContractsActivated;
use Modules\Identity\Http\Middleware\RequireStaffSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;

Route::middleware([RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
    Route::get('jobs', [JobsController::class, 'index'])
        ->middleware([RequireEmployeesCapability::class.':employees.jobs.index', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::post('jobs', [JobsController::class, 'store'])
        ->middleware([RequireEmployeesCapability::class.':employees.jobs.store', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::get('jobs/{job}', [JobsController::class, 'show'])->where('job', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.jobs.show', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::put('jobs/{job}', [JobsController::class, 'update'])->where('job', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.jobs.update', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::delete('jobs/{job}', [JobsController::class, 'destroy'])->where('job', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.jobs.delete', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::get('employees', [EmployeesController::class, 'index'])
        ->middleware([RequireEmployeesCapability::class.':employees.employees.index', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::post('employees', [EmployeesController::class, 'store'])
        ->middleware([RequireEmployeesCapability::class.':employees.employees.store', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::get('employees/{employee}', [EmployeesController::class, 'show'])->where('employee', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::put('employees/{employee}', [EmployeesController::class, 'update'])->where('employee', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.employees.update', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::delete('employees/{employee}', [EmployeesController::class, 'destroy'])->where('employee', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.employees.delete', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::post('employees/{employee}/account', [EmployeeAccountController::class, 'store'])->where('employee', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,identity.users.create', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::put('employees/{employee}/account', [EmployeeAccountController::class, 'update'])->where('employee', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,identity.users.update', RequireEmployeesActivated::class, NormalizeEmployeesInput::class]);
    Route::get('employees/{employee}/contracts', [EmploymentContractsController::class, 'index'])->where('employee', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,employees.contracts.index', RequireEmploymentContractsActivated::class, NormalizeEmployeesInput::class]);
    Route::post('employees/{employee}/contracts', [EmploymentContractsController::class, 'store'])->where('employee', '[1-9][0-9]*')
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,employees.contracts.store', RequireEmploymentContractsActivated::class, NormalizeEmployeesInput::class]);
    Route::get('employees/{employee}/contracts/{contract}', [EmploymentContractsController::class, 'show'])->where(['employee' => '[1-9][0-9]*', 'contract' => '[1-9][0-9]*'])
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,employees.contracts.show', RequireEmploymentContractsActivated::class, NormalizeEmployeesInput::class]);
    Route::put('employees/{employee}/contracts/{contract}', [EmploymentContractsController::class, 'update'])->where(['employee' => '[1-9][0-9]*', 'contract' => '[1-9][0-9]*'])
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,employees.contracts.update', RequireEmploymentContractsActivated::class, NormalizeEmployeesInput::class]);
    Route::delete('employees/{employee}/contracts/{contract}', [EmploymentContractsController::class, 'destroy'])->where(['employee' => '[1-9][0-9]*', 'contract' => '[1-9][0-9]*'])
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,employees.contracts.delete', RequireEmploymentContractsActivated::class, NormalizeEmployeesInput::class]);
    Route::post('employees/{employee}/contracts/{contract}/terminate', [EmploymentContractsController::class, 'terminate'])->where(['employee' => '[1-9][0-9]*', 'contract' => '[1-9][0-9]*'])
        ->middleware([RequireEmployeesCapability::class.':employees.employees.show,employees.contracts.terminate', RequireEmploymentContractsActivated::class, NormalizeEmployeesInput::class]);
});

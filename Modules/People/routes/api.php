<?php

use Illuminate\Support\Facades\Route;
use Modules\Identity\Http\Middleware\RequireStaffSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;
use Modules\People\Http\Controllers\ChildController;
use Modules\People\Http\Controllers\CustomerController;
use Modules\People\Http\Controllers\GuardianController;
use Modules\People\Http\Middleware\NormalizeChildrenInput;
use Modules\People\Http\Middleware\RequireCustomerCapability;
use Modules\People\Http\Middleware\RequireFamilyCapability;

Route::middleware([RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
    Route::get('customers/{customer}', [CustomerController::class, 'show'])->where('customer', '[1-9][0-9]*')
        ->middleware(RequireCustomerCapability::class.':people.customers.show');
    Route::post('customers', [CustomerController::class, 'store'])
        ->middleware(RequireCustomerCapability::class.':people.customers.store');
    Route::put('customers/{customer}', [CustomerController::class, 'update'])->where('customer', '[1-9][0-9]*')
        ->middleware(RequireCustomerCapability::class.':people.customers.update');

    Route::get('children', [ChildController::class, 'index'])
        ->middleware([RequireFamilyCapability::class.':people.children.index', NormalizeChildrenInput::class]);
    Route::post('children', [ChildController::class, 'store'])
        ->middleware([RequireFamilyCapability::class.':people.children.store', NormalizeChildrenInput::class]);
    Route::get('children/{child}', [ChildController::class, 'show'])->where('child', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.children.show', NormalizeChildrenInput::class]);
    Route::put('children/{child}', [ChildController::class, 'update'])->where('child', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.children.update', NormalizeChildrenInput::class]);
    Route::delete('children/{child}', [ChildController::class, 'destroy'])->where('child', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.children.delete', NormalizeChildrenInput::class]);
    Route::put('children/{child}/status', [ChildController::class, 'status'])->where('child', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.children.change_status', NormalizeChildrenInput::class]);
    Route::put('children/{child}/guardian', [ChildController::class, 'guardian'])->where('child', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.children.change_guardian', NormalizeChildrenInput::class]);
    Route::put('guardians/{guardian}', [GuardianController::class, 'update'])->where('guardian', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.guardians.update', NormalizeChildrenInput::class]);
    Route::put('guardians/{guardian}/status', [GuardianController::class, 'status'])->where('guardian', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.guardians.change_status', NormalizeChildrenInput::class]);
    Route::get('children/{child}/photo', [ChildController::class, 'photo'])->where('child', '[1-9][0-9]*')
        ->middleware([RequireFamilyCapability::class.':people.children.show', NormalizeChildrenInput::class]);
});

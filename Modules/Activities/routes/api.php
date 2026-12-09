<?php

use Illuminate\Support\Facades\Route;
use Modules\Activities\Http\Controllers\ActivitiesController;
use Modules\Activities\Http\Controllers\ActivityClassesController;
use Modules\Activities\Http\Controllers\ActivityGroupsController;
use Modules\Activities\Http\Middleware\RequireActivitiesCapability;
use Modules\Activities\Http\Middleware\RequireActivityClassesCapability;
use Modules\Activities\Http\Middleware\RequireActivityGroupsCapability;
use Modules\Identity\Http\Middleware\RequireStaffSession;
use Modules\Identity\Http\Middleware\RequireStatefulBrowser;

Route::middleware([RequireStatefulBrowser::class, 'auth:sanctum', RequireStaffSession::class])->group(function (): void {
    Route::get('activities', [ActivitiesController::class, 'index'])
        ->middleware(RequireActivitiesCapability::class.':activities.index');
    Route::get('activities/{activity}', [ActivitiesController::class, 'show'])->where('activity', '[1-9][0-9]*')
        ->middleware(RequireActivitiesCapability::class.':activities.show');
    Route::post('activities', [ActivitiesController::class, 'store'])
        ->middleware(RequireActivitiesCapability::class.':activities.store');
    Route::put('activities/{activity}', [ActivitiesController::class, 'update'])->where('activity', '[1-9][0-9]*')
        ->middleware(RequireActivitiesCapability::class.':activities.update');
    Route::delete('activities/{activity}', [ActivitiesController::class, 'destroy'])->where('activity', '[1-9][0-9]*')
        ->middleware(RequireActivitiesCapability::class.':activities.delete');

    Route::get('activity-groups', [ActivityGroupsController::class, 'index'])
        ->middleware(RequireActivityGroupsCapability::class.':activities.groups.index');
    Route::get('activity-groups/{group}', [ActivityGroupsController::class, 'show'])->where('group', '[1-9][0-9]*')
        ->middleware(RequireActivityGroupsCapability::class.':activities.groups.show');
    Route::post('activity-groups', [ActivityGroupsController::class, 'store'])
        ->middleware(RequireActivityGroupsCapability::class.':activities.groups.store');
    Route::put('activity-groups/{group}', [ActivityGroupsController::class, 'update'])->where('group', '[1-9][0-9]*')
        ->middleware(RequireActivityGroupsCapability::class.':activities.groups.update');
    Route::delete('activity-groups/{group}', [ActivityGroupsController::class, 'destroy'])->where('group', '[1-9][0-9]*')
        ->middleware(RequireActivityGroupsCapability::class.':activities.groups.delete');

    Route::get('activity-classes', [ActivityClassesController::class, 'index'])
        ->middleware(RequireActivityClassesCapability::class.':activities.classes.index');
    Route::get('activity-classes/{class}', [ActivityClassesController::class, 'show'])->where('class', '[1-9][0-9]*')
        ->middleware(RequireActivityClassesCapability::class.':activities.classes.show');
    Route::post('activity-classes', [ActivityClassesController::class, 'store'])
        ->middleware(RequireActivityClassesCapability::class.':activities.classes.store');
    Route::post('activity-groups/{group}/synchronize', [ActivityClassesController::class, 'synchronize'])->where('group', '[1-9][0-9]*')
        ->middleware(RequireActivityClassesCapability::class.':activities.classes.synchronize');
});

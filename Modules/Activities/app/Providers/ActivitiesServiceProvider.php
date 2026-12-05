<?php

namespace Modules\Activities\Providers;

use App\Services\Select\SelectRegistry;
use Illuminate\Support\ServiceProvider;
use Modules\Activities\Services\Select\ActivityGroupOptionsProvider;
use Modules\Activities\Services\Select\ActivityOptionsProvider;
use Modules\Identity\Services\ActivitiesGroupsActivation;

final class ActivitiesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ActivitiesGroupsActivation::class);
    }

    public function boot(): void
    {
        $registry = $this->app->make(SelectRegistry::class);
        $registry->register('activities', new ActivityOptionsProvider(activeOnly: false));
        $registry->register('activeActivities', new ActivityOptionsProvider(activeOnly: true));
        $gate = $this->app->make(ActivitiesGroupsActivation::class)->selectGate();
        $registry->register('groups', new ActivityGroupOptionsProvider(activeOnly: false), $gate);
        $registry->register('activeGroups', new ActivityGroupOptionsProvider(activeOnly: true), $gate);
    }
}

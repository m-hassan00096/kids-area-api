<?php

namespace Modules\People\Providers;

use App\Services\Select\SelectRegistry;
use Illuminate\Support\ServiceProvider;
use Modules\People\Services\Select\ChildFilterGuardianOptionsProvider;
use Modules\People\Services\Select\CustomerOptionsProvider;
use Modules\People\Services\Select\GenderOptionsProvider;
use Modules\People\Services\Select\GuardianOptionsProvider;
use Modules\People\Services\Select\GuardianRelationshipOptionsProvider;
use Modules\People\Services\Select\PeopleStatusOptionsProvider;

final class PeopleServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        $registry = $this->app->make(SelectRegistry::class);
        $registry->register('customers', new CustomerOptionsProvider);
        $registry->register('guardians', new GuardianOptionsProvider);
        $registry->register('childFilterGuardians', new ChildFilterGuardianOptionsProvider);
        $registry->register('genders', new GenderOptionsProvider);
        $registry->register('guardianRelationships', new GuardianRelationshipOptionsProvider);
        $registry->register('peopleStatuses', new PeopleStatusOptionsProvider);
    }
}

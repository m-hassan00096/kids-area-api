<?php

namespace Modules\Identity\Providers;

use App\Services\Select\SelectRegistry;
use Illuminate\Support\ServiceProvider;
use Laravel\Sanctum\Sanctum;
use Modules\Identity\Console\BootstrapManagerCommand;
use Modules\Identity\Console\ProvisionActivityCatalogueCommand;
use Modules\Identity\Console\ProvisionActivityClassesCatalogueCommand;
use Modules\Identity\Console\ProvisionActivityClassExceptionsCatalogueCommand;
use Modules\Identity\Console\ProvisionActivityGroupsCatalogueCommand;
use Modules\Identity\Console\ProvisionCustomerCatalogueCommand;
use Modules\Identity\Console\ProvisionEmployeesCatalogueCommand;
use Modules\Identity\Console\ProvisionEmploymentContractsCatalogueCommand;
use Modules\Identity\Console\ProvisionFamilyCatalogueCommand;
use Modules\Identity\Services\Select\PermissionOptionsProvider;
use Modules\Identity\Services\Select\RoleOptionsProvider;

class IdentityServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        // The browser transport has no personal-access-token fallback.
        Sanctum::getAccessTokenFromRequestUsing(static fn () => null);

        $registry = $this->app->make(SelectRegistry::class);
        $registry->register('roles', new RoleOptionsProvider(assignment: true));
        $registry->register('userFilterRoles', new RoleOptionsProvider(assignment: false));
        $registry->register('permissions', new PermissionOptionsProvider);

        if ($this->app->runningInConsole()) {
            $this->commands([BootstrapManagerCommand::class, ProvisionActivityCatalogueCommand::class, ProvisionCustomerCatalogueCommand::class, ProvisionFamilyCatalogueCommand::class, ProvisionEmployeesCatalogueCommand::class, ProvisionEmploymentContractsCatalogueCommand::class, ProvisionActivityGroupsCatalogueCommand::class, ProvisionActivityClassesCatalogueCommand::class, ProvisionActivityClassExceptionsCatalogueCommand::class]);
        }
    }
}

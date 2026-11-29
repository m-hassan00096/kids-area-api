<?php

namespace Modules\Identity\Console;

use App\Exceptions\BusinessException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Identity\Actions\ProvisionFamilyCatalogueAction;
use Throwable;

final class ProvisionFamilyCatalogueCommand extends Command
{
    protected $signature = 'identity:provision-family-catalogue {--confirm-reviewed-upgrade : Confirm the reviewed upgrade and quiesced staff traffic}';

    protected $description = 'Apply the fixed Family Catalogue defaults once on a reviewed existing installation';

    public function handle(ProvisionFamilyCatalogueAction $action): int
    {
        if (! $this->option('confirm-reviewed-upgrade')) {
            $this->error(__('identity.family_provision_confirmation'));

            return self::FAILURE;
        }

        try {
            $applied = $action->execute();
        } catch (BusinessException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } catch (Throwable $failure) {
            Log::error('Family catalogue provisioning failed.', ['exception_class' => $failure::class]);
            $this->error(__('identity.family_provision_failed'));

            return self::FAILURE;
        }

        $this->info(__($applied ? 'identity.family_provision_completed' : 'identity.family_provision_already_completed'));

        return self::SUCCESS;
    }
}

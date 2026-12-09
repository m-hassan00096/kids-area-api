<?php

namespace Modules\Identity\Console;

use App\Exceptions\BusinessException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Identity\Actions\ProvisionActivityClassesCatalogueAction;
use Throwable;

final class ProvisionActivityClassesCatalogueCommand extends Command
{
    protected $signature = 'identity:provision-activity-classes-catalogue {--confirm-reviewed-upgrade : Confirm the reviewed upgrade and quiesced staff traffic}';

    protected $description = 'Apply the fixed Activity Classes Catalogue defaults once on a reviewed existing installation';

    public function handle(ProvisionActivityClassesCatalogueAction $action): int
    {
        if (! $this->option('confirm-reviewed-upgrade')) {
            $this->error(__('identity.classes_provision_confirmation'));

            return self::FAILURE;
        }

        try {
            $applied = $action->execute();
        } catch (BusinessException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } catch (Throwable $failure) {
            Log::error('Activity Classes catalogue provisioning failed.', ['exception_class' => $failure::class]);
            $this->error(__('identity.classes_provision_failed'));

            return self::FAILURE;
        }

        $this->info(__($applied ? 'identity.classes_provision_completed' : 'identity.classes_provision_already_completed'));

        return self::SUCCESS;
    }
}

<?php

namespace Modules\Identity\Console;

use App\Exceptions\BusinessException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Modules\Identity\Actions\ProvisionActivityClassExceptionsCatalogueAction;
use Throwable;

final class ProvisionActivityClassExceptionsCatalogueCommand extends Command
{
    protected $signature = 'identity:provision-activity-class-exceptions {--confirm-reviewed-upgrade : Confirm the reviewed upgrade and quiesced staff traffic}';

    protected $description = 'Apply the fixed Activity Class Exceptions Catalogue defaults once on a reviewed existing installation';

    public function handle(ProvisionActivityClassExceptionsCatalogueAction $action): int
    {
        if (! $this->option('confirm-reviewed-upgrade')) {
            $this->error(__('identity.class_exceptions_provision_confirmation'));

            return self::FAILURE;
        }

        try {
            $applied = $action->execute();
        } catch (BusinessException $failure) {
            $this->error($failure->getMessage());

            return self::FAILURE;
        } catch (Throwable $failure) {
            Log::error('Activity Class Exceptions catalogue provisioning failed.', ['exception_class' => $failure::class]);
            $this->error(__('identity.class_exceptions_provision_failed'));

            return self::FAILURE;
        }

        $this->info(__($applied ? 'identity.class_exceptions_provision_completed' : 'identity.class_exceptions_provision_already_completed'));

        return self::SUCCESS;
    }
}

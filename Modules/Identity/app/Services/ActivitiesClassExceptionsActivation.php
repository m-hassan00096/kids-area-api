<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ActivitiesClassExceptionsActivation
{
    public const FEATURE_KEY = ActivitiesClassSchemaProfile::EXCEPTION_FEATURE_KEY;

    public function __construct(private readonly ActivitiesClassesActivation $classes) {}

    // The caller owns the outer Identity transaction and permanent Manager lock.
    public function completed(): bool
    {
        $this->requireTransaction();
        $marker = DB::table('identity_feature_provisions')->useWritePdo()
            ->where('feature_key', self::FEATURE_KEY)->lockForUpdate()->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY) {
            $this->invalid();
        }
        $this->assertPrerequisites();

        return true;
    }

    public function assertPrerequisites(): void
    {
        $this->requireTransaction();
        // The prior chain verifies the exact full profile without duplicating
        // metadata reads or caching readiness between requests.
        $this->classes->requireCompleted(ActivitiesClassSchemaProfile::FULL);
    }

    public function requireCompleted(): void
    {
        if (! $this->completed()) {
            $this->invalid();
        }
    }

    // Current independent capability admission must already have succeeded.
    public function readyForRead(): bool
    {
        $marker = DB::table('identity_feature_provisions')->useWritePdo()
            ->where('feature_key', self::FEATURE_KEY)->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY) {
            $this->invalid();
        }
        $this->classes->requireReadyForRead(ActivitiesClassSchemaProfile::FULL);

        return true;
    }

    public function requireReadyForRead(): void
    {
        if (! $this->readyForRead()) {
            $this->invalid();
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Activity Class Exceptions activation requires the caller-owned Identity transaction.');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}

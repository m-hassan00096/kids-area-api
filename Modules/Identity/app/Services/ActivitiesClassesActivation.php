<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ActivitiesClassesActivation
{
    public const FEATURE_KEY = 'activities.classes.v1';

    public function __construct(private readonly ActivitiesGroupsActivation $groups) {}

    // The caller owns the outer Identity transaction and permanent Manager lock.
    public function completed(?string $requiredProfile = null): bool
    {
        return $this->completedProfile($requiredProfile) !== null;
    }

    private function completedProfile(?string $requiredProfile): ?string
    {
        $this->requireTransaction();
        $marker = DB::table('identity_feature_provisions')->useWritePdo()
            ->where('feature_key', self::FEATURE_KEY)->lockForUpdate()->first();
        if ($marker === null) {
            return null;
        }
        if ($marker->feature_key !== self::FEATURE_KEY) {
            $this->invalid();
        }

        return $this->prerequisiteProfile($requiredProfile);
    }

    public function assertPrerequisites(?string $requiredProfile = null): void
    {
        $this->prerequisiteProfile($requiredProfile);
    }

    private function prerequisiteProfile(?string $requiredProfile): string
    {
        $this->requireTransaction();

        // Groups verifies the exact legacy21/full25 Activities profile and
        // independent Employees and Employment Contracts prerequisites.
        return $this->groups->requireCompletedProfile($requiredProfile);
    }

    public function requireCompleted(?string $requiredProfile = null): void
    {
        $this->requireCompletedProfile($requiredProfile);
    }

    public function requireCompletedProfile(?string $requiredProfile = null): string
    {
        $profile = $this->completedProfile($requiredProfile);
        if ($profile === null) {
            $this->invalid();
        }

        return $profile;
    }

    // Read admission follows current staff capability admission. Never cache
    // the marker, schema or earlier feature readiness between requests.
    public function readyForRead(?string $requiredProfile = null): bool
    {
        $marker = DB::table('identity_feature_provisions')->useWritePdo()
            ->where('feature_key', self::FEATURE_KEY)->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY) {
            $this->invalid();
        }
        $this->groups->requireReadyForRead($requiredProfile);

        return true;
    }

    public function requireReadyForRead(?string $requiredProfile = null): void
    {
        if (! $this->readyForRead($requiredProfile)) {
            $this->invalid();
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Activity Classes activation requires the caller-owned Identity transaction.');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}

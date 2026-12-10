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
        // Groups verifies the exact legacy21/full25 Activities profile and
        // independent Employees and Employment Contracts prerequisites.
        $this->groups->requireCompleted();
    }

    public function requireCompleted(): void
    {
        if (! $this->completed()) {
            $this->invalid();
        }
    }

    // Read admission follows current staff capability admission. Never cache
    // the marker, schema or earlier feature readiness between requests.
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
        $this->groups->requireReadyForRead();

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
            throw new LogicException('Activity Classes activation requires the caller-owned Identity transaction.');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}

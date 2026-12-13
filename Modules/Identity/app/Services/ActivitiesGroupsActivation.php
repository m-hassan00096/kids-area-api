<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

final class ActivitiesGroupsActivation
{
    public const FEATURE_KEY = 'activities.groups.v1';

    public const MIGRATIONS = ActivitiesClassSchemaProfile::GROUP_MIGRATIONS;

    private ?Closure $selectGate = null;

    public function __construct(
        private readonly EmploymentContractsActivation $contracts,
        private readonly ActivitiesClassSchemaProfile $schema,
    ) {}

    // The shared singleton supplies one callback identity across the
    // three providers. It caches only the closure, never readiness or data.
    public function selectGate(): Closure
    {
        return $this->selectGate ??= $this->requireReadyForRead(...);
    }

    // Called under the permanent Manager mutex in the caller-owned transaction.
    public function completed(?string $requiredProfile = null): bool
    {
        return $this->completedProfile($requiredProfile) !== null;
    }

    private function completedProfile(?string $requiredProfile): ?string
    {
        $this->requireTransaction();
        $marker = DB::table('identity_feature_provisions')->where('feature_key', self::FEATURE_KEY)->lockForUpdate()->first();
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
        $this->contracts->requireCompleted();
        $profile = $this->schema->detect(locked: true);
        if ($profile === null || ($requiredProfile !== null && $profile !== $requiredProfile)) {
            $this->invalid();
        }

        return $profile;
    }

    public function requireCompleted(?string $requiredProfile = null): void
    {
        $this->requireCompletedProfile($requiredProfile);
    }

    // Carry the already-verified stage into the owner mutation, not another
    // schema inspection or a cross-request readiness cache.
    public function requireCompletedProfile(?string $requiredProfile = null): string
    {
        $profile = $this->completedProfile($requiredProfile);
        if ($profile === null) {
            $this->invalid();
        }

        return $profile;
    }

    // Call after capability admission and before reading feature data.
    // A corrupt recorded activation fails closed; use the primary.
    public function readyForRead(?string $requiredProfile = null): bool
    {
        $marker = DB::table('identity_feature_provisions')->useWritePdo()->where('feature_key', self::FEATURE_KEY)->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY || ! $this->schemaPresent(locked: false, requiredProfile: $requiredProfile)) {
            $this->invalid();
        }
        $this->contracts->requireReadyForRead();

        return true;
    }

    public function requireReadyForRead(?string $requiredProfile = null): void
    {
        if (! $this->readyForRead($requiredProfile)) {
            $this->invalid();
        }
    }

    // Protect cross-owner dependencies as soon as real tables exist, even
    // before grant activation. Partial/inconsistent schema fails closed.
    public function schemaForDependencies(): bool
    {
        return $this->schemaProfileForDependencies() !== null;
    }

    public function schemaProfileForDependencies(): ?string
    {
        $this->requireTransaction();
        $profile = $this->schema->detect(locked: true);
        $marker = DB::table('identity_feature_provisions')->useWritePdo()
            ->where('feature_key', self::FEATURE_KEY)->lockForUpdate()->first();
        if ($marker !== null) {
            if ($marker->feature_key !== self::FEATURE_KEY || $profile === null) {
                $this->invalid();
            }
            $this->contracts->requireCompleted();
        }

        return $profile;
    }

    private function schemaPresent(bool $locked, ?string $requiredProfile): bool
    {
        $profile = $this->schema->detect($locked);

        return $profile !== null && ($requiredProfile === null || $profile === $requiredProfile);
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Activity Groups activation requires the caller-owned Identity transaction.');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}

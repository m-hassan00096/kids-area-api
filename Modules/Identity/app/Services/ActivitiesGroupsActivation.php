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
    public function completed(): bool
    {
        $this->requireTransaction();
        $marker = DB::table('identity_feature_provisions')->where('feature_key', self::FEATURE_KEY)->lockForUpdate()->first();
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
        $this->contracts->requireCompleted();
        if (! $this->schemaPresent(locked: true)) {
            $this->invalid();
        }
    }

    public function requireCompleted(): void
    {
        if (! $this->completed()) {
            $this->invalid();
        }
    }

    // Call after capability admission and before reading feature data.
    // A corrupt recorded activation fails closed; use the primary.
    public function readyForRead(): bool
    {
        $marker = DB::table('identity_feature_provisions')->useWritePdo()->where('feature_key', self::FEATURE_KEY)->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY || ! $this->schemaPresent(locked: false)) {
            $this->invalid();
        }
        $this->contracts->requireReadyForRead();

        return true;
    }

    public function requireReadyForRead(): void
    {
        if (! $this->readyForRead()) {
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

    private function schemaPresent(bool $locked): bool
    {
        return $this->schema->detect($locked) !== null;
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

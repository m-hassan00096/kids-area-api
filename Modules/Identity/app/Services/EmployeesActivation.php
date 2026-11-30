<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;
use Modules\Employees\Support\EmployeesPermissions;
use Modules\Identity\Support\IdentityPermissions;

final class EmployeesActivation
{
    public const FEATURE_KEY = 'employees.core.v1';

    public const MIGRATIONS = [
        '2026_11_30_000014_create_jobs_table',
        '2026_11_30_000015_create_employees_table',
    ];

    public function __construct(
        private readonly ActivityCatalogueGrants $activity,
        private readonly CustomerCatalogueGrants $customer,
        private readonly FamilyCatalogueGrants $family,
    ) {}

    // All methods taking locking reads are called inside the same outer
    // Identity transaction, after acquiring the permanent Manager mutex.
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
        if (! Schema::hasTable('jobs') || ! Schema::hasTable('employees')
            || DB::table('migrations')->whereIn('migration', self::MIGRATIONS)->orderBy('migration')->lockForUpdate()->pluck('migration')->all() !== self::MIGRATIONS
            || ! $this->activity->completed() || ! $this->customer->completed() || ! $this->family->completed()) {
            $this->invalid();
        }
    }

    // Preliminary primary reads only, after capability admission. Mutations
    // repeat the authoritative gate inside the permanent Manager transaction.
    public function requireReadyForRead(): void
    {
        $markers = [ActivityCatalogueGrants::FEATURE_KEY, CustomerCatalogueGrants::FEATURE_KEY,
            FamilyCatalogueGrants::FEATURE_KEY, self::FEATURE_KEY];
        sort($markers, SORT_STRING);
        if (! Schema::hasTable('jobs') || ! Schema::hasTable('employees')
            || DB::table('migrations')->useWritePdo()->whereIn('migration', self::MIGRATIONS)->orderBy('migration')->pluck('migration')->all() !== self::MIGRATIONS) {
            $this->invalid();
        }
        $actual = DB::table('identity_feature_provisions')->useWritePdo()
            ->whereIn('feature_key', $markers)->pluck('feature_key')->all();
        sort($actual, SORT_STRING);
        if ($actual !== $markers) {
            $this->invalid();
        }
    }

    public function requireCompleted(): void
    {
        if (! $this->completed()) {
            $this->invalid();
        }
    }

    public function applicableEssential(): array
    {
        return $this->completed() ? self::targetEssential() : IdentityPermissions::ESSENTIAL;
    }

    public static function targetEssential(): array
    {
        return [...IdentityPermissions::ESSENTIAL, ...EmployeesPermissions::ESSENTIAL];
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Employees activation requires the caller-owned Identity transaction.');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}

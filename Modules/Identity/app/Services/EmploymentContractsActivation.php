<?php

namespace Modules\Identity\Services;

use App\Exceptions\BusinessException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class EmploymentContractsActivation
{
    public const FEATURE_KEY = 'employees.contracts.v1';

    public const MIGRATION = '2026_11_30_000016_create_employment_contracts_table';

    private const COLUMNS = [
        'id', 'employee_id', 'compensation_type', 'monthly_salary', 'class_rate',
        'start_date', 'end_date', 'notes', 'termination_reason', 'version',
        'created_by_user_id', 'updated_by_user_id', 'created_at', 'updated_at',
    ];

    public function __construct(private readonly EmployeesActivation $employees) {}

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
        $this->employees->requireCompleted();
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

    // Before activation the F01 employee projection remains exactly unchanged.
    // A corrupt recorded activation fails closed; never infer readiness from a
    // marker or a table alone. These preliminary reads use the primary.
    public function readyForRead(): bool
    {
        $marker = DB::table('identity_feature_provisions')->useWritePdo()->where('feature_key', self::FEATURE_KEY)->first();
        if ($marker === null) {
            return false;
        }
        if ($marker->feature_key !== self::FEATURE_KEY || ! $this->schemaPresent(locked: false)) {
            $this->invalid();
        }
        $this->employees->requireReadyForRead();

        return true;
    }

    public function requireReadyForRead(): void
    {
        if (! $this->readyForRead()) {
            $this->invalid();
        }
    }

    // Employee deletion must check references even when the table was migrated
    // but the catalogue not yet provisioned. No missing-table query for F01.
    public function schemaForEmployeeDeletion(): bool
    {
        $this->requireTransaction();
        $present = $this->schemaPresent(locked: true);
        if ($this->completed() && ! $present) {
            $this->invalid();
        }

        return $present;
    }

    private function schemaPresent(bool $locked): bool
    {
        $query = DB::table('migrations')->useWritePdo()->where('migration', self::MIGRATION)->orderBy('id');
        if ($locked) {
            $query->lockForUpdate();
        }
        $records = $query->pluck('migration')->all();
        $present = Schema::hasTable('employment_contracts');
        if (! $present && $records === []) {
            return false;
        }
        if (! $present || $records !== [self::MIGRATION] || ! Schema::hasColumns('employment_contracts', self::COLUMNS)) {
            $this->invalid();
        }

        return true;
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Employment Contracts activation requires the caller-owned Identity transaction.');
        }
    }

    private function invalid(): never
    {
        throw new BusinessException(__('identity.seed_prerequisites'), errorCode: 'IDENTITY_SEED_REQUIRED');
    }
}

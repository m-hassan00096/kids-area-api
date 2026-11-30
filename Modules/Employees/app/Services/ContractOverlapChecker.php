<?php

namespace Modules\Employees\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Employees\Models\EmploymentContract;
use Modules\Employees\Support\ContractState;
use SensitiveParameter;

final class ContractOverlapChecker
{
    // The caller already holds the Manager and target Employee row locks.
    // Lock the scoped target and candidate overlaps in a single current read,
    // never relying on a previously observed snapshot or a count-only query.
    public function lockScope(int $employeeId, ?int $contractId, #[SensitiveParameter] ?array $range): ContractMutationScope
    {
        if (DB::transactionLevel() !== 1 || $employeeId < 1 || ($contractId === null && $range === null)) {
            throw new LogicException('Contract scope requires the owning employee mutation.');
        }
        $rows = EmploymentContract::query()->useWritePdo()->where('employee_id', $employeeId)
            ->where(function ($group) use ($contractId, $range): void {
                if ($contractId !== null) {
                    $group->where('id', $contractId);
                }
                if ($range !== null) {
                    $group->orWhere(function ($overlap) use ($range, $contractId): void {
                        if ($contractId !== null) {
                            $overlap->where('id', '!=', $contractId);
                        }
                        if ($range['endDate'] !== null) {
                            $overlap->where('start_date', '<=', $range['endDate']);
                        }
                        $overlap->where(function ($end) use ($range): void {
                            $end->whereNull('end_date')->orWhere('end_date', '>=', $range['startDate']);
                        });
                    });
                }
            })->orderBy('id')->lockForUpdate()->get();
        $target = $contractId === null ? null : $rows->first(fn (EmploymentContract $row): bool => (int) $row->id === $contractId);
        $overlaps = $range === null ? collect() : $rows->reject(fn (EmploymentContract $row): bool => (int) $row->id === $contractId)->values();

        // Capture business today exactly once, after all domain locks.
        return new ContractMutationScope(ContractState::today(), $target, $overlaps);
    }
}

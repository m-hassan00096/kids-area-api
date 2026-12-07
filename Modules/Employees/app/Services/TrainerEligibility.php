<?php

namespace Modules\Employees\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use App\Support\SensitiveQueryScope;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Employees\Enums\AttendanceType;
use Modules\Employees\Enums\EmployeeStatus;

final class TrainerEligibility
{
    /**
     * Current reads under the owning outer transaction and Manager mutex.
     * Caller must already hold the sorted affected Employee locks.
     * Only eligibility facts, never contract pay, job or account details.
     * Optional finite upper bound is for scoped coverage comparisons; use
     * an open upper bound for base eligibility (a future contract qualifies).
     */
    public function snapshotLocked(array $employeeIds, string $from, ?string $through = null, ?int $maxContractRows = null): array
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Trainer coverage requires the owning outer transaction.');
        }
        self::date($from);
        if ($through !== null && self::date($through) < self::date($from)) {
            throw new LogicException('Invalid trainer coverage range.');
        }
        if ($maxContractRows !== null && ($maxContractRows < 1 || $through === null)) {
            throw new LogicException('Bounded trainer coverage requires a positive row limit and finite dates.');
        }
        foreach ($employeeIds as $id) {
            if (! is_int($id) || $id < 1) {
                throw new LogicException('Invalid locked Employee identity.');
            }
        }
        $employeeIds = array_values(array_unique($employeeIds));
        sort($employeeIds, SORT_NUMERIC);
        $db = DB::connection();

        return SensitiveQueryScope::run($db, function () use ($db, $employeeIds, $from, $through, $maxContractRows): array {
            $snapshot = [];
            $contractRows = 0;
            foreach (array_chunk($employeeIds, 500) as $ids) {
                $employees = $db->table('employees')->useWritePdo()->whereIn('id', $ids)
                    ->orderBy('id')->lockForUpdate()->get(['id', 'is_active', 'attendance_type']);
                foreach ($employees as $employee) {
                    $snapshot[(int) $employee->id] = [
                        'active' => (int) $employee->is_active === EmployeeStatus::ACTIVE->value,
                        'classAttendance' => (int) $employee->attendance_type === AttendanceType::CLASS_ATTENDANCE->value,
                        'intervals' => [],
                    ];
                }
                $contracts = $db->table('employment_contracts')->useWritePdo()->whereIn('employee_id', $ids)
                    ->where(fn ($query) => $query->whereNull('end_date')->orWhere('end_date', '>=', $from));
                if ($through !== null) {
                    $contracts->where('start_date', '<=', $through);
                }
                if ($maxContractRows !== null) {
                    $contracts->limit($maxContractRows - $contractRows + 1);
                }
                $contracts = $contracts->orderBy('employee_id')->orderBy('start_date')->lockForUpdate()
                    ->get(['employee_id', 'start_date', 'end_date']);
                $contractRows += $contracts->count();
                if ($maxContractRows !== null && $contractRows > $maxContractRows) {
                    throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
                }
                foreach ($contracts as $contract) {
                    $snapshot[(int) $contract->employee_id]['intervals'][] = [
                        'from' => $contract->start_date,
                        'through' => $contract->end_date,
                    ];
                }
            }
            foreach ($snapshot as &$employee) {
                $employee['intervals'] = self::merge($employee['intervals']);
            }
            unset($employee);

            return $snapshot;
        });
    }

    /**
     * Required dates are keyed by employee ID, including employees with
     * zero generated dates. Base eligibility is checked independently.
     */
    public function requireEligibleLocked(array $requiredDates, string $today): array
    {
        $snapshot = $this->snapshotLocked(array_keys($requiredDates), $today);
        foreach ($requiredDates as $id => $dates) {
            if (! isset($snapshot[$id])) {
                throw ValidationException::withMessages(['trainerIds' => ApiResponse::text('api.errors.validation')]);
            }
            $employee = $snapshot[$id];
            if (! $employee['active'] || ! $employee['classAttendance'] || $employee['intervals'] === []) {
                throw new BusinessException(ApiResponse::text('employees.trainer_not_eligible'), 409, 'TRAINER_NOT_ELIGIBLE');
            }
            foreach (array_unique($dates) as $date) {
                if ($date < $today) {
                    throw new LogicException('Required trainer dates must not precede captured today.');
                }
                if (! self::covers($employee['intervals'], $date)) {
                    throw new BusinessException(ApiResponse::text('employees.trainer_contract_not_covered'), 409, 'TRAINER_CONTRACT_NOT_COVERED');
                }
            }
        }

        return $snapshot;
    }

    /**
     * F03 insertion only. Required dates are the actual missing class dates,
     * not every future membership or an open-ended F02 eligibility window.
     * The caller already holds all relevant Employee rows in ascending order.
     */
    public function requireMissingDatesLocked(array $requiredDates, string $today): array
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Trainer coverage requires the owning outer transaction.');
        }
        self::date($today);
        if ($requiredDates === []) {
            return [];
        }
        if (count($requiredDates) > 500) {
            throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
        }
        $from = null;
        $through = null;
        $checks = 0;
        foreach ($requiredDates as $id => $dates) {
            if (! is_int($id) || $id < 1 || ! is_array($dates) || $dates === []) {
                throw new LogicException('Invalid required missing trainer dates.');
            }
            $checks += count($dates);
            if ($checks > 10000) {
                throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
            }
            foreach ($dates as $date) {
                if (! is_string($date) || self::date($date) < self::date($today)) {
                    throw new LogicException('Required trainer dates must not precede captured today.');
                }
                $from = $from === null ? $date : min($from, $date);
                $through = $through === null ? $date : max($through, $date);
            }
        }
        if (self::date($from)->diff(self::date($through))->days > 59) {
            throw new LogicException('Missing trainer coverage exceeds the finite generation window.');
        }

        $snapshot = $this->snapshotLocked(array_keys($requiredDates), $from, $through, 6000);
        foreach ($requiredDates as $id => $dates) {
            $employee = $snapshot[$id] ?? throw new LogicException('Missing Employee referenced by retained group membership.');
            if (! $employee['active'] || ! $employee['classAttendance']) {
                throw new BusinessException(ApiResponse::text('employees.trainer_not_eligible'), 409, 'TRAINER_NOT_ELIGIBLE');
            }
            foreach (array_unique($dates) as $date) {
                if (! self::covers($employee['intervals'], $date)) {
                    throw new BusinessException(ApiResponse::text('employees.trainer_contract_not_covered'), 409, 'TRAINER_CONTRACT_NOT_COVERED');
                }
            }
        }

        return $snapshot;
    }

    /** Merge overlapping or consecutive inclusive contract intervals in memory. */
    public static function merge(array $intervals): array
    {
        foreach ($intervals as $interval) {
            $start = self::date($interval['from']);
            if ($interval['through'] !== null && self::date($interval['through']) < $start) {
                throw new LogicException('Invalid retained contract interval.');
            }
        }
        usort($intervals, static fn (array $a, array $b): int => $a['from'] <=> $b['from']);
        $merged = [];
        foreach ($intervals as $interval) {
            if ($merged === []) {
                $merged[] = $interval;

                continue;
            }
            $index = array_key_last($merged);
            $end = $merged[$index]['through'];
            if ($end === null) {
                continue;
            }
            $consecutive = $end === '9999-12-31' ? $end : self::date($end)->modify('+1 day')->format('Y-m-d');
            if ($interval['from'] <= $consecutive) {
                $merged[$index]['through'] = $interval['through'] === null ? null : max($end, $interval['through']);
            } else {
                $merged[] = $interval;
            }
        }

        return $merged;
    }

    public static function covers(array $merged, string $date): bool
    {
        self::date($date);
        foreach ($merged as $interval) {
            if ($date < $interval['from']) {
                return false;
            }
            if ($interval['through'] === null || $date <= $interval['through']) {
                return true;
            }
        }

        return false;
    }

    private static function date(string $value): DateTimeImmutable
    {
        if (preg_match('/\A[1-9][0-9]{3}-[0-9]{2}-[0-9]{2}\z/', $value) !== 1) {
            throw new LogicException('Invalid canonical contract date.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new LogicException('Invalid canonical contract date.');
        }

        return $date;
    }
}

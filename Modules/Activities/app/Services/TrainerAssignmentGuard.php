<?php

namespace Modules\Activities\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\GroupCalendar;
use Modules\Employees\Services\TrainerEligibility;
use Modules\Identity\Services\ActivitiesGroupsActivation;

final readonly class TrainerAssignmentGuard
{
    public function __construct(
        private ActivitiesGroupsActivation $activation,
        private TrainerEligibility $eligibility,
    ) {}

    // Caller holds the same Manager and Employee locks as group writes.
    // Current scoped reads occur behind that common mutex. No group write,
    // secondary authorization, independent transaction or pay projection.
    public function assertEmployeeDeletionLocked(int $employeeId): void
    {
        if (! $this->activation->schemaForDependencies()) {
            return;
        }
        foreach (['activity_group_trainers', 'activity_class_trainers'] as $table) {
            if (DB::table($table)->useWritePdo()->where('employee_id', $employeeId)
                ->orderBy('id')->sharedLock()->first(['id']) !== null) {
                throw new BusinessException(ApiResponse::text('employees.trainer_referenced'), 409, 'EMPLOYEE_REFERENCED');
            }
        }
    }

    public function assertEmployeeStopLocked(int $employeeId): void
    {
        if (! $this->activation->schemaForDependencies()) {
            return;
        }
        $clock = GroupCalendar::capture();
        if ($this->hasAssignment($employeeId, $clock, [['from' => $clock->today(), 'through' => null]])) {
            $this->conflict();
        }
    }

    /** Snapshot coverage before any tentative contract mutation. */
    public function captureCoverageLocked(int $employeeId): ?array
    {
        if (! $this->activation->schemaForDependencies()) {
            return null;
        }
        $clock = GroupCalendar::capture();
        if (! $this->hasAssignment($employeeId, $clock, [['from' => $clock->today(), 'through' => null]])) {
            return null;
        }

        return [
            'clock' => $clock,
            'intervals' => $this->intervals($employeeId, $clock),
        ];
    }

    /** Compare final coverage, including atomic predecessor replacement. */
    public function assertCoverageRetainedLocked(int $employeeId, ?array $before): void
    {
        if ($before === null) {
            return;
        }
        $clock = $before['clock'];
        $lost = self::lostCoverage($before['intervals'], $this->intervals($employeeId, $clock), $clock->today());
        if ($lost !== [] && $this->hasAssignment($employeeId, $clock, $lost)) {
            $this->conflict();
        }
    }

    private function intervals(int $employeeId, GroupCalendar $clock): array
    {
        $snapshot = $this->eligibility->snapshotLocked([$employeeId], $clock->today());

        return $snapshot[$employeeId]['intervals'] ?? throw new LogicException('Trainer Employee lock missing.');
    }

    /**
     * Previously covered dates minus final covered dates, clipped to today.
     * Inclusive intervals; null end represents open coverage. No day-by-day
     * iteration, and no new error for an unchanged pre-existing gap.
     */
    public static function lostCoverage(array $before, array $after, string $today): array
    {
        $after = TrainerEligibility::merge($after);
        $result = [];
        foreach (TrainerEligibility::merge($before) as $old) {
            $cursor = max($old['from'], $today);
            $end = $old['through'] ?? '9999-12-31';
            foreach ($after as $new) {
                if ($cursor === null || $cursor > $end || $new['from'] > $end) {
                    break;
                }
                $newEnd = $new['through'] ?? '9999-12-31';
                if ($newEnd < $cursor) {
                    continue;
                }
                if ($new['from'] > $cursor) {
                    $result[] = ['from' => $cursor, 'through' => GroupCalendar::addDays($new['from'], -1)];
                }
                $cursor = $newEnd >= $end ? null : GroupCalendar::addDays($newEnd, 1);
            }
            if ($cursor !== null && $cursor <= $end) {
                $result[] = ['from' => $cursor, 'through' => $end === '9999-12-31' && $old['through'] === null ? null : $end];
            }
        }

        return $result;
    }

    private function hasAssignment(int $employeeId, GroupCalendar $clock, array $ranges): bool
    {
        $db = DB::connection();
        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone(config('app.business_timezone'));
        // Protect actual assigned facts, including in-progress same-day
        // classes. Do not depend on current template or active group flags.
        $actual = $db->table('activity_class_trainers as t')->useWritePdo()
            ->join('activity_classes as c', 'c.id', '=', 't.class_id')->where('t.employee_id', $employeeId)
            ->where('c.ends_at', '>', $clock->nowUtc()->format('Y-m-d H:i:s.u'))
            ->orderBy('c.id')->sharedLock()->get(['c.starts_at']);
        foreach ($actual as $row) {
            $date = (new DateTimeImmutable($row->starts_at, $utc))->setTimezone($zone)->format('Y-m-d');
            if (TrainerEligibility::covers($ranges, $date)) {
                return true;
            }
        }

        // Group membership and slot intervals intersect operating dates.
        // Inspect even disabled groups and beyond the generation horizon.
        $today = $clock->today();
        $rows = $db->table('activity_group_trainers as t')->useWritePdo()
            ->join('activity_groups as g', 'g.id', '=', 't.group_id')
            ->join('activity_group_schedules as s', 's.group_id', '=', 'g.id')
            ->where('t.employee_id', $employeeId)
            ->where(fn ($q) => $q->whereNull('g.end_date')->orWhere('g.end_date', '>=', $today))
            ->where(fn ($q) => $q->whereNull('t.effective_to')->orWhere('t.effective_to', '>', $today))
            ->where(fn ($q) => $q->whereNull('s.effective_to')->orWhere('s.effective_to', '>', $today))
            ->where(fn ($q) => $q->whereNull('s.effective_to')->orWhereColumn('t.effective_from', '<', 's.effective_to'))
            ->where(fn ($q) => $q->whereNull('t.effective_to')->orWhereColumn('s.effective_from', '<', 't.effective_to'))
            ->orderBy('g.id')->orderBy('s.id')->orderBy('t.id')->sharedLock()->get([
                'g.id as group_id', 'g.start_date', 'g.end_date',
                't.effective_from as trainer_from', 't.effective_to as trainer_to',
                's.slot_key', 's.day_of_week', 's.end_time', 's.effective_from as slot_from', 's.effective_to as slot_to',
            ]);
        if ($rows->isEmpty()) {
            return false;
        }

        // Include earlier versions within the original Sunday week even
        // when that version did not assign this Employee. The earliest
        // applicable version owns the key, so a split week is never counted
        // twice. Read the required version rows in bounded group batches.
        $versions = [];
        $groupIds = $rows->pluck('group_id')->unique()->values()->all();
        $week = GroupCalendar::occurrenceWeek($today);
        foreach (array_chunk($groupIds, 500) as $ids) {
            $slots = $db->table('activity_group_schedules')->useWritePdo()->whereIn('group_id', $ids)
                ->where(fn ($q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $week))
                ->orderBy('group_id')->orderBy('id')->sharedLock()->get(['group_id', 'slot_key', 'day_of_week', 'effective_from', 'effective_to']);
            foreach ($slots as $slot) {
                $versions[$slot->group_id][$slot->slot_key][] = $slot;
            }
        }
        foreach ($rows as $row) {
            $from = max($today, $row->start_date, $row->trainer_from, $row->slot_from);
            $through = min(
                $row->end_date ?? '9999-12-31',
                $row->trainer_to === null ? '9999-12-31' : GroupCalendar::addDays($row->trainer_to, -1),
                $row->slot_to === null ? '9999-12-31' : GroupCalendar::addDays($row->slot_to, -1),
            );
            foreach ($ranges as $range) {
                $lower = max($from, $range['from']);
                $upper = min($through, $range['through'] ?? '9999-12-31');
                $date = GroupCalendar::firstWeekday($lower, $upper, (int) $row->day_of_week);
                if ($date === null) {
                    continue;
                }
                // A suppressed first split week or elapsed occurrence today
                // can only affect the first matching weekday in this version.
                if (($date === $today && ! $clock->isFuture($clock->resolve($date, substr($row->end_time, 0, 5))))
                    || ! $this->ownsWeek($row, $date, $versions[$row->group_id][$row->slot_key] ?? [])) {
                    $date = $date > '9999-12-24' ? null : GroupCalendar::firstWeekday(GroupCalendar::addDays($date, 7), $upper, (int) $row->day_of_week);
                }
                if ($date !== null && $this->ownsWeek($row, $date, $versions[$row->group_id][$row->slot_key] ?? [])) {
                    return true;
                }
            }
        }

        return false;
    }

    private function ownsWeek(object $row, string $date, array $versions): bool
    {
        $week = GroupCalendar::occurrenceWeek($date);
        foreach ($versions as $version) {
            $other = GroupCalendar::firstWeekday($week, $row->end_date, (int) $version->day_of_week);
            if ($other !== null && $other < $date && GroupCalendar::occurrenceWeek($other) === $week
                && GroupCalendar::operatingOn($other, $row->start_date, $row->end_date)
                && GroupCalendar::effectiveOn($other, $version->effective_from, $version->effective_to)) {
                return false;
            }
        }

        return true;
    }

    private function conflict(): never
    {
        throw new BusinessException(ApiResponse::text('employees.trainer_has_future_assignments'), 409, 'TRAINER_HAS_FUTURE_ASSIGNMENTS');
    }
}

<?php

namespace Modules\Activities\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Enums\ClassStatus;
use Modules\Activities\Support\GroupCalendar;

final class ScheduleConflictService
{
    /**
     * Pure local recurrence overlap. Both windows have inclusive date bounds,
     * exclusive wall-time ends and a common business timezone.
     * Never enumerate an unbounded number of dates.
     */
    public static function recurringOverlap(array $a, array $b, ?GroupCalendar $clock = null): bool
    {
        if ($a['dayOfWeek'] !== $b['dayOfWeek'] || $a['startTime'] >= $b['endTime'] || $b['startTime'] >= $a['endTime']) {
            return false;
        }
        $from = max($a['from'], $b['from']);
        $through = self::minimum($a['through'], $b['through']);

        $first = GroupCalendar::firstWeekday($from, $through, $a['dayOfWeek']);
        if ($first === null) {
            return false;
        }
        if ($clock !== null && $first === $clock->today()
            && ! $clock->isFuture($clock->resolve($first, min($a['endTime'], $b['endTime'])))) {
            // Today's overlapping interval has ended. Only a later matching
            // weekday can create a prospective recurring conflict.
            return $first !== '9999-12-31'
                && GroupCalendar::firstWeekday(GroupCalendar::addDays($first, 1), $through, $a['dayOfWeek']) !== null;
        }

        return true;
    }

    /**
     * Use final candidate version rows (including retained versions).
     * All relevant parent/group/Employee locks and global Manager mutex are
     * caller-owned. Shared locking reads of other groups occur only behind
     * that same mutex; no independent writer or new outer transaction here.
     */
    public function assertRecurringLocked(?int $groupId, string $start, ?string $end, array $slots, array $trainers, GroupCalendar $clock): void
    {
        $this->requireTransaction();
        $from = max($start, $clock->today());
        if ($end !== null && $end < $from) {
            return;
        }
        $groupWindows = [];
        $byTrainer = [];
        foreach ($slots as $slot) {
            $window = self::window($slot, $from, $end);
            if ($window === null) {
                continue;
            }
            foreach ($groupWindows as $previous) {
                if (self::recurringOverlap($previous, $window, $clock)) {
                    self::conflict(false);
                }
            }
            $groupWindows[] = $window;
            foreach ($trainers as $trainer) {
                $assigned = self::window($trainer, $window['from'], $window['through']);
                if ($assigned !== null) {
                    $byTrainer[$trainer['employeeId']][$window['dayOfWeek']][] = array_replace($window, $assigned);
                }
            }
        }
        if ($byTrainer === []) {
            return;
        }

        // Scope via reverse Employee membership index and actual period
        // intersections, not group/activity is_active or a 60-day cutoff.
        $ids = array_keys($byTrainer);
        sort($ids, SORT_NUMERIC);
        foreach (array_chunk($ids, 500) as $chunk) {
            $query = DB::table('activity_group_trainers as t')->useWritePdo()
                ->join('activity_groups as g', 'g.id', '=', 't.group_id')
                ->join('activity_group_schedules as s', 's.group_id', '=', 'g.id')
                ->whereIn('t.employee_id', $chunk)
                ->where(fn ($q) => $q->whereNull('g.end_date')->orWhere('g.end_date', '>=', $from))
                ->where(fn ($q) => $q->whereNull('t.effective_to')->orWhere('t.effective_to', '>', $from))
                ->where(fn ($q) => $q->whereNull('s.effective_to')->orWhere('s.effective_to', '>', $from))
                ->where(fn ($q) => $q->whereNull('t.effective_to')->orWhereColumn('s.effective_from', '<', 't.effective_to'))
                ->where(fn ($q) => $q->whereNull('s.effective_to')->orWhereColumn('t.effective_from', '<', 's.effective_to'));
            if ($groupId !== null) {
                $query->where('g.id', '!=', $groupId);
            }
            if ($end !== null) {
                $query->where('g.start_date', '<=', $end)->where('t.effective_from', '<=', $end)->where('s.effective_from', '<=', $end);
            }
            $rows = $query->orderBy('g.id')->orderBy('s.id')->orderBy('t.id')->sharedLock()->get([
                't.employee_id', 't.effective_from as trainer_from', 't.effective_to as trainer_to',
                'g.start_date', 'g.end_date', 's.day_of_week', 's.start_time', 's.end_time',
                's.effective_from as slot_from', 's.effective_to as slot_to',
            ]);
            foreach ($rows as $row) {
                $windows = $byTrainer[(int) $row->employee_id][(int) $row->day_of_week] ?? [];
                if ($windows === []) {
                    continue;
                }
                $other = self::window([
                    'dayOfWeek' => (int) $row->day_of_week,
                    'startTime' => substr($row->start_time, 0, 5),
                    'endTime' => substr($row->end_time, 0, 5),
                    'effectiveFrom' => $row->slot_from,
                    'effectiveTo' => $row->slot_to,
                ], max($from, $row->start_date), self::minimum($end, $row->end_date));
                if ($other === null) {
                    continue;
                }
                $assigned = self::window(['effectiveFrom' => $row->trainer_from, 'effectiveTo' => $row->trainer_to], $other['from'], $other['through']);
                if ($assigned === null) {
                    continue;
                }
                $other = array_replace($other, $assigned);
                foreach ($windows as $candidate) {
                    if (self::recurringOverlap($candidate, $other, $clock)) {
                        self::conflict(true);
                    }
                }
            }
        }
    }

    /**
     * UTC class candidates: startsAt/endsAt DateTimeImmutable + trainerIds.
     * Exclude ONLY class IDs already proved replaceable by the owning
     * reconciliation (never a whole group, cancelled/protected history, or
     * another group's class). Check retained actual rows independently of
     * weekly templates, including exceptional times and disabled groups.
     */
    public function assertActualLocked(?int $groupId, array $candidates, array $replacedClassIds, GroupCalendar $clock): void
    {
        $this->requireTransaction();
        if ($candidates === []) {
            return;
        }
        if (count($candidates) > 1000 || count($replacedClassIds) > 1000) {
            throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
        }
        $utc = new DateTimeZone('UTC');
        $intervals = [];
        $byTrainer = [];
        foreach ($candidates as $candidate) {
            if (! $candidate['startsAt'] instanceof DateTimeImmutable || ! $candidate['endsAt'] instanceof DateTimeImmutable || $candidate['endsAt'] <= $candidate['startsAt']) {
                throw new LogicException('Invalid UTC candidate class interval.');
            }
            $clock->requireFutureMove($candidate['startsAt']);
            $interval = [
                'start' => $candidate['startsAt']->setTimezone($utc)->format('Y-m-d H:i:s'),
                'end' => $candidate['endsAt']->setTimezone($utc)->format('Y-m-d H:i:s'),
            ];
            $intervals[] = $interval;
            foreach ($candidate['trainerIds'] as $id) {
                $byTrainer[$id][] = $interval;
            }
        }
        usort($intervals, static fn (array $a, array $b): int => $a['start'] <=> $b['start']);
        $previousEnd = null;
        foreach ($intervals as $interval) {
            if ($previousEnd !== null && $interval['start'] < $previousEnd) {
                self::conflict(false);
            }
            $previousEnd = $interval['end'];
        }
        $first = $intervals[0]['start'];
        $last = $intervals[array_key_last($intervals)]['end'];

        // Validate exclusions against the owning group. The caller also
        // proves pristine/unstarted status and preserved-reference safety.
        if ($replacedClassIds !== []) {
            if ($groupId === null || DB::table('activity_classes')->useWritePdo()->where('group_id', $groupId)
                ->whereIn('id', $replacedClassIds)->where('status', ClassStatus::SCHEDULED->value)
                ->where('is_exceptional', false)->where('starts_at', '>', $clock->nowUtc()->format('Y-m-d H:i:s.u'))
                ->orderBy('id')->sharedLock()->pluck('id')->count() !== count(array_unique($replacedClassIds))) {
                throw new LogicException('Invalid class replacement exclusion scope.');
            }
        }

        $scope = static function ($query) use ($first, $last, $replacedClassIds) {
            $query->where('c.status', '!=', ClassStatus::CANCELLED->value)
                ->where('c.starts_at', '<', $last)->where('c.ends_at', '>', $first);
            if ($replacedClassIds !== []) {
                $query->whereNotIn('c.id', $replacedClassIds);
            }

            return $query;
        };
        if ($groupId !== null) {
            $rows = $scope(DB::table('activity_classes as c')->useWritePdo()->where('c.group_id', $groupId))
                ->orderBy('c.id')->sharedLock()->get(['c.starts_at', 'c.ends_at']);
            foreach ($rows as $row) {
                $this->assertNoActualOverlap($intervals, $row->starts_at, $row->ends_at, false);
            }
        }
        $ids = array_keys($byTrainer);
        sort($ids, SORT_NUMERIC);
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $scope(DB::table('activity_class_trainers as t')->useWritePdo()
                ->join('activity_classes as c', 'c.id', '=', 't.class_id')->whereIn('t.employee_id', $chunk))
                ->orderBy('c.id')->orderBy('t.id')->sharedLock()->get(['t.employee_id', 'c.starts_at', 'c.ends_at']);
            foreach ($rows as $row) {
                $this->assertNoActualOverlap($byTrainer[(int) $row->employee_id], $row->starts_at, $row->ends_at, true);
            }
        }
    }

    private function assertNoActualOverlap(array $candidates, string $start, string $end, bool $trainer): void
    {
        foreach ($candidates as $candidate) {
            if ($candidate['start'] < $end && $start < $candidate['end']) {
                self::conflict($trainer);
            }
        }
    }

    private static function window(array $row, string $from, ?string $through): ?array
    {
        $from = max($from, $row['effectiveFrom']);
        $end = $row['effectiveTo'] === null ? null : GroupCalendar::addDays($row['effectiveTo'], -1);
        $through = self::minimum($through, $end);
        if ($through !== null && $through < $from) {
            return null;
        }

        return array_intersect_key($row, array_flip(['dayOfWeek', 'startTime', 'endTime'])) + ['from' => $from, 'through' => $through];
    }

    private static function minimum(?string $a, ?string $b): ?string
    {
        return $a === null ? $b : ($b === null ? $a : min($a, $b));
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Schedule conflicts require the owning outer transaction.');
        }
    }

    private static function conflict(bool $trainer): never
    {
        throw new BusinessException(
            ApiResponse::text($trainer ? 'activities.trainer_schedule_conflict' : 'activities.group_schedule_conflict'),
            409,
            $trainer ? 'TRAINER_SCHEDULE_CONFLICT' : 'GROUP_SCHEDULE_CONFLICT',
        );
    }
}

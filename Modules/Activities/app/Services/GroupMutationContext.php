<?php

namespace Modules\Activities\Services;

use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\GroupCalendar;

final class GroupMutationContext
{
    /**
     * Called after the Manager mutex, live authority/session and readiness.
     * Discover the parent and affected employees, lock in the approved
     * order, then read the current effective versions. Recheck class links
     * under the same locks in the owning Action.
     */
    public function lock(int $groupId, array $newTrainerIds = []): array
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Group context requires the owning outer transaction.');
        }
        $db = DB::connection();
        $target = $db->table('activity_groups')->useWritePdo()->where('id', $groupId)->first(['activity_id']);
        abort_if($target === null, 404);
        $parent = $db->table('activities')->useWritePdo()->where('id', $target->activity_id)->lockForUpdate()->first(['id']);
        $group = $db->table('activity_groups')->useWritePdo()->where('id', $groupId)->lockForUpdate()->first();
        abort_if($group === null, 404);
        if ($parent === null || (int) $group->activity_id !== (int) $parent->id) {
            throw new LogicException('Group parent changed during discovery.');
        }

        $members = $db->table('activity_group_trainers')->useWritePdo()->where('group_id', $groupId)->distinct()->pluck('employee_id');
        $assigned = $db->table('activity_class_trainers as t')->useWritePdo()
            ->join('activity_classes as c', 'c.id', '=', 't.class_id')->where('c.group_id', $groupId)
            ->distinct()->pluck('t.employee_id');
        $ids = array_values(array_unique(array_map('intval', [...$members->all(), ...$assigned->all(), ...$newTrainerIds])));
        sort($ids, SORT_NUMERIC);
        $locked = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $rows = $db->table('employees')->useWritePdo()->whereIn('id', $chunk)->orderBy('id')->lockForUpdate()->pluck('id');
            array_push($locked, ...$rows->map(static fn ($id): int => (int) $id)->all());
        }

        $trainers = $db->table('activity_group_trainers')->useWritePdo()->where('group_id', $groupId)
            ->orderBy('id')->lockForUpdate()->get()->map(static fn ($row): array => [
                'id' => (int) $row->id, 'employeeId' => (int) $row->employee_id,
                'effectiveFrom' => $row->effective_from, 'effectiveTo' => $row->effective_to,
            ])->all();
        $slots = $db->table('activity_group_schedules')->useWritePdo()->where('group_id', $groupId)
            ->orderBy('id')->lockForUpdate()->get()->map(static fn ($row): array => [
                'id' => (int) $row->id, 'slotKey' => $row->slot_key, 'dayOfWeek' => (int) $row->day_of_week,
                'startTime' => substr($row->start_time, 0, 5), 'endTime' => substr($row->end_time, 0, 5),
                'effectiveFrom' => $row->effective_from, 'effectiveTo' => $row->effective_to,
            ])->all();
        foreach ($trainers as $trainer) {
            if (! in_array($trainer['employeeId'], $locked, true)) {
                throw new LogicException('Group membership was not covered by Employee locks.');
            }
        }

        return ['group' => $group, 'slots' => $slots, 'trainers' => $trainers, 'employeeIds' => $locked];
    }

    /** Expected operation matters even without materialized classes. */
    public function hasElapsedOccurrence(GroupCalendar $clock, string $start, ?string $end, array $slots): bool
    {
        foreach ($slots as $slot) {
            $from = max($start, $slot['effectiveFrom']);
            $through = $end === null ? $clock->today() : min($end, $clock->today());
            if ($slot['effectiveTo'] !== null) {
                $through = min($through, GroupCalendar::addDays($slot['effectiveTo'], -1));
            }
            $date = GroupCalendar::firstWeekday($from, $through, $slot['dayOfWeek']);
            if ($date !== null && ! $clock->isFuture($clock->resolve($date, $slot['startTime']))) {
                return true;
            }
        }

        return false;
    }
}

<?php

namespace Modules\Activities\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\ClassCalendarBudget as Budget;
use Modules\Activities\Support\ClassCalendarIdentity;
use Modules\Activities\Support\GroupCalendar;

final readonly class ClassCalendarProjection
{
    public function __construct(
        private ClassGenerationService $generation,
        private ClassOccurrenceLookup $occurrences,
    ) {}

    /**
     * Compact missing references, shared group labels and trainer date cache.
     * The caller owns the primary read-only snapshot. No writes, owner locks,
     * contract eligibility, current-active filters or per-group queries.
     */
    public function project(array $criteria, GroupCalendar $clock, int $actualCount): array
    {
        if (DB::transactionLevel() !== 1 || $criteria['status'] !== null || $criteria['isMaterialized'] === true) {
            throw new LogicException('Invalid expected calendar projection context.');
        }
        Budget::check($actualCount, Budget::REFERENCES);
        $from = $criteria['dateFrom'];
        $to = $criteria['dateTo'];
        $bounds = GroupCalendar::originalWeekBounds($from, $to);
        $weeks = [];
        $week = $bounds['from'];
        $lastWeek = GroupCalendar::occurrenceWeek($to);
        while (true) {
            $weeks[] = $week;
            Budget::check(count($weeks), 6);
            if ($week === $lastWeek) {
                break;
            }
            $week = GroupCalendar::addDays($week, 7);
        }

        $groups = $this->groups($criteria, $bounds);
        if ($groups === []) {
            return ['references' => [], 'groups' => [], 'trainers' => []];
        }
        $slots = $this->slots(array_keys($groups), $bounds, count($weeks));
        $members = $this->members(array_keys($groups), $from, $to);
        $candidates = [];

        // Select ownership in the entire original week before applying the
        // display date. Keep only identity and nominal facts, no model/link
        // hydration. The version count times week count was preflighted.
        foreach ($slots as $groupId => $bySlot) {
            $group = $groups[$groupId];
            foreach ($bySlot as $slotKey => $versions) {
                foreach ($weeks as $week) {
                    $nominal = $this->generation->nominalSlot($group->start_date, $group->end_date, $week, $versions);
                    if ($nominal === null || $nominal['date'] < $from || $nominal['date'] > $to) {
                        continue;
                    }
                    Budget::check(count($candidates) + 1, Budget::IDENTITIES);
                    $candidate = [
                        'groupId' => $groupId, 'slotKey' => $slotKey, 'occurrenceWeek' => $week,
                        'date' => $nominal['date'], 'startTime' => $nominal['startTime'], 'endTime' => $nominal['endTime'],
                    ];
                    $key = ClassOccurrenceLookup::key($candidate);
                    if (isset($candidates[$key])) {
                        throw new LogicException('Duplicate nominal calendar identity.');
                    }
                    $candidates[$key] = $candidate;
                }
            }
        }
        unset($slots);

        // The existence lookup deliberately has no actual date, trainer or
        // status predicate. Even a moved or cancelled stored fact wins.
        foreach ($this->occurrences->find($candidates) as $key => $id) {
            unset($candidates[$key]);
        }

        $references = [];
        $trainers = [];
        $checks = 0;
        $trainerRefs = 0;
        foreach ($candidates as $candidate) {
            $groupId = $candidate['groupId'];
            $date = $candidate['date'];
            if (! isset($trainers[$groupId][$date])) {
                $versions = $members[$groupId] ?? [];
                $checks += count($versions);
                Budget::check($checks, Budget::MEMBERSHIP_CHECKS);
                $trainers[$groupId][$date] = $this->effectiveTrainers($versions, $date);
            }
            $ids = $trainers[$groupId][$date];
            $trainerRefs += count($ids);
            Budget::check($trainerRefs, Budget::TRAINER_REFERENCES);
            if ($criteria['trainerId'] !== null && ! in_array($criteria['trainerId'], $ids, true)) {
                continue;
            }

            $interval = $clock->interval($date, $candidate['startTime'], $candidate['endTime']);
            Budget::check($actualCount + count($references) + 1, Budget::REFERENCES);
            $references[] = [
                'id' => null, 'groupId' => $groupId, 'date' => $date,
                'startsAt' => $interval['startsAt']->format('Y-m-d H:i:s'),
                'endsAt' => $interval['endsAt']->format('Y-m-d H:i:s'),
                'slotKey' => $candidate['slotKey'], 'occurrenceWeek' => $candidate['occurrenceWeek'],
            ];
        }

        return ['references' => $references, 'groups' => $groups, 'trainers' => $trainers];
    }

    private function groups(array $criteria, array $bounds): array
    {
        $db = DB::connection();
        $query = $db->table('activity_groups as g')->useWritePdo()
            ->join('activities as a', 'a.id', '=', 'g.activity_id')
            ->where('g.start_date', '<=', $criteria['dateTo'])
            ->where(fn (Builder $q) => $q->whereNull('g.end_date')->orWhere('g.end_date', '>=', $criteria['dateFrom']))
            ->whereExists(function (Builder $q) use ($bounds): void {
                $q->selectRaw('1')->from('activity_group_schedules as s')->whereColumn('s.group_id', 'g.id');
                $this->versionScope($q, 's', $bounds['from'], $bounds['to']);
            });
        if ($criteria['activityId'] !== null) {
            $query->where('g.activity_id', $criteria['activityId']);
        }
        if ($criteria['groupId'] !== null) {
            $query->where('g.id', $criteria['groupId']);
        }
        if ($criteria['trainerId'] !== null) {
            // Necessary only: the final predicate uses nominal-date
            // memberships and never narrows the schedule version selection.
            $query->whereExists(function (Builder $q) use ($criteria): void {
                $q->selectRaw('1')->from('activity_group_trainers as t')->whereColumn('t.group_id', 'g.id')
                    ->where('t.employee_id', $criteria['trainerId']);
                $this->versionScope($q, 't', $criteria['dateFrom'], $criteria['dateTo']);
            });
        }
        $rows = $query->orderBy('g.id')->limit(Budget::GROUPS + 1)
            ->get(['g.id', 'g.activity_id', 'g.name as group_name', 'a.name as activity_name', 'g.start_date', 'g.end_date']);
        Budget::check($rows->count(), Budget::GROUPS);
        $groups = [];
        foreach ($rows as $row) {
            $groups[ClassCalendarIdentity::positiveId($row->id)] = $row;
        }

        return $groups;
    }

    private function slots(array $groupIds, array $bounds, int $weekCount): array
    {
        $query = DB::connection()->table('activity_group_schedules as s')->useWritePdo()
            ->join('activity_groups as g', 'g.id', '=', 's.group_id')->whereIn('s.group_id', $groupIds);
        $this->versionScope($query, 's', $bounds['from'], $bounds['to']);
        $rows = $query->orderBy('s.group_id')->orderBy('s.slot_key')->orderBy('s.effective_from')
            ->limit(Budget::SCHEDULES + 1)
            ->get(['s.id', 's.group_id', 's.slot_key', 's.day_of_week', 's.start_time', 's.end_time', 's.effective_from', 's.effective_to']);
        Budget::check($rows->count(), Budget::SCHEDULES);
        Budget::check($rows->count() * $weekCount, Budget::VERSION_WEEK_VISITS);
        $slots = [];
        foreach ($rows as $row) {
            $groupId = ClassCalendarIdentity::positiveId($row->group_id);
            $slots[$groupId][$row->slot_key][] = [
                'id' => ClassCalendarIdentity::positiveId($row->id),
                'slotKey' => $row->slot_key, 'dayOfWeek' => (int) $row->day_of_week,
                'startTime' => substr($row->start_time, 0, 5), 'endTime' => substr($row->end_time, 0, 5),
                'effectiveFrom' => $row->effective_from, 'effectiveTo' => $row->effective_to,
            ];
        }

        return $slots;
    }

    private function members(array $groupIds, string $from, string $to): array
    {
        $query = DB::connection()->table('activity_group_trainers as t')->useWritePdo()
            ->join('activity_groups as g', 'g.id', '=', 't.group_id')->whereIn('t.group_id', $groupIds);
        $this->versionScope($query, 't', $from, $to);
        $rows = $query->orderBy('t.group_id')->orderBy('t.employee_id')->orderBy('t.effective_from')
            ->limit(Budget::MEMBERSHIPS + 1)
            ->get(['t.group_id', 't.employee_id', 't.effective_from', 't.effective_to']);
        Budget::check($rows->count(), Budget::MEMBERSHIPS);
        $members = [];
        foreach ($rows as $row) {
            $members[ClassCalendarIdentity::positiveId($row->group_id)][] = $row;
        }

        return $members;
    }

    private function versionScope(Builder $query, string $alias, string $from, string $to): void
    {
        $query->where($alias.'.effective_from', '<=', $to)
            ->where(fn (Builder $q) => $q->whereNull($alias.'.effective_to')->orWhere($alias.'.effective_to', '>', $from))
            ->where(fn (Builder $q) => $q->whereNull('g.end_date')->orWhereColumn($alias.'.effective_from', '<=', 'g.end_date'))
            ->where(fn (Builder $q) => $q->whereNull($alias.'.effective_to')->orWhereColumn($alias.'.effective_to', '>', 'g.start_date'));
    }

    private function effectiveTrainers(array $versions, string $date): array
    {
        $ids = [];
        foreach ($versions as $version) {
            if (GroupCalendar::effectiveOn($date, $version->effective_from, $version->effective_to)) {
                $id = ClassCalendarIdentity::positiveId($version->employee_id);
                if (isset($ids[$id])) {
                    throw new LogicException('Overlapping effective trainer membership.');
                }
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || count($ids) > 10) {
            throw new LogicException('Invalid effective trainer configuration.');
        }
        sort($ids, SORT_NUMERIC);

        return $ids;
    }
}

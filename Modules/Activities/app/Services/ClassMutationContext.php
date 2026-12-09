<?php

namespace Modules\Activities\Services;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Support\ClassCalendarIdentity;
use Modules\Activities\Support\GroupCalendar;
use Modules\Employees\Services\TrainerEligibility;

final readonly class ClassMutationContext
{
    private const MAX_SCHEDULES = 1000;

    private const MAX_MEMBERSHIPS = 500;

    private const MAX_EMPLOYEES = 500;

    private const MAX_KEYS = 1000;

    private const MAX_VISITS = 10000;

    private const MAX_CHECKS = 35000;

    private const MAX_LINKS = 10000;

    public function __construct(
        private ClassOccurrenceLookup $occurrences,
        private ClassGenerationService $generation,
        private TrainerEligibility $eligibility,
    ) {}

    /**
     * First owner locks only. The caller must already own the outer
     * ActivityMutation transaction, Manager, live staff and readiness locks.
     * Never reuse the F02 all-history edit/delete context for F03 insertion.
     */
    public function lockOwner(int $groupId): object
    {
        $this->requireTransaction();
        if ($groupId < 1) {
            throw new LogicException('Invalid class mutation group identity.');
        }
        $db = DB::connection();
        $target = $db->table('activity_groups')->useWritePdo()->where('id', $groupId)->first(['activity_id']);
        abort_if($target === null, 404);

        $parent = $db->table('activities')->useWritePdo()->where('id', $target->activity_id)
            ->lockForUpdate()->first(['id']);
        $group = $db->table('activity_groups')->useWritePdo()->where('id', $groupId)
            ->lockForUpdate()->first(['id', 'activity_id', 'start_date', 'end_date']);
        if ($parent === null || $group === null || (int) $group->activity_id !== (int) $parent->id
            || (int) $group->id !== $groupId) {
            $this->unavailable();
        }

        return $group;
    }

    /**
     * Single replay path, after lockOwner and before any Employee locks.
     * Never lock a missing identity here: a missing-key gap lock would
     * precede the Employee locks needed by the insertion path.
     *
     * A null result is discovery only, not authority to insert. The
     * missing path must recheck identity after later ordered owner locks.
     */
    public function replayLocked(object $group, array $identity): ?int
    {
        $this->requireTransaction();
        $key = ClassOccurrenceLookup::key($identity);
        if ($identity['groupId'] !== ClassCalendarIdentity::positiveId($group->id)) {
            throw new LogicException('Class replay identity belongs to a different owner.');
        }

        $discovered = $this->occurrences->find([$identity]);
        if ($discovered === []) {
            return null;
        }

        // Confirm the already-present record with a current locking read.
        // No nominal dates, eligibility, trainer links or actual details.
        $current = $this->occurrences->find([$identity], locked: true);
        if ($current !== $discovered || ! isset($current[$key])) {
            $this->unavailable();
        }

        return $current[$key];
    }

    /**
     * Prepare the single or one-group sync missing set. Call only after
     * lockOwner, inside ActivityMutation. No DML or conflict validation.
     * Single replay precedes all clock/eligibility/version work.
     *
     * @return array{replayedId: ?int, clock: ?GroupCalendar, window: ?array, existingCount: int, candidates: array}
     */
    public function prepareLocked(object $group, ?array $identity = null): array
    {
        $this->requireTransaction();
        $groupId = ClassCalendarIdentity::positiveId($group->id);
        if ($identity !== null) {
            $replayed = $this->replayLocked($group, $identity);
            if ($replayed !== null) {
                return ['replayedId' => $replayed, 'clock' => null, 'window' => null, 'existingCount' => 1, 'candidates' => []];
            }
        }

        // The preliminary capture bounds discovery only. All known owner
        // writers are serialized by the caller's Manager/parent/group locks.
        $preliminary = GroupCalendar::capture();
        $window = $preliminary->horizon($group->start_date, $group->end_date);
        $scope = $this->scope($window, $identity);
        $slots = $scope === null ? [] : $this->schedules($group, $scope, $identity, false);
        $nominal = $scope === null ? [] : $this->nominal($group, $scope, $slots);
        $future = $this->future($preliminary, $nominal);
        $identities = $this->identities($groupId, $future);
        $existing = $this->occurrences->find($identities);
        $missing = array_diff_key($future, $this->localExisting($existing, $identities));

        $members = $missing === [] ? [] : $this->memberships($groupId, $scope, false);
        $byDate = $this->trainersByDate($missing, $members);
        $employeeIds = [];
        foreach ($byDate as $ids) {
            foreach ($ids as $id) {
                $employeeIds[$id] = $id;
                $this->limit(count($employeeIds), self::MAX_EMPLOYEES);
            }
        }
        $this->lockEmployees($employeeIds);

        // A clock crossing local midnight can require new scope/owner locks.
        // Do not extend it out of order, or use stale preliminary eligibility.
        $clock = GroupCalendar::capture();
        if ($clock->today() !== $preliminary->today() || $clock->nowUtc() < $preliminary->nowUtc()
            || $clock->horizon($group->start_date, $group->end_date) !== $window) {
            $this->unavailable();
        }

        // Same-day elapsed identities can leave the future set while
        // waiting for locks; they never acquire new owners or contracts.
        $future = $this->future($clock, $future);
        $identities = $this->identities($groupId, $future);
        $existing = array_intersect_key($existing, $identities);
        $missing = array_diff_key($future, $this->localExisting($existing, $identities));
        $candidates = [];
        $required = [];
        $links = 0;
        foreach ($missing as $key => $nominal) {
            $ids = $byDate[$nominal['selected']['date']];
            if ($ids === [] || count($ids) > 10 || count(array_unique($ids)) !== count($ids)) {
                throw new LogicException('Invalid effective trainer configuration.');
            }
            $links += count($ids);
            $this->limit($links, self::MAX_LINKS);
            $candidate = $this->generation->candidateFromNominal($clock, $nominal['week'], $nominal['selected'], $ids);
            if (! $clock->isFuture($candidate['startsAt'])) {
                $this->unavailable();
            }
            $candidates[$key] = $candidate;
            foreach ($ids as $id) {
                $required[$id][$candidate['date']] = $candidate['date'];
            }
        }
        $this->eligibility->requireMissingDatesLocked($required, $clock->today());

        // Current reads, only after ordered Employee/finite contract locks.
        // Compare complete scoped facts, not just a count or first row.
        if ($byDate !== [] && $this->memberships($groupId, $scope, true) !== $members) {
            $this->unavailable();
        }
        if ($scope !== null && $this->schedules($group, $scope, $identity, true) !== $slots) {
            $this->unavailable();
        }
        $current = $this->occurrences->find($identities, locked: true);
        if ($current !== $existing) {
            $this->unavailable();
        }
        if ($identity !== null && $candidates === []) {
            throw new BusinessException(ApiResponse::text('activities.class_occurrence_unavailable'), 409, 'CLASS_OCCURRENCE_UNAVAILABLE');
        }

        return ['replayedId' => null, 'clock' => $clock, 'window' => $window, 'existingCount' => count($existing), 'candidates' => $candidates];
    }

    private function scope(?array $window, ?array $identity): ?array
    {
        if ($window === null) {
            return null;
        }
        $bounds = GroupCalendar::originalWeekBounds($window['from'], $window['to']);
        if ($identity !== null) {
            $week = $identity['occurrenceWeek'];
            if ($week < $bounds['from'] || $week > $bounds['to']) {
                return null;
            }
            $bounds = ['from' => $week, 'to' => GroupCalendar::addDays($week, 6)];
        }
        $weeks = [];
        for ($week = $bounds['from']; ; $week = GroupCalendar::addDays($week, 7)) {
            $weeks[] = $week;
            $this->limit(count($weeks), 10);
            if ($week === GroupCalendar::occurrenceWeek($bounds['to'])) {
                break;
            }
        }

        return ['bounds' => $bounds, 'weeks' => $weeks, 'from' => max($window['from'], $bounds['from']), 'to' => min($window['to'], $bounds['to'])];
    }

    private function schedules(object $group, array $scope, ?array $identity, bool $locked): array
    {
        $query = DB::connection()->table('activity_group_schedules')->useWritePdo()->where('group_id', $group->id);
        $this->versionScope($query, max($group->start_date, $scope['bounds']['from']), min($group->end_date ?? $scope['bounds']['to'], $scope['bounds']['to']));
        if ($identity !== null) {
            $query->where('slot_key', $identity['slotKey']);
        }
        if ($locked) {
            $query->lockForUpdate();
        }
        $rows = $query->orderBy('id')->limit(self::MAX_SCHEDULES + 1)
            ->get(['id', 'slot_key', 'day_of_week', 'start_time', 'end_time', 'effective_from', 'effective_to']);
        $this->limit($rows->count(), self::MAX_SCHEDULES);
        $this->limit($rows->count() * count($scope['weeks']), self::MAX_VISITS);

        return $rows->map(static fn ($row): array => [
            'id' => ClassCalendarIdentity::positiveId($row->id), 'slotKey' => $row->slot_key, 'dayOfWeek' => (int) $row->day_of_week,
            'startTime' => substr($row->start_time, 0, 5), 'endTime' => substr($row->end_time, 0, 5),
            'effectiveFrom' => $row->effective_from, 'effectiveTo' => $row->effective_to,
        ])->all();
    }

    private function memberships(int $groupId, array $scope, bool $locked): array
    {
        $query = DB::connection()->table('activity_group_trainers')->useWritePdo()->where('group_id', $groupId);
        $this->versionScope($query, $scope['from'], $scope['to']);
        if ($locked) {
            $query->lockForUpdate();
        }
        $rows = $query->orderBy('id')->limit(self::MAX_MEMBERSHIPS + 1)
            ->get(['id', 'employee_id', 'effective_from', 'effective_to']);
        $this->limit($rows->count(), self::MAX_MEMBERSHIPS);

        return $rows->map(static fn ($row): array => [
            'id' => ClassCalendarIdentity::positiveId($row->id), 'employeeId' => ClassCalendarIdentity::positiveId($row->employee_id),
            'effectiveFrom' => $row->effective_from, 'effectiveTo' => $row->effective_to,
        ])->all();
    }

    private function versionScope(Builder $query, string $from, string $to): void
    {
        $query->where('effective_from', '<=', $to)
            ->where(fn (Builder $q) => $q->whereNull('effective_to')->orWhere('effective_to', '>', $from));
    }

    private function nominal(object $group, array $scope, array $slots): array
    {
        $bySlot = [];
        foreach ($slots as $slot) {
            $bySlot[$slot['slotKey']][] = $slot;
        }
        $result = [];
        foreach ($scope['weeks'] as $week) {
            foreach ($bySlot as $versions) {
                $selected = $this->generation->nominalSlot($group->start_date, $group->end_date, $week, $versions);
                if ($selected === null || $selected['date'] < $scope['from'] || $selected['date'] > $scope['to']) {
                    continue;
                }
                $key = ClassGenerationService::key(['slotKey' => $selected['slotKey'], 'occurrenceWeek' => $week]);
                $result[$key] = ['week' => $week, 'selected' => $selected];
                $this->limit(count($result), self::MAX_KEYS);
            }
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    private function future(GroupCalendar $clock, array $nominal): array
    {
        return array_filter($nominal, static fn (array $item): bool => $clock->isFuture(
            $clock->resolve($item['selected']['date'], $item['selected']['startTime']),
        ));
    }

    /** Global-keyed identities for exact lookup and comparison. */
    private function identities(int $groupId, array $nominal): array
    {
        $identities = [];
        foreach ($nominal as $item) {
            $identity = ['groupId' => $groupId, 'slotKey' => $item['selected']['slotKey'], 'occurrenceWeek' => $item['week']];
            $identities[ClassOccurrenceLookup::key($identity)] = $identity;
        }
        ksort($identities, SORT_STRING);

        return $identities;
    }

    private function localExisting(array $existing, array $identities): array
    {
        $local = [];
        foreach ($existing as $key => $id) {
            $local[ClassGenerationService::key($identities[$key])] = $id;
        }

        return $local;
    }

    private function trainersByDate(array $missing, array $members): array
    {
        $result = [];
        $checks = 0;
        foreach ($missing as $item) {
            $date = $item['selected']['date'];
            if (isset($result[$date])) {
                continue;
            }
            $checks += count($members);
            $this->limit($checks, self::MAX_CHECKS);
            $ids = [];
            foreach ($members as $member) {
                if (GroupCalendar::effectiveOn($date, $member['effectiveFrom'], $member['effectiveTo'])) {
                    $ids[] = $member['employeeId'];
                }
            }
            sort($ids, SORT_NUMERIC);
            $result[$date] = $ids;
        }

        return $result;
    }

    private function lockEmployees(array $ids): void
    {
        if ($ids === []) {
            return;
        }
        sort($ids, SORT_NUMERIC);
        $locked = DB::connection()->table('employees')->useWritePdo()->whereIn('id', $ids)
            ->orderBy('id')->lockForUpdate()->pluck('id')->map(static fn ($id): int => ClassCalendarIdentity::positiveId($id))->all();
        if ($locked !== $ids) {
            throw new LogicException('Missing Employee referenced by retained group membership.');
        }
    }

    private function limit(int $count, int $maximum): void
    {
        if ($count > $maximum) {
            throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
        }
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Class context requires the owning outer transaction.');
        }
    }

    private function unavailable(): never
    {
        throw new BusinessException(ApiResponse::text('api.errors.unavailable'), 503);
    }
}

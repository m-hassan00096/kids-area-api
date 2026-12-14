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
use Modules\Identity\Services\ActivitiesClassSchemaProfile;
use RuntimeException;

final class ClassGenerationService
{
    private const MAX_KEYS = 1000;

    private const MAX_ASSIGNMENTS = 20000;

    private const CHUNK = 500;

    private const MAX_REVISION = 9007199254740991;

    public function __construct(
        private readonly ClassOccurrenceLookup $occurrences = new ClassOccurrenceLookup,
        private readonly ActivitiesClassSchemaProfile $schema = new ActivitiesClassSchemaProfile,
    ) {}

    /**
     * Build an in-memory candidate set from the final canonical configuration.
     * Additional keys are already-materialized future ordinary identities to
     * reconcile outside the rolling horizon, not permission for catch-up.
     */
    public function candidates(GroupCalendar $clock, string $start, ?string $end, array $slots, array $trainers, array $additionalKeys = []): array
    {
        $keys = [];
        $bySlot = [];
        foreach ($slots as $slot) {
            $bySlot[$slot['slotKey']][] = $slot;
        }
        foreach ($additionalKeys as $identity) {
            $keys[self::key($identity)] = $identity;
            $this->assertLimits(count($keys), 0);
        }
        $horizon = $clock->horizon($start, $end);
        if ($horizon !== null) {
            $week = GroupCalendar::occurrenceWeek($horizon['from']);
            $last = GroupCalendar::occurrenceWeek($horizon['to']);
            while (true) {
                foreach ($bySlot as $slotKey => $versions) {
                    $candidate = $this->nominalSlot($start, $end, $week, $versions);
                    if ($candidate !== null && $candidate['date'] >= $horizon['from'] && $candidate['date'] <= $horizon['to']) {
                        $identity = ['slotKey' => $slotKey, 'occurrenceWeek' => $week];
                        $keys[self::key($identity)] = $identity;
                        $this->assertLimits(count($keys), 0);
                    }
                }
                if ($week === $last) {
                    break;
                }
                $week = GroupCalendar::addDays($week, 7);
            }
        }

        $result = [];
        $assignments = 0;
        foreach ($keys as $key => $identity) {
            $candidate = $this->nominal($clock, $start, $end, $identity['occurrenceWeek'], $bySlot[$identity['slotKey']] ?? [], $trainers);
            if ($candidate === null || ! $clock->isFuture($candidate['startsAt'])) {
                continue;
            }
            $assignments += count($candidate['trainerIds']);
            $this->assertLimits(count($keys), $assignments);
            $result[$key] = $candidate;
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * Earliest applicable nominal occurrence wins a split original week.
     * Include earlier dates when choosing that identity so a retained
     * pre-cutover occurrence cannot be generated twice.
     */
    public function nominal(GroupCalendar $clock, string $start, ?string $end, string $week, array $versions, array $trainers): ?array
    {
        $selected = $this->nominalSlot($start, $end, $week, $versions);
        if ($selected === null) {
            return null;
        }
        $ids = [];
        foreach ($trainers as $trainer) {
            if (GroupCalendar::effectiveOn($selected['date'], $trainer['effectiveFrom'], $trainer['effectiveTo'])) {
                $ids[] = $trainer['employeeId'];
            }
        }
        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);
        if ($ids === [] || count($ids) > 10) {
            throw new LogicException('Invalid effective trainer configuration.');
        }

        return $this->candidateFromNominal($clock, $week, $selected, $ids);
    }

    /** Shared strict interval and candidate shape after canonical selection and membership resolution. */
    public function candidateFromNominal(GroupCalendar $clock, string $week, array $selected, array $ids): array
    {
        return [
            'slotKey' => $selected['slotKey'],
            'occurrenceWeek' => $week,
            'scheduleId' => $selected['id'],
            'scheduleFrom' => $selected['effectiveFrom'],
            'date' => $selected['date'],
            ...$clock->interval($selected['date'], $selected['startTime'], $selected['endTime']),
            'trainerIds' => $ids,
        ];
    }

    /** Select the canonical original-week date/version without resolving times or trainers. */
    public function nominalSlot(string $start, ?string $end, string $week, array $versions): ?array
    {
        if (GroupCalendar::weekday($week) !== 0) {
            throw new LogicException('Invalid original occurrence week.');
        }
        $selected = null;
        foreach ($versions as $slot) {
            $day = $slot['dayOfWeek'];
            if (! is_int($day) || $day < 0 || $day > 6) {
                throw new LogicException('Invalid canonical weekly slot.');
            }
            $date = GroupCalendar::firstWeekday($week, $end, $day);
            if ($date === null || GroupCalendar::occurrenceWeek($date) !== $week
                || ! GroupCalendar::operatingOn($date, $start, $end)
                || ! GroupCalendar::effectiveOn($date, $slot['effectiveFrom'], $slot['effectiveTo'])) {
                continue;
            }
            if ($selected !== null && $selected['date'] === $date) {
                throw new LogicException('Overlapping versions for original occurrence.');
            }
            if ($selected === null || $date < $selected['date']) {
                $selected = $slot + ['date' => $date];
            }
        }

        return $selected;
    }

    /**
     * Every effective trainer is checked, even with zero generated dates.
     * Check the first applicable occurrence of each version/assignment
     * intersection as well as all materialized candidates.
     */
    public function requiredDates(GroupCalendar $clock, string $start, ?string $end, array $slots, array $trainers, array $candidates): array
    {
        $required = [];
        $lower = max($start, $clock->today());
        $bySlot = [];
        foreach ($slots as $slot) {
            $bySlot[$slot['slotKey']][] = $slot;
        }
        foreach ($trainers as $trainer) {
            $memberFrom = max($lower, $trainer['effectiveFrom']);
            $memberEnd = self::minimum($end, $this->lastEffectiveDate($trainer['effectiveTo']));
            if ($memberEnd !== null && $memberEnd < $memberFrom) {
                continue;
            }
            $id = $trainer['employeeId'];
            $required[$id] ??= [];
            foreach ($slots as $slot) {
                $from = max($memberFrom, $slot['effectiveFrom']);
                $through = self::minimum($memberEnd, $this->lastEffectiveDate($slot['effectiveTo']));
                $date = GroupCalendar::firstWeekday($from, $through, $slot['dayOfWeek']);
                if ($date === $clock->today() && ! $clock->isFuture($clock->resolve($date, $slot['startTime']))) {
                    $date = $date === '9999-12-31' ? null : GroupCalendar::firstWeekday(GroupCalendar::addDays($date, 1), $through, $slot['dayOfWeek']);
                }
                if ($date !== null) {
                    $nominal = $this->nominalSlot($start, $end, GroupCalendar::occurrenceWeek($date), $bySlot[$slot['slotKey']]);
                    if ($nominal === null || $nominal['date'] !== $date) {
                        // A preceding version owns the first split week. The
                        // following same weekday is the first possible key.
                        $date = $date > '9999-12-24' ? null : GroupCalendar::firstWeekday(GroupCalendar::addDays($date, 7), $through, $slot['dayOfWeek']);
                    }
                }
                if ($date !== null) {
                    $nominal = $this->nominalSlot($start, $end, GroupCalendar::occurrenceWeek($date), $bySlot[$slot['slotKey']]);
                    if ($nominal !== null && $nominal['date'] === $date) {
                        $clock->interval($date, $slot['startTime'], $slot['endTime']);
                        $required[$id][$date] = $date;
                    }
                }
            }
        }
        foreach ($candidates as $candidate) {
            foreach ($candidate['trainerIds'] as $id) {
                $required[$id][$candidate['date']] = $candidate['date'];
            }
        }
        foreach ($required as &$dates) {
            $dates = array_values($dates);
            sort($dates, SORT_STRING);
        }
        unset($dates);
        ksort($required, SORT_NUMERIC);

        return $required;
    }

    /**
     * Diff only affected identities. Caller supplies previous expected facts
     * from locked configuration to prove a changed/deleted row was pristine.
     * An unchanged protected row is retained, never reset to scheduled.
     */
    public function plan(GroupCalendar $clock, array $desired, array $existing, array $previousExpected): array
    {
        $this->assertLimits(count($desired + $existing), 0);
        ksort($existing, SORT_STRING);
        $assignments = array_sum(array_map(static fn (array $row): int => count($row['trainerIds']), $desired))
            + array_sum(array_map(static fn (array $row): int => count($row['trainerLinks']), $existing));
        $this->assertLimits(count($desired + $existing), $assignments);
        $plan = ['insert' => [], 'update' => [], 'delete' => [], 'retained' => [], 'before' => $existing];
        foreach ($existing as $key => $row) {
            $candidate = $desired[$key] ?? null;
            if ($candidate !== null && $this->same($row, $candidate)) {
                $plan['retained'][$key] = $row;

                continue;
            }
            $prior = $previousExpected[$key] ?? null;
            if ($prior === null || ! $this->same($row, $prior) || $row['status'] !== ClassStatus::SCHEDULED->value
                || ! $clock->isFuture(new DateTimeImmutable($row['startsAt'], new DateTimeZone('UTC')))) {
                throw new BusinessException(ApiResponse::text('activities.group_has_dependencies'), 409, 'GROUP_HAS_DEPENDENCIES');
            }
            if ($candidate === null) {
                $plan['delete'][$key] = $row;
            } else {
                $clock->requireFutureMove($candidate['startsAt']);
                $plan['update'][$key] = ['before' => $row, 'after' => $candidate];
            }
        }
        foreach ($desired as $key => $candidate) {
            if (! isset($existing[$key])) {
                $clock->requireFutureMove($candidate['startsAt']);
                $plan['insert'][$key] = $candidate;
            }
        }

        return $plan;
    }

    /** Exact, bounded identity reads; no whole-history scan. Caller locks group and employees first. */
    public function loadLocked(int $groupId, array $identities, ?string $profile = null): array
    {
        $this->requireTransaction();
        $this->assertLimits(count($identities), 0);
        if ($identities === []) {
            return [];
        }

        $revisioned = $this->profile($profile) === ActivitiesClassSchemaProfile::FULL;
        $columns = ['id', 'schedule_id', 'slot_key', 'occurrence_week', 'starts_at', 'ends_at', 'status'];
        if ($revisioned) {
            $columns[] = 'revision';
        }
        $db = DB::connection();
        $rows = [];
        foreach (array_chunk(array_values($identities), self::CHUNK) as $chunk) {
            $found = $db->table('activity_classes')->useWritePdo()->where('group_id', $groupId)->where('is_exceptional', false)
                ->where(function ($query) use ($chunk): void {
                    foreach ($chunk as $identity) {
                        $query->orWhere(fn ($pair) => $pair->where('slot_key', $identity['slotKey'])->where('occurrence_week', $identity['occurrenceWeek']));
                    }
                })->orderBy('id')->lockForUpdate()->get($columns);
            foreach ($found as $row) {
                $value = [
                    'id' => (int) $row->id,
                    'scheduleId' => (int) $row->schedule_id,
                    'slotKey' => $row->slot_key,
                    'occurrenceWeek' => $row->occurrence_week,
                    'startsAt' => $row->starts_at,
                    'endsAt' => $row->ends_at,
                    'status' => (int) $row->status,
                    'trainerLinks' => [],
                ];
                if ($revisioned) {
                    $revision = filter_var($row->revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => self::MAX_REVISION]]);
                    if ($revision === false) {
                        throw new RuntimeException('Invalid persisted class revision.');
                    }
                    $value['revision'] = $revision;
                }
                $rows[self::key($value)] = $value;
            }
        }
        $byId = [];
        foreach ($rows as $key => $row) {
            $byId[$row['id']] = $key;
        }
        $count = 0;
        $ids = array_keys($byId);
        sort($ids, SORT_NUMERIC);
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $links = $db->table('activity_class_trainers')->useWritePdo()->whereIn('class_id', $chunk)
                ->orderBy('id')->lockForUpdate()->limit(self::MAX_ASSIGNMENTS - $count + 1)->get(['id', 'class_id', 'employee_id']);
            foreach ($links as $link) {
                $this->assertLimits(count($rows), ++$count);
                $rows[$byId[(int) $link->class_id]]['trainerLinks'][(int) $link->employee_id] = (int) $link->id;
            }
        }
        foreach ($rows as &$row) {
            ksort($row['trainerLinks'], SORT_NUMERIC);
        }
        unset($row);
        ksort($rows, SORT_STRING);

        return $rows;
    }

    /**
     * Persist only the proved diff, within the owner transaction. Schedule
     * IDs must already be resolved to retained/new real version rows.
     * Inserts use unique logical keys, never inferred auto-increment IDs.
     */
    public function persistLocked(int $groupId, array $plan, GroupCalendar $clock, ?string $profile = null): void
    {
        $this->requireTransaction();
        $db = DB::connection();
        $stamp = $clock->nowUtc()->format('Y-m-d H:i:s');
        $after = $plan['insert'];
        foreach ($plan['update'] as $key => $change) {
            $after[$key] = $change['after'];
        }
        $keys = $plan['before'] + $after;
        $assignments = array_sum(array_map(static fn (array $row): int => count($row['trainerLinks']), $plan['before']))
            + array_sum(array_map(static fn (array $row): int => count($row['trainerIds']), $after))
            + array_sum(array_map(static fn (array $row): int => count($row['trainerLinks']), $plan['retained']));
        $this->assertLimits(count($keys), $assignments);
        if ($keys === []) {
            return;
        }
        $profile = $this->profile($profile);
        $revisioned = $profile === ActivitiesClassSchemaProfile::FULL;
        $current = $this->loadLocked($groupId, $keys, $profile);
        if ($current !== $plan['before']) {
            throw new LogicException('Class facts changed before persistence.');
        }
        $this->validateSchedulesLocked($groupId, $after, $clock);

        $removeLinks = [];
        $removeClasses = [];
        $addLinks = [];
        $changes = [];
        foreach ($plan['delete'] as $row) {
            array_push($removeLinks, ...array_values($row['trainerLinks']));
            $removeClasses[] = $row['id'];
        }
        foreach ($plan['update'] as $change) {
            $old = $change['before'];
            $new = $change['after'];
            foreach (array_diff(array_keys($old['trainerLinks']), $new['trainerIds']) as $id) {
                $removeLinks[] = $old['trainerLinks'][$id];
            }
            foreach (array_diff($new['trainerIds'], array_keys($old['trainerLinks'])) as $id) {
                $addLinks[] = ['class_id' => $old['id'], 'employee_id' => $id, 'created_at' => $stamp, 'updated_at' => $stamp];
            }
            $attributes = $this->classAttributes($new);
            // In full25, trainer-only changes also change the class revision.
            // A resolved schedule ID and sorted trainer set decide actual change,
            // not timestamps or an unresolved candidate's provisional ID.
            $changed = $revisioned
                ? ! $this->same($old, $new)
                : $attributes !== ['schedule_id' => $old['scheduleId'], 'starts_at' => $old['startsAt'], 'ends_at' => $old['endsAt']];
            if ($changed) {
                if ($revisioned && $old['revision'] >= self::MAX_REVISION) {
                    throw new BusinessException(ApiResponse::text('activities.class_revision_limit'), 409, 'CLASS_REVISION_CONFLICT');
                }
                $changes[$old['id']] = ['attributes' => $attributes, 'revision' => $old['revision'] ?? null];
            }
        }
        foreach (array_chunk($removeLinks, self::CHUNK) as $ids) {
            if ($db->table('activity_class_trainers')->whereIn('id', $ids)->delete() !== count($ids)) {
                throw new RuntimeException('Class trainer deletion count mismatch.');
            }
        }
        foreach (array_chunk($removeClasses, self::CHUNK) as $ids) {
            if ($db->table('activity_classes')->where('group_id', $groupId)->whereIn('id', $ids)->delete() !== count($ids)) {
                throw new RuntimeException('Class deletion count mismatch.');
            }
        }
        ksort($changes, SORT_NUMERIC);
        foreach (array_chunk($changes, self::CHUNK, true) as $chunk) {
            $sets = [];
            $bindings = [];
            foreach (['schedule_id', 'starts_at', 'ends_at'] as $column) {
                $case = 'CASE id';
                foreach ($chunk as $id => $change) {
                    $case .= ' WHEN ? THEN ?';
                    array_push($bindings, $id, $change['attributes'][$column]);
                }
                $sets[] = $column.' = '.$case.' ELSE '.$column.' END';
            }
            $sets[] = 'updated_at = ?';
            array_push($bindings, $stamp, $groupId);
            if ($revisioned) {
                $sets[] = 'revision = revision + 1';
                $guards = [];
                foreach ($chunk as $id => $change) {
                    $guards[] = '(id = ? AND revision = ?)';
                    array_push($bindings, $id, $change['revision']);
                }
                $where = '('.implode(' OR ', $guards).')';
            } else {
                array_push($bindings, ...array_keys($chunk));
                $where = 'id IN ('.implode(', ', array_fill(0, count($chunk), '?')).')';
            }
            $sql = 'UPDATE activity_classes SET '.implode(', ', $sets).' WHERE group_id = ? AND '.$where;
            if ($db->update($sql, $bindings) !== count($chunk)) {
                throw new RuntimeException('Class update count mismatch.');
            }
        }
        $inserted = $this->insertClassRowsLocked($groupId, $plan['insert'], $stamp, $profile);
        foreach ($plan['insert'] as $key => $candidate) {
            $id = $inserted[$key]['id'];
            foreach ($candidate['trainerIds'] as $employeeId) {
                $addLinks[] = ['class_id' => $id, 'employee_id' => $employeeId, 'created_at' => $stamp, 'updated_at' => $stamp];
            }
        }
        $this->insertTrainerLinksLocked($addLinks);

        $final = $this->loadLocked($groupId, $keys, $profile);
        if (count($final) !== count($after) + count($plan['retained'])) {
            throw new RuntimeException('Final class count mismatch.');
        }
        foreach ($after as $key => $candidate) {
            if (! isset($final[$key]) || ! $this->same($final[$key], $candidate)
                || $final[$key]['status'] !== ClassStatus::SCHEDULED->value
                || (isset($plan['update'][$key]) && $final[$key]['id'] !== $plan['update'][$key]['before']['id'])) {
                throw new RuntimeException('Final class identity or assignment mismatch.');
            }
            $old = $plan['update'][$key]['before'] ?? null;
            if ($revisioned) {
                $expected = $old === null ? 1 : $old['revision'] + (int) isset($changes[$old['id']]);
                if ($final[$key]['revision'] !== $expected) {
                    throw new RuntimeException('Final class revision mismatch.');
                }
            }
            if ($old !== null) {
                foreach (array_intersect_key($old['trainerLinks'], $final[$key]['trainerLinks']) as $employeeId => $linkId) {
                    if ($final[$key]['trainerLinks'][$employeeId] !== $linkId) {
                        throw new RuntimeException('Retained class trainer identity changed.');
                    }
                }
            }
        }
        foreach ($plan['retained'] as $key => $row) {
            if (($final[$key] ?? null) !== $row) {
                throw new RuntimeException('Protected or unchanged class was modified.');
            }
        }
    }

    /**
     * Insert only already-qualified missing ordinary facts in one group.
     * Caller owns the outer transaction, current authority, owner locks,
     * canonical selection, trainer eligibility and conflict checks.
     * No reconciliation diff or existing class/link mutation is accepted.
     *
     * @return array<string, int> Group-local identity to verified actual ID.
     */
    public function insertMissingLocked(int $groupId, array $candidates, GroupCalendar $clock, ?string $profile = null): array
    {
        $this->requireTransaction();
        if ($groupId < 1) {
            throw new LogicException('Invalid class insertion owner.');
        }
        $this->assertLimits(count($candidates), 0);
        $identities = [];
        $assignments = 0;
        $fields = ['slotKey', 'occurrenceWeek', 'scheduleId', 'scheduleFrom', 'date', 'startsAt', 'endsAt', 'trainerIds'];
        foreach ($candidates as $key => $candidate) {
            if (! is_array($candidate) || count($candidate) !== count($fields) || array_diff($fields, array_keys($candidate)) !== []) {
                throw new LogicException('Invalid missing class candidate shape.');
            }
            $identity = ['groupId' => $groupId, 'slotKey' => $candidate['slotKey'], 'occurrenceWeek' => $candidate['occurrenceWeek']];
            ClassOccurrenceLookup::key($identity);
            if ($key !== self::key($candidate)
                || ! is_int($candidate['scheduleId']) || $candidate['scheduleId'] < 1
                || ! is_string($candidate['scheduleFrom']) || ! is_string($candidate['date'])
                || ! $candidate['startsAt'] instanceof DateTimeImmutable || ! $candidate['endsAt'] instanceof DateTimeImmutable
                || $candidate['endsAt'] <= $candidate['startsAt']) {
                throw new LogicException('Invalid missing class candidate facts.');
            }
            $trainers = $candidate['trainerIds'];
            if (! is_array($trainers) || ! array_is_list($trainers) || $trainers === [] || count($trainers) > 10) {
                throw new LogicException('Invalid missing class trainer set.');
            }
            foreach ($trainers as $id) {
                if (! is_int($id) || $id < 1) {
                    throw new LogicException('Invalid missing class trainer identity.');
                }
            }
            if (count(array_unique($trainers, SORT_REGULAR)) !== count($trainers)) {
                throw new LogicException('Duplicate missing class trainer identity.');
            }
            $assignments += count($trainers);
            $this->assertLimits(count($candidates), $assignments);
            $identities[] = $identity;
        }
        if ($candidates === []) {
            return [];
        }

        $profile = $this->profile($profile);
        ksort($candidates, SORT_STRING);
        $this->validateSchedulesLocked($groupId, $candidates, $clock);
        if ($this->occurrences->find($identities, locked: true) !== []) {
            // The Action must explicitly separate replays from missing facts.
            // A stale/incorrect insert set cannot become an implicit upsert.
            throw new LogicException('Missing class insert set contains persisted identities.');
        }

        $stamp = $clock->nowUtc()->format('Y-m-d H:i:s');
        $inserted = $this->insertClassRowsLocked($groupId, $candidates, $stamp, $profile);
        $links = [];
        foreach ($candidates as $key => $candidate) {
            $row = $inserted[$key] ?? null;
            if ($row === null || $row['trainerLinks'] !== []) {
                throw new RuntimeException('Inserted class identity or empty link invariant failed.');
            }
            foreach ($candidate['trainerIds'] as $employeeId) {
                $links[] = ['class_id' => $row['id'], 'employee_id' => $employeeId, 'created_at' => $stamp, 'updated_at' => $stamp];
            }
        }
        $this->insertTrainerLinksLocked($links);
        $final = $this->loadLocked($groupId, $candidates, $profile);
        if (count($final) !== count($candidates)) {
            throw new RuntimeException('Final inserted class count mismatch.');
        }
        $ids = [];
        foreach ($candidates as $key => $candidate) {
            if (! isset($final[$key]) || $final[$key]['id'] !== $inserted[$key]['id']
                || $final[$key]['status'] !== ClassStatus::SCHEDULED->value || ! $this->same($final[$key], $candidate)
                || ($profile === ActivitiesClassSchemaProfile::FULL && $final[$key]['revision'] !== 1)) {
                throw new RuntimeException('Final inserted class identity or assignment mismatch.');
            }
            $ids[$key] = $final[$key]['id'];
        }

        return $ids;
    }

    private function validateSchedulesLocked(int $groupId, array $after, GroupCalendar $clock): void
    {
        $db = DB::connection();
        $scheduleIds = [];
        foreach ($after as $candidate) {
            if (! is_int($candidate['scheduleId']) || $candidate['scheduleId'] < 1) {
                throw new LogicException('Class candidate requires a persisted schedule ID.');
            }
            $clock->requireFutureMove($candidate['startsAt']);
            $scheduleIds[$candidate['scheduleId']] = true;
        }
        $versions = [];
        foreach (array_chunk(array_keys($scheduleIds), self::CHUNK) as $ids) {
            foreach ($db->table('activity_group_schedules')->useWritePdo()->where('group_id', $groupId)->whereIn('id', $ids)
                ->orderBy('id')->lockForUpdate()->get(['id', 'slot_key', 'effective_from', 'effective_to', 'day_of_week', 'start_time', 'end_time']) as $row) {
                $versions[(int) $row->id] = $row;
            }
        }
        foreach ($after as $candidate) {
            $version = $versions[$candidate['scheduleId']] ?? null;
            if ($version === null || $version->slot_key !== $candidate['slotKey'] || $version->effective_from !== $candidate['scheduleFrom']
                || ! GroupCalendar::effectiveOn($candidate['date'], $version->effective_from, $version->effective_to)
                || GroupCalendar::weekday($candidate['date']) !== (int) $version->day_of_week
                || GroupCalendar::occurrenceWeek($candidate['date']) !== $candidate['occurrenceWeek']) {
                throw new LogicException('Class schedule version is not owned or applicable.');
            }
            $interval = $clock->interval($candidate['date'], substr($version->start_time, 0, 5), substr($version->end_time, 0, 5));
            if ($interval['startsAt'] != $candidate['startsAt'] || $interval['endsAt'] != $candidate['endsAt']) {
                throw new LogicException('Class candidate does not match its schedule version.');
            }
        }
    }

    private function insertClassRowsLocked(int $groupId, array $candidates, string $stamp, string $profile): array
    {
        $db = DB::connection();
        $inserts = [];
        foreach ($candidates as $candidate) {
            $inserts[] = $this->classAttributes($candidate) + [
                'group_id' => $groupId,
                'slot_key' => $candidate['slotKey'],
                'occurrence_week' => $candidate['occurrenceWeek'],
                'status' => ClassStatus::SCHEDULED->value,
                'is_exceptional' => false,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ];
        }
        foreach (array_chunk($inserts, self::CHUNK) as $chunk) {
            if (! $db->table('activity_classes')->insert($chunk)) {
                throw new RuntimeException('Class insertion failed.');
            }
        }
        $inserted = $this->loadLocked($groupId, $candidates, $profile);
        if (count($inserted) !== count($candidates)) {
            throw new RuntimeException('Class identity lookup count mismatch.');
        }
        if ($profile === ActivitiesClassSchemaProfile::FULL) {
            foreach ($inserted as $row) {
                if ($row['revision'] !== 1) {
                    throw new RuntimeException('Inserted class revision mismatch.');
                }
            }
        }

        return $inserted;
    }

    private function insertTrainerLinksLocked(array $addLinks): void
    {
        $db = DB::connection();
        foreach (array_chunk($addLinks, self::CHUNK) as $chunk) {
            if (! $db->table('activity_class_trainers')->insert($chunk)) {
                throw new RuntimeException('Class trainer insertion failed.');
            }
        }
    }

    public static function key(array $identity): string
    {
        return $identity['slotKey'].'|'.$identity['occurrenceWeek'];
    }

    private function same(array $row, array $candidate): bool
    {
        $attrs = $this->classAttributes($candidate);
        $trainers = $candidate['trainerIds'];
        sort($trainers, SORT_NUMERIC);

        return $row['scheduleId'] === $attrs['schedule_id'] && $row['startsAt'] === $attrs['starts_at']
            && $row['endsAt'] === $attrs['ends_at'] && array_keys($row['trainerLinks']) === $trainers;
    }

    private function classAttributes(array $candidate): array
    {
        $utc = new DateTimeZone('UTC');

        return [
            'schedule_id' => $candidate['scheduleId'],
            'starts_at' => $candidate['startsAt']->setTimezone($utc)->format('Y-m-d H:i:s'),
            'ends_at' => $candidate['endsAt']->setTimezone($utc)->format('Y-m-d H:i:s'),
        ];
    }

    private function lastEffectiveDate(?string $to): ?string
    {
        return $to === null ? null : GroupCalendar::addDays($to, -1);
    }

    private static function minimum(?string $a, ?string $b): ?string
    {
        return $a === null ? $b : ($b === null ? $a : min($a, $b));
    }

    private function assertLimits(int $keys, int $assignments): void
    {
        if ($keys > self::MAX_KEYS || $assignments > self::MAX_ASSIGNMENTS) {
            throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
        }
    }

    // Registered owner actions pass the stage already verified under
    // Manager. Standalone guarded callers can inspect the exact profile once;
    // never infer full25 from a lone column or the F04 grant marker.
    private function profile(?string $profile): string
    {
        $profile ??= $this->schema->detect(locked: false);
        if (! in_array($profile, [ActivitiesClassSchemaProfile::LEGACY, ActivitiesClassSchemaProfile::FULL], true)) {
            throw new LogicException('Class generation requires a complete Activities schema profile.');
        }

        return $profile;
    }

    private function requireTransaction(): void
    {
        if (DB::transactionLevel() !== 1) {
            throw new LogicException('Class generation requires the owning outer transaction.');
        }
    }
}

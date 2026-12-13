<?php

namespace Modules\Activities\Actions;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Modules\Activities\Enums\ClassStatus;
use Modules\Activities\Services\ActivityMutation;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Services\GroupMutationContext;
use Modules\Activities\Services\ScheduleConflictService;
use Modules\Activities\Support\ActivityGroupInput;
use Modules\Activities\Support\GroupCalendar;
use Modules\Activities\Support\GroupConfiguration;
use Modules\Employees\Services\TrainerEligibility;
use RuntimeException;

final readonly class UpdateActivityGroupAction
{
    public function __construct(
        private ActivityMutation $mutation,
        private GroupMutationContext $context,
        private GroupConfiguration $configuration,
        private ClassGenerationService $generation,
        private TrainerEligibility $eligibility,
        private ScheduleConflictService $conflicts,
    ) {}

    public function execute(Request $request, int $groupId, array $fields): void
    {
        $fields = ActivityGroupInput::validate($fields, true);
        $this->mutation->execute($request, 'activities.groups.update', function (string $profile) use ($groupId, $fields): void {
            $state = $this->context->lock($groupId, $fields['trainerIds']);
            if (array_diff($fields['trainerIds'], $state['employeeIds']) !== []) {
                throw ValidationException::withMessages(['trainerIds' => ApiResponse::text('api.errors.validation')]);
            }
            $group = $state['group'];
            $clock = GroupCalendar::capture();
            $start = $fields['startDate'];
            $end = $fields['endDate'];
            $startChanged = $start !== $group->start_date;
            $endChanged = $end !== $group->end_date;
            $db = DB::connection();
            if ($startChanged && ($start < $clock->today() || $start > $clock->planningLimit())) {
                throw ValidationException::withMessages(['startDate' => ApiResponse::text('api.errors.validation')]);
            }
            if ($endChanged && $end !== null && $end < $clock->today()) {
                throw ValidationException::withMessages(['endDate' => ApiResponse::text('api.errors.validation')]);
            }
            if ($db->table('activity_groups')->useWritePdo()->where('activity_id', $group->activity_id)
                ->where('id', '!=', $groupId)->where('name', $fields['name'])->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
                throw new BusinessException(ApiResponse::text('activities.group_name_duplicate'), 409, 'GROUP_NAME_ALREADY_EXISTS');
            }
            if ($startChanged && ($this->context->hasElapsedOccurrence($clock, $group->start_date, $group->end_date, $state['slots'])
                || $db->table('activity_classes')->useWritePdo()->where('group_id', $groupId)
                    ->where(fn ($q) => $q->where('starts_at', '<=', $clock->nowUtc()->format('Y-m-d H:i:s.u'))
                        ->orWhere('status', '!=', ClassStatus::SCHEDULED->value)->orWhere('is_exceptional', true))
                    ->orderBy('id')->lockForUpdate()->first(['id']) !== null)) {
                $this->dependencies();
            }

            $cutoff = $fields['effectiveFrom'] ?? max($clock->today(), $start);
            $stamp = $clock->nowUtc()->format('Y-m-d H:i:s');
            // Expired groups expose their final effective configuration.
            // Permit metadata-only edits; no historical template rewrite.
            if (! $startChanged && ! $endChanged && $end !== null && $end < $clock->today()) {
                if (isset($fields['effectiveFrom']) || ! $this->sameEffective($state, $fields, $end)) {
                    $this->dateConflict();
                }
                $this->saveGroup($groupId, $group, $fields, $stamp);

                return;
            }

            $config = $this->configuration->reconcile(
                $clock, $start, $end, $cutoff, $state['slots'], $state['trainers'],
                $fields['schedules'], $fields['trainerIds'], $group->start_date, $group->end_date,
            );
            if (! $startChanged && ! $endChanged && ! $config['changed']) {
                $this->saveGroup($groupId, $group, $fields, $stamp);

                return;
            }

            $slots = $config['schedules']['rows'];
            $trainers = $config['trainers']['rows'];
            $plan = $this->reconcileClasses($groupId, $state, $config, $fields, $clock, $cutoff, $profile);
            $this->eligibility->requireEligibleLocked(
                $this->generation->requiredDates($clock, $start, $end, $slots, $trainers, $plan['required']),
                $clock->today(),
            );
            $this->conflicts->assertRecurringLocked($groupId, $start, $end, $slots, $trainers, $clock);
            $changed = $plan['diff']['insert'];
            $replaced = array_column($plan['diff']['delete'], 'id');
            foreach ($plan['diff']['update'] as $key => $change) {
                $changed[$key] = $change['after'];
                $replaced[] = $change['before']['id'];
            }
            $this->conflicts->assertActualLocked($groupId, $changed, $replaced, $clock);

            // A superseded schedule can disappear only if every real FK is
            // about to be reconciled. This also protects reused pending IDs.
            $discarded = $config['schedules']['discards'];
            foreach (array_chunk($discarded, 500) as $ids) {
                $refs = $db->table('activity_classes')->useWritePdo()->where('group_id', $groupId)
                    ->whereIn('schedule_id', $ids)->orderBy('id')->lockForUpdate()->limit(1001)->pluck('id');
                if (array_diff($refs->map(static fn ($id): int => (int) $id)->all(), $replaced) !== []) {
                    $this->dependencies();
                }
            }

            // All business validation and affected-key/assignment limits
            // precede DML. Insert/update new versions, reconcile class FKs,
            // then remove superseded schedule rows with no remaining refs.
            $versionIds = $this->saveVersions($groupId, $config, $state, $stamp);
            foreach ($plan['diff']['insert'] as &$candidate) {
                $candidate['scheduleId'] = $versionIds['ids'][$candidate['slotKey'].'|'.$candidate['scheduleFrom']]
                    ?? throw new LogicException('Missing persisted group schedule.');
            }
            unset($candidate);
            foreach ($plan['diff']['update'] as &$change) {
                $candidate = &$change['after'];
                $candidate['scheduleId'] = $versionIds['ids'][$candidate['slotKey'].'|'.$candidate['scheduleFrom']]
                    ?? throw new LogicException('Missing persisted group schedule.');
                unset($candidate);
            }
            unset($change);
            $this->generation->persistLocked($groupId, $plan['diff'], $clock, $profile);
            foreach (array_chunk($versionIds['remove'], 500) as $ids) {
                if ($db->table('activity_group_schedules')->where('group_id', $groupId)->whereIn('id', $ids)->delete() !== count($ids)) {
                    throw new RuntimeException('Superseded schedule count mismatch.');
                }
            }
            $this->saveGroup($groupId, $group, $fields, $stamp);
        });
    }

    private function reconcileClasses(int $groupId, array $state, array $config, array $fields, GroupCalendar $clock, string $cutoff, string $profile): array
    {
        $db = DB::connection();
        $group = $state['group'];
        $start = $fields['startDate'];
        $end = $fields['endDate'];
        $slots = $config['schedules']['rows'];
        $trainers = $config['trainers']['rows'];
        $utc = new DateTimeZone('UTC');
        $zone = new DateTimeZone(config('app.business_timezone'));
        $now = $clock->nowUtc()->format('Y-m-d H:i:s.u');
        $week = GroupCalendar::occurrenceWeek($clock->today());
        $discarded = $config['schedules']['discards'];

        // Include actual future facts beyond the horizon and ordinary keys
        // from the current original week, even if their actual start elapsed.
        // Include all references to pending versions proposed for removal.
        $rows = $db->table('activity_classes')->useWritePdo()->where('group_id', $groupId)
            ->where(function ($q) use ($now, $week, $discarded): void {
                $q->where('starts_at', '>', $now)->orWhere('occurrence_week', '>=', $week);
                if ($discarded !== []) {
                    $q->orWhereIn('schedule_id', $discarded);
                }
            })->orderBy('id')->lockForUpdate()->limit(1001)->get(['slot_key', 'occurrence_week', 'is_exceptional', 'starts_at']);
        if ($rows->count() > 1000) {
            $this->limit();
        }
        $keys = [];
        foreach ($rows as $row) {
            if ($row->is_exceptional) {
                $date = (new DateTimeImmutable($row->starts_at, $utc))->setTimezone($zone)->format('Y-m-d');
                if (($start !== $group->start_date || $end !== $group->end_date)
                    && ! GroupCalendar::operatingOn($date, $start, $end)) {
                    $this->dependencies();
                }

                continue;
            }
            $identity = ['slotKey' => $row->slot_key, 'occurrenceWeek' => $row->occurrence_week];
            $keys[ClassGenerationService::key($identity)] = $identity;
        }

        $desired = $this->generation->candidates($clock, $start, $end, $slots, $trainers, $keys);
        $required = $desired;
        $keys += $desired;
        $existing = $this->generation->loadLocked($groupId, $keys, $profile);
        $oldAssignments = array_sum(array_map(static fn (array $row): int => count($row['trainerLinks']), $existing));
        $newAssignments = array_sum(array_map(static fn (array $row): int => count($row['trainerIds']), $desired));
        if (count($keys) > 1000 || $oldAssignments + $newAssignments > 20000) {
            $this->limit();
        }
        $oldBySlot = $newBySlot = $submitted = [];
        foreach ($state['slots'] as $slot) {
            $oldBySlot[$slot['slotKey']][] = $slot;
        }
        foreach ($slots as $slot) {
            $newBySlot[$slot['slotKey']][] = $slot;
        }
        foreach ($fields['schedules'] as $slot) {
            if (isset($slot['slotKey'])) {
                $submitted[$slot['slotKey']] = $slot;
            }
        }
        $previous = [];
        foreach ($keys as $key => $identity) {
            $slotKey = $identity['slotKey'];
            $week = $identity['occurrenceWeek'];
            $prior = $this->generation->nominal($clock, $group->start_date, $group->end_date, $week, $oldBySlot[$slotKey] ?? [], $state['trainers']);
            $next = $this->generation->nominal($clock, $start, $end, $week, $newBySlot[$slotKey] ?? [], $trainers);
            if ($prior !== null) {
                $previous[$key] = $prior;
                // A pre-cutoff version normally wins a split original week.
                // Explicitly reject moving a future key to an elapsed day
                // before the cutoff, even if no new version applies there.
                $input = $submitted[$slotKey] ?? null;
                if ($input !== null && $prior['date'] >= $cutoff && $clock->isFuture($prior['startsAt'])) {
                    $movedDate = GroupCalendar::firstWeekday($week, null, $input['dayOfWeek']);
                    if ($movedDate !== null && $movedDate < $cutoff && GroupCalendar::operatingOn($movedDate, $start, $end)) {
                        $clock->requireFutureMove($clock->resolve($movedDate, $input['startTime']));
                    }
                }
                if ($next !== null && $prior != $next) {
                    if (! $clock->isFuture($prior['startsAt']) || ! $clock->isFuture($next['startsAt'])) {
                        $this->dateConflict();
                    }
                }
            }

            if (isset($existing[$key])) {
                $row = $existing[$key];
                if (array_diff(array_keys($row['trainerLinks']), $state['employeeIds']) !== []) {
                    throw new LogicException('Class assignment was not covered by Employee locks.');
                }
                if ($prior == $next) {
                    $date = (new DateTimeImmutable($row['startsAt'], $utc))->setTimezone($zone)->format('Y-m-d');
                    if (in_array($row['scheduleId'], $discarded, true)
                        || (($start !== $group->start_date || $end !== $group->end_date) && ! GroupCalendar::operatingOn($date, $start, $end))) {
                        $this->dependencies();
                    }
                    // No change to the expected key: preserve its actual
                    // state, including independently protected facts.
                    unset($existing[$key], $desired[$key], $previous[$key]);
                } elseif ($next !== null && ! $clock->isFuture($next['startsAt'])) {
                    $this->dateConflict();
                }
            }
        }

        return ['diff' => $this->generation->plan($clock, $desired, $existing, $previous), 'required' => $required];
    }

    private function saveVersions(int $groupId, array $config, array $state, string $stamp): array
    {
        $db = DB::connection();
        $slots = $config['schedules'];
        $trainers = $config['trainers'];
        foreach (['activity_group_schedules' => $slots, 'activity_group_trainers' => $trainers] as $table => $diff) {
            foreach ($diff['updates'] as $id => $to) {
                if ($db->table($table)->where('group_id', $groupId)->where('id', $id)
                    ->update(['effective_to' => $to, 'updated_at' => $stamp]) !== 1) {
                    throw new RuntimeException('Group period update count mismatch.');
                }
            }
        }
        foreach (array_chunk($trainers['discards'], 500) as $ids) {
            if ($db->table('activity_group_trainers')->where('group_id', $groupId)->whereIn('id', $ids)->delete() !== count($ids)) {
                throw new RuntimeException('Trainer period deletion count mismatch.');
            }
        }
        foreach (array_chunk($trainers['inserts'], 500) as $rows) {
            $payload = array_map(static fn (array $row): array => [
                'group_id' => $groupId, 'employee_id' => $row['employeeId'],
                'effective_from' => $row['effectiveFrom'], 'effective_to' => $row['effectiveTo'],
                'created_at' => $stamp, 'updated_at' => $stamp,
            ], $rows);
            if (! $db->table('activity_group_trainers')->insert($payload)) {
                throw new RuntimeException('Trainer period insertion failed.');
            }
        }

        $ids = $pending = [];
        $remove = $slots['discards'];
        foreach ($state['slots'] as $row) {
            if (in_array($row['id'], $remove, true)) {
                $pending[$row['slotKey'].'|'.$row['effectiveFrom']] = $row['id'];
            }
        }
        foreach ($slots['rows'] as $row) {
            if ($row['id'] !== null) {
                $ids[$row['slotKey'].'|'.$row['effectiveFrom']] = $row['id'];
            }
        }
        foreach ($slots['inserts'] as $row) {
            $key = $row['slotKey'].'|'.$row['effectiveFrom'];
            $attributes = [
                'day_of_week' => $row['dayOfWeek'], 'start_time' => $row['startTime'].':00',
                'end_time' => $row['endTime'].':00', 'effective_to' => $row['effectiveTo'], 'updated_at' => $stamp,
            ];
            if (isset($pending[$key])) {
                // Same unique slot/boundary: supersede the unexecuted row
                // in place only after all existing references proved safe.
                $id = $pending[$key];
                if ($db->table('activity_group_schedules')->where('group_id', $groupId)->where('id', $id)->update($attributes) !== 1) {
                    throw new RuntimeException('Pending schedule replacement count mismatch.');
                }
                $ids[$key] = $id;
                $remove = array_values(array_diff($remove, [$id]));
            } else {
                $ids[$key] = (int) $db->table('activity_group_schedules')->insertGetId($attributes + [
                    'group_id' => $groupId, 'slot_key' => $row['slotKey'], 'effective_from' => $row['effectiveFrom'], 'created_at' => $stamp,
                ]);
            }
        }

        return ['ids' => $ids, 'remove' => $remove];
    }

    private function sameEffective(array $state, array $fields, string $date): bool
    {
        $current = $requested = [];
        foreach ($state['slots'] as $row) {
            if (GroupCalendar::effectiveOn($date, $row['effectiveFrom'], $row['effectiveTo'])) {
                $current[$row['slotKey']] = [$row['dayOfWeek'], $row['startTime'], $row['endTime']];
            }
        }
        foreach ($fields['schedules'] as $row) {
            if (! isset($row['slotKey'])) {
                return false;
            }
            $requested[$row['slotKey']] = [$row['dayOfWeek'], $row['startTime'], $row['endTime']];
        }
        ksort($current, SORT_STRING);
        ksort($requested, SORT_STRING);
        $trainers = [];
        foreach ($state['trainers'] as $row) {
            if (GroupCalendar::effectiveOn($date, $row['effectiveFrom'], $row['effectiveTo'])) {
                $trainers[] = $row['employeeId'];
            }
        }
        $submitted = $fields['trainerIds'];
        sort($trainers, SORT_NUMERIC);
        sort($submitted, SORT_NUMERIC);

        return $current === $requested && $trainers === $submitted;
    }

    private function saveGroup(int $groupId, object $group, array $fields, string $stamp): void
    {
        $attributes = [
            'name' => $fields['name'], 'capacity' => $fields['capacity'], 'start_date' => $fields['startDate'],
            'end_date' => $fields['endDate'], 'is_active' => $fields['isActive'],
        ];
        $before = [
            'name' => $group->name, 'capacity' => $group->capacity === null ? null : (int) $group->capacity,
            'start_date' => $group->start_date, 'end_date' => $group->end_date, 'is_active' => (bool) $group->is_active,
        ];
        if ($attributes !== $before && DB::table('activity_groups')->where('id', $groupId)->update($attributes + ['updated_at' => $stamp]) !== 1) {
            throw new RuntimeException('Group update count mismatch.');
        }
    }

    private function dependencies(): never
    {
        throw new BusinessException(ApiResponse::text('activities.group_has_dependencies'), 409, 'GROUP_HAS_DEPENDENCIES');
    }

    private function dateConflict(): never
    {
        throw new BusinessException(ApiResponse::text('activities.group_effective_date_conflict'), 409, 'GROUP_EFFECTIVE_DATE_CONFLICT');
    }

    private function limit(): never
    {
        throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
    }
}

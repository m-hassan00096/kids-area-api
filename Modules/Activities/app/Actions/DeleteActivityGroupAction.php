<?php

namespace Modules\Activities\Actions;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Activities\Services\ActivityMutation;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Services\GroupMutationContext;
use Modules\Activities\Support\GroupCalendar;
use RuntimeException;

final readonly class DeleteActivityGroupAction
{
    public function __construct(
        private ActivityMutation $mutation,
        private GroupMutationContext $context,
        private ClassGenerationService $generation,
    ) {}

    public function execute(Request $request, int $groupId): void
    {
        $this->mutation->execute($request, 'activities.groups.delete', function () use ($groupId): void {
            $state = $this->context->lock($groupId);
            $group = $state['group'];
            $clock = GroupCalendar::capture();
            if ($this->context->hasElapsedOccurrence($clock, $group->start_date, $group->end_date, $state['slots'])) {
                $this->protected();
            }

            $db = DB::connection();
            $rows = $db->table('activity_classes')->useWritePdo()->where('group_id', $groupId)
                ->orderBy('id')->lockForUpdate()->limit(1001)->get(['slot_key', 'occurrence_week', 'is_exceptional']);
            if ($rows->count() > 1000) {
                throw new BusinessException(ApiResponse::text('activities.group_generation_limit'), 409, 'GROUP_GENERATION_LIMIT');
            }
            $keys = [];
            foreach ($rows as $row) {
                if ($row->is_exceptional || $row->slot_key === null || $row->occurrence_week === null) {
                    $this->protected();
                }
                $identity = ['slotKey' => $row->slot_key, 'occurrenceWeek' => $row->occurrence_week];
                $keys[ClassGenerationService::key($identity)] = $identity;
            }
            $existing = $this->generation->loadLocked($groupId, $keys);
            if (count($existing) !== $rows->count()) {
                throw new LogicException('Group class identity count mismatch.');
            }
            $bySlot = [];
            foreach ($state['slots'] as $slot) {
                $bySlot[$slot['slotKey']][] = $slot;
            }
            $previous = [];
            foreach ($existing as $key => $row) {
                foreach (array_keys($row['trainerLinks']) as $employeeId) {
                    if (! in_array($employeeId, $state['employeeIds'], true)) {
                        throw new LogicException('Group assignment was not covered by Employee locks.');
                    }
                }
                $expected = $this->generation->nominal(
                    $clock, $group->start_date, $group->end_date, $row['occurrenceWeek'],
                    $bySlot[$row['slotKey']] ?? [], $state['trainers'],
                );
                if ($expected !== null) {
                    $previous[$key] = $expected;
                }
            }

            // Delete only proved matching, strictly future ordinary classes.
            $plan = $this->generation->plan($clock, [], $existing, $previous);
            $this->generation->persistLocked($groupId, $plan, $clock);
            foreach (['activity_group_trainers' => $state['trainers'], 'activity_group_schedules' => $state['slots']] as $table => $versions) {
                foreach (array_chunk(array_column($versions, 'id'), 500) as $ids) {
                    if ($db->table($table)->where('group_id', $groupId)->whereIn('id', $ids)->delete() !== count($ids)) {
                        throw new RuntimeException('Group configuration deletion count mismatch.');
                    }
                }
            }
            if ($db->table('activity_groups')->where('id', $groupId)->delete() !== 1) {
                throw new RuntimeException('Group deletion count mismatch.');
            }
        });
    }

    private function protected(): never
    {
        throw new BusinessException(ApiResponse::text('activities.group_has_dependencies'), 409, 'GROUP_HAS_DEPENDENCIES');
    }
}

<?php

namespace Modules\Activities\Actions;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Modules\Activities\Models\Activity;
use Modules\Activities\Services\ActivityMutation;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Services\ScheduleConflictService;
use Modules\Activities\Support\ActivityGroupInput;
use Modules\Activities\Support\GroupCalendar;
use Modules\Activities\Support\GroupConfiguration;
use Modules\Employees\Services\TrainerEligibility;
use RuntimeException;

final readonly class CreateActivityGroupAction
{
    public function __construct(
        private ActivityMutation $mutation,
        private GroupConfiguration $configuration,
        private ClassGenerationService $generation,
        private TrainerEligibility $eligibility,
        private ScheduleConflictService $conflicts,
    ) {}

    public function execute(Request $request, array $fields): void
    {
        $fields = ActivityGroupInput::validate($fields, false);
        $this->mutation->execute($request, 'activities.groups.store', function (string $profile) use ($fields): void {
            $activity = Activity::query()->useWritePdo()->whereKey($fields['activityId'])->lockForUpdate()->first();
            if ($activity === null) {
                throw ValidationException::withMessages(['activityId' => ApiResponse::text('api.errors.validation')]);
            }
            if (! $activity->is_active) {
                throw new BusinessException(ApiResponse::text('activities.activity_inactive'), 409, 'ACTIVITY_INACTIVE');
            }
            if (! $activity->supports_subscription) {
                throw new BusinessException(ApiResponse::text('activities.activity_not_subscription_enabled'), 409, 'ACTIVITY_NOT_SUBSCRIPTION_ENABLED');
            }
            $db = DB::connection();
            if ($db->table('activity_groups')->useWritePdo()->where('activity_id', $activity->id)->where('name', $fields['name'])
                ->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
                throw new BusinessException(ApiResponse::text('activities.group_name_duplicate'), 409, 'GROUP_NAME_ALREADY_EXISTS');
            }
            $employeeIds = $fields['trainerIds'];
            sort($employeeIds, SORT_NUMERIC);
            $employees = $db->table('employees')->useWritePdo()->whereIn('id', $employeeIds)->orderBy('id')->lockForUpdate()->get(['id']);
            if ($employees->count() !== count($employeeIds)) {
                throw ValidationException::withMessages(['trainerIds' => ApiResponse::text('api.errors.validation')]);
            }

            // The Manager, parent and affected Employee locks are established.
            // One business instant governs all subsequent current contract
            // reads, date/recurrence checks and DML in the same transaction.
            $clock = GroupCalendar::capture();
            $start = $fields['startDate'];
            $end = $fields['endDate'];
            if ($start < $clock->today() || $start > $clock->planningLimit()) {
                throw ValidationException::withMessages(['startDate' => ApiResponse::text('api.errors.validation')]);
            }
            $config = $this->configuration->reconcile($clock, $start, $end, $start, [], [], $fields['schedules'], $employeeIds, $start, $end);
            $slots = $config['schedules']['rows'];
            $trainers = $config['trainers']['rows'];
            $desired = $this->generation->candidates($clock, $start, $end, $slots, $trainers);
            $requiredDates = $this->generation->requiredDates($clock, $start, $end, $slots, $trainers, $desired);
            $this->eligibility->requireEligibleLocked($requiredDates, $clock->today());
            $this->conflicts->assertRecurringLocked(null, $start, $end, $slots, $trainers, $clock);
            $this->conflicts->assertActualLocked(null, $desired, [], $clock);
            // Validate full affected-key/assignment limits before any DML.
            $plan = $this->generation->plan($clock, $desired, [], []);
            $stamp = $clock->nowUtc()->format('Y-m-d H:i:s');
            $groupId = $db->table('activity_groups')->insertGetId([
                'activity_id' => $activity->id,
                'name' => $fields['name'],
                'capacity' => $fields['capacity'],
                'start_date' => $start,
                'end_date' => $end,
                'is_active' => $fields['isActive'],
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ]);
            $trainerRows = [];
            foreach ($trainers as $trainer) {
                $trainerRows[] = [
                    'group_id' => $groupId,
                    'employee_id' => $trainer['employeeId'],
                    'effective_from' => $trainer['effectiveFrom'],
                    'effective_to' => $trainer['effectiveTo'],
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ];
            }
            $scheduleRows = [];
            foreach ($slots as $slot) {
                $scheduleRows[] = [
                    'group_id' => $groupId,
                    'slot_key' => $slot['slotKey'],
                    'day_of_week' => $slot['dayOfWeek'],
                    'start_time' => $slot['startTime'].':00',
                    'end_time' => $slot['endTime'].':00',
                    'effective_from' => $slot['effectiveFrom'],
                    'effective_to' => $slot['effectiveTo'],
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ];
            }
            if (! $db->table('activity_group_trainers')->insert($trainerRows) || ! $db->table('activity_group_schedules')->insert($scheduleRows)) {
                throw new RuntimeException('Unable to persist complete group configuration.');
            }
            $savedSlots = $db->table('activity_group_schedules')->useWritePdo()->where('group_id', $groupId)->orderBy('id')
                ->lockForUpdate()->get(['id', 'slot_key', 'effective_from']);
            $savedTrainers = $db->table('activity_group_trainers')->useWritePdo()->where('group_id', $groupId)->orderBy('id')
                ->lockForUpdate()->get(['employee_id']);
            if ($savedSlots->count() !== count($slots) || $savedTrainers->count() !== count($trainers)) {
                throw new RuntimeException('Group configuration count mismatch.');
            }
            $scheduleIds = [];
            foreach ($savedSlots as $saved) {
                $scheduleIds[$saved->slot_key.'|'.$saved->effective_from] = (int) $saved->id;
            }
            foreach ($plan['insert'] as &$candidate) {
                $candidate['scheduleId'] = $scheduleIds[$candidate['slotKey'].'|'.$candidate['scheduleFrom']]
                    ?? throw new RuntimeException('Persisted schedule identity missing.');
            }
            unset($candidate);
            $this->generation->persistLocked((int) $groupId, $plan, $clock, $profile);
        });
    }
}

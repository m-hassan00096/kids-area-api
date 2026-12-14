<?php

namespace Modules\Activities\Actions;

use Illuminate\Http\Request;
use LogicException;
use Modules\Activities\Services\ActivityMutation;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Services\ClassMutationContext;
use Modules\Activities\Services\ScheduleConflictService;
use Modules\Activities\Support\GroupCalendar;

final readonly class SynchronizeActivityClassesAction
{
    public function __construct(
        private ActivityMutation $mutation,
        private ClassMutationContext $context,
        private ScheduleConflictService $conflicts,
        private ClassGenerationService $generation,
    ) {}

    /** @return array{groupId: int, dateFrom: ?string, dateTo: ?string, expectedCount: int, existingCount: int, createdCount: int} */
    public function execute(Request $request, int $groupId): array
    {
        return $this->mutation->execute($request, 'activities.classes.synchronize', function (string $profile) use ($groupId): array {
            $group = $this->context->lockOwner($groupId);
            $prepared = $this->context->prepareLocked($group);
            $clock = $prepared['clock'];
            $window = $prepared['window'];
            $candidates = $prepared['candidates'];
            $existing = $prepared['existingCount'];
            if ($prepared['replayedId'] !== null || ! $clock instanceof GroupCalendar
                || ($window === null && ($existing !== 0 || $candidates !== []))) {
                throw new LogicException('Unexpected group class synchronization plan.');
            }

            $created = 0;
            if ($candidates !== []) {
                $this->conflicts->assertMissingLocked($group, $candidates, $clock);
                $ids = $this->generation->insertMissingLocked($groupId, $candidates, $clock, $profile);
                $created = count($ids);
                if ($created !== count($candidates)) {
                    throw new LogicException('Missing verified synchronized class identities.');
                }
            }

            return [
                'groupId' => $groupId,
                'dateFrom' => $window['from'] ?? null,
                'dateTo' => $window['to'] ?? null,
                'expectedCount' => $existing + $created,
                'existingCount' => $existing,
                'createdCount' => $created,
            ];
        });
    }
}

<?php

namespace Modules\Activities\Actions;

use Illuminate\Http\Request;
use LogicException;
use Modules\Activities\Services\ActivityMutation;
use Modules\Activities\Services\ClassGenerationService;
use Modules\Activities\Services\ClassMutationContext;
use Modules\Activities\Services\ScheduleConflictService;
use Modules\Activities\Support\GroupCalendar;

final readonly class MaterializeActivityClassAction
{
    public function __construct(
        private ActivityMutation $mutation,
        private ClassMutationContext $context,
        private ScheduleConflictService $conflicts,
        private ClassGenerationService $generation,
    ) {}

    /** @return array{id: int, created: bool} */
    public function execute(Request $request, array $identity): array
    {
        return $this->mutation->execute($request, 'activities.classes.store', function (string $profile) use ($identity): array {
            $group = $this->context->lockOwner($identity['groupId']);
            $prepared = $this->context->prepareLocked($group, $identity);
            if ($prepared['replayedId'] !== null) {
                return ['id' => $prepared['replayedId'], 'created' => false];
            }

            $clock = $prepared['clock'];
            $candidates = $prepared['candidates'];
            $key = ClassGenerationService::key($identity);
            if (! $clock instanceof GroupCalendar || count($candidates) !== 1 || ! isset($candidates[$key])
                || $prepared['existingCount'] !== 0) {
                throw new LogicException('Unexpected single class materialization plan.');
            }
            $this->conflicts->assertMissingLocked($group, $candidates, $clock);
            $ids = $this->generation->insertMissingLocked($identity['groupId'], $candidates, $clock, $profile);
            if (count($ids) !== 1 || ! isset($ids[$key])) {
                throw new LogicException('Missing verified single class identity.');
            }

            return ['id' => $ids[$key], 'created' => true];
        });
    }
}

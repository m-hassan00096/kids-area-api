<?php

namespace Modules\Activities\Actions;

use App\Exceptions\BusinessException;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Modules\Activities\Models\Activity;
use Modules\Activities\Services\ActivityMutation;
use Modules\Identity\Services\ActivitiesGroupsActivation;
use RuntimeException;

final readonly class DeleteActivityAction
{
    public function __construct(
        private ActivityMutation $mutation,
        private ActivitiesGroupsActivation $groupsActivation,
    ) {}

    public function execute(Request $request): void
    {
        $this->mutation->execute($request, 'activities.delete', function () use ($request): void {
            $id = $request->attributes->get('activities_target_id');
            abort_unless(is_int($id), 404);
            $activity = Activity::query()->whereKey($id)->lockForUpdate()->first();
            abort_if($activity === null, 404);
            // Real dependency protection applies even before grant activation.
            if ($this->groupsActivation->schemaForDependencies()
                && DB::table('activity_groups')->useWritePdo()->where('activity_id', $id)
                    ->orderBy('id')->lockForUpdate()->first(['id']) !== null) {
                throw new BusinessException(ApiResponse::text('activities.in_use'), 409, 'ACTIVITY_IN_USE');
            }
            if ($activity->delete() !== true) {
                throw new RuntimeException('Unable to delete Activity.');
            }
        });
    }
}

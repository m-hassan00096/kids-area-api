<?php

namespace Modules\Activities\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\Activities\Models\Activity;
use Modules\Activities\Models\ActivityGroup;

final class ActivityGroupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        /** @var ActivityGroup $group */
        $group = $this->resource;
        if (! $group->relationLoaded('activity') || ! $group->getRelation('activity') instanceof Activity) {
            throw new LogicException('Missing retained group activity projection.');
        }
        $activity = $group->getRelation('activity');

        return [
            'id' => (int) $group->id,
            'activity' => ['id' => (int) $activity->id, 'name' => $activity->name],
            'name' => $group->name,
            'capacity' => $group->capacity,
            'startDate' => $group->start_date->toDateString(),
            'endDate' => $group->end_date?->toDateString(),
            'isActive' => $group->is_active,
        ];
    }
}

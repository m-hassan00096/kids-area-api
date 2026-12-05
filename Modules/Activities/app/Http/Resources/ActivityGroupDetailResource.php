<?php

namespace Modules\Activities\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class ActivityGroupDetailResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $projection = $this->resource;

        return (new ActivityGroupResource($projection['group']))->resolve($request) + [
            'trainers' => $projection['trainers']->map(static fn (object $row): array => [
                'employeeId' => (int) $row->employee_id,
                'name' => $row->name,
                'effectiveFrom' => $row->effective_from,
                'effectiveTo' => $row->effective_to,
            ])->all(),
            'schedules' => $projection['schedules']->map(static fn (object $row): array => [
                'slotKey' => $row->slot_key,
                'dayOfWeek' => (int) $row->day_of_week,
                'startTime' => substr($row->start_time, 0, 5),
                'endTime' => substr($row->end_time, 0, 5),
                'effectiveFrom' => $row->effective_from,
                'effectiveTo' => $row->effective_to,
            ])->all(),
        ];
    }
}

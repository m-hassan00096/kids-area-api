<?php

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\Employees\Models\Job;

final class JobResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $job = $this->resource;
        if (! $job instanceof Job) {
            throw new LogicException('Missing projected Job.');
        }

        return ['id' => (int) $job->id, 'name' => $job->name, 'isActive' => $job->is_active->value];
    }
}

<?php

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class EmploymentContractResource extends JsonResource
{
    public function __construct($resource, private readonly string $today)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        return (new EmploymentContractListResource($this->resource, $this->today))->resolve($request) + [
            'notes' => $this->resource->notes,
            'terminationReason' => $this->resource->termination_reason,
        ];
    }
}

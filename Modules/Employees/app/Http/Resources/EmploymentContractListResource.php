<?php

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\Employees\Models\EmploymentContract;

final class EmploymentContractListResource extends JsonResource
{
    public function __construct($resource, private readonly string $today)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $contract = $this->resource;
        if (! $contract instanceof EmploymentContract) {
            throw new LogicException('Invalid projected employment contract.');
        }

        return [
            'id' => (int) $contract->id,
            'compensationType' => $contract->compensation_type->value,
            'monthlySalary' => $contract->monthly_salary,
            'classRate' => $contract->class_rate,
            'startDate' => $contract->start_date->toDateString(),
            'endDate' => $contract->end_date?->toDateString(),
            'status' => $contract->statusOn($this->today)->value,
            'version' => $contract->version,
        ];
    }
}

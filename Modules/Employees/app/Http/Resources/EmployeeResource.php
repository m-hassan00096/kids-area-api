<?php

namespace Modules\Employees\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

final class EmployeeResource extends JsonResource
{
    public function __construct($resource, private readonly bool $canViewAccount, private readonly ?array $account, private readonly bool $contractsActive = false, private readonly ?string $hireDate = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $fields = (new EmployeeListResource($this->resource))->resolve($request);
        $fields['address'] = $this->resource->address;
        $fields['notes'] = $this->resource->notes;
        if ($this->contractsActive) {
            $fields['hireDate'] = $this->hireDate;
        }
        if ($this->canViewAccount) {
            $fields['account'] = $this->account;
        }

        return $fields;
    }
}

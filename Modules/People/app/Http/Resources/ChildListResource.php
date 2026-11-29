<?php

namespace Modules\People\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\People\Models\Child;
use Modules\People\Models\Guardian;
use Modules\People\Support\ChildAge;

final class ChildListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $child = $this->resource;
        if (! $child instanceof Child || ! $child->relationLoaded('guardian') || ! $child->getRelation('guardian') instanceof Guardian) {
            throw new LogicException('Missing projected Child guardian.');
        }
        $guardian = $child->getRelation('guardian');

        return [
            'id' => $child->id,
            'name' => $child->name,
            'gender' => $child->gender->value,
            'age' => ChildAge::completedYears($child->birth_date, $request->attributes->get('family_today')),
            'isActive' => $child->is_active->value,
            'guardian' => [
                'id' => $guardian->id,
                'name' => $guardian->name,
                'phone' => $guardian->phone,
                'isActive' => $guardian->is_active->value,
            ],
        ];
    }
}

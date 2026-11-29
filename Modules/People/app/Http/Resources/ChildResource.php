<?php

namespace Modules\People\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;
use Modules\People\Models\Child;
use Modules\People\Models\Guardian;
use Modules\People\Support\ChildAge;

final class ChildResource extends JsonResource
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
            'birthDate' => $child->birth_date?->toDateString(),
            'age' => ChildAge::completedYears($child->birth_date, $request->attributes->get('family_today')),
            'relationship' => $child->relationship?->value,
            'notes' => $child->notes,
            'isActive' => $child->is_active->value,
            'hasPhoto' => $child->photo_path !== null,
            'guardian' => [
                'id' => $guardian->id,
                'name' => $guardian->name,
                'phone' => $guardian->phone,
                'address' => $guardian->address,
                'isActive' => $guardian->is_active->value,
            ],
        ];
    }
}

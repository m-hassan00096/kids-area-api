<?php

namespace Modules\People\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\People\Enums\GuardianStatus;

final class Guardian extends Model
{
    protected $fillable = [
        'name',
        'phone',
        'address',
    ];

    protected $attributes = ['is_active' => GuardianStatus::ACTIVE->value];

    protected function casts(): array
    {
        return [
            'is_active' => GuardianStatus::class,
        ];
    }

    public function children(): HasMany
    {
        return $this->hasMany(Child::class);
    }
}

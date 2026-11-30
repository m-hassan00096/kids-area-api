<?php

namespace Modules\Employees\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Employees\Enums\JobStatus;

final class Job extends Model
{
    protected $fillable = ['name'];

    protected $attributes = ['is_active' => JobStatus::ACTIVE->value];

    protected function casts(): array
    {
        return ['is_active' => JobStatus::class];
    }

    public function employees(): HasMany
    {
        return $this->hasMany(Employee::class);
    }
}

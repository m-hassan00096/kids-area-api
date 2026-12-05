<?php

namespace Modules\Activities\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

final class ActivityGroup extends Model
{
    protected $table = 'activity_groups';

    protected $fillable = [
        'name',
        'capacity',
        'start_date',
        'end_date',
        'is_active',
    ];

    protected $attributes = ['is_active' => true];

    protected function casts(): array
    {
        return [
            'capacity' => 'integer',
            'start_date' => 'immutable_date',
            'end_date' => 'immutable_date',
            'is_active' => 'boolean',
        ];
    }

    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    public function trainers(): HasMany
    {
        return $this->hasMany(ActivityGroupTrainer::class, 'group_id');
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(ActivityGroupSchedule::class, 'group_id');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(ActivityClass::class, 'group_id');
    }
}

<?php

namespace Modules\Activities\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Activities\Enums\DayOfWeek;

final class ActivityGroupSchedule extends Model
{
    protected $table = 'activity_group_schedules';

    protected $fillable = [
        'day_of_week',
        'start_time',
        'end_time',
        'effective_from',
        'effective_to',
    ];

    protected function casts(): array
    {
        return [
            'day_of_week' => DayOfWeek::class,
            'effective_from' => 'immutable_date',
            'effective_to' => 'immutable_date',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ActivityGroup::class, 'group_id');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(ActivityClass::class, 'schedule_id');
    }
}

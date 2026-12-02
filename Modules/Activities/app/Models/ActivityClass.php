<?php

namespace Modules\Activities\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Activities\Enums\ClassStatus;

final class ActivityClass extends Model
{
    protected $table = 'activity_classes';

    protected $fillable = [
        'starts_at',
        'ends_at',
    ];

    protected $attributes = ['status' => ClassStatus::SCHEDULED->value, 'is_exceptional' => false];

    protected function casts(): array
    {
        return [
            'occurrence_week' => 'immutable_date',
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'status' => ClassStatus::class,
            'is_exceptional' => 'boolean',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ActivityGroup::class, 'group_id');
    }

    public function schedule(): BelongsTo
    {
        return $this->belongsTo(ActivityGroupSchedule::class, 'schedule_id');
    }

    public function trainers(): HasMany
    {
        return $this->hasMany(ActivityClassTrainer::class, 'class_id');
    }
}

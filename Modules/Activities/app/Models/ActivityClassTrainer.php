<?php

namespace Modules\Activities\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Employees\Models\Employee;

final class ActivityClassTrainer extends Model
{
    protected $table = 'activity_class_trainers';

    protected $fillable = [];

    public function activityClass(): BelongsTo
    {
        return $this->belongsTo(ActivityClass::class, 'class_id');
    }

    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }
}

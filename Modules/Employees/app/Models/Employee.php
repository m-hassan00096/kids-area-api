<?php

namespace Modules\Employees\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Employees\Enums\AttendanceType;
use Modules\Employees\Enums\EmployeeStatus;
use Modules\Identity\Models\User;

final class Employee extends Model
{
    protected $table = 'employees';

    protected $fillable = [
        'name',
        'phone',
        'address',
        'attendance_type',
        'notes',
    ];

    protected $hidden = ['photo_path', 'user_id', 'user', 'contracts'];

    protected $attributes = ['is_active' => EmployeeStatus::ACTIVE->value];

    protected function casts(): array
    {
        return [
            'attendance_type' => AttendanceType::class,
            'is_active' => EmployeeStatus::class,
        ];
    }

    public function job(): BelongsTo
    {
        return $this->belongsTo(Job::class);
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(EmploymentContract::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
